// e2e-phase: fake
import { expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import { apiAs, expectJson, runQueue, unwrap, waitForLectureStatus, type Json } from "../support/flow-helpers";
import { ensureStub, stopStubs, stubBackendEnv, stubReset } from "../support/flow-stubs";
import { createStudent } from "../support/roles";

/**
 * CM-B5: a summary from pasted notes and from a text file, started in the UI (Record page ->
 * "Document / notes" tab), run by the real queue worker against fake Gemini, and opened as a
 * summary. Plus the API guards: wrong file types, another user's lecture, guests.
 */
test.describe("document / notes -> summary (fake Gemini)", () => {
  test.setTimeout(240_000);
  test.beforeAll(async () => {
    await ensureStub("gemini");
  });
  test.afterAll(() => stopStubs());
  test.beforeEach(async () => {
    await stubReset("gemini");
  });

  test("pasted notes become a summary the owner can open", async ({ page, request }) => {
    const student = await createStudent(request, "DocNotes");
    const api = apiAs(request, student.token);
    await signInWithToken(page, student.token);
    await gotoApp(page, "/record");

    await page.getByTestId("tab-document").click();
    await expect(page.getByTestId("document-summary-card")).toBeVisible();
    await page.getByTestId("document-source-manual").click();
    await page.locator("#doc-title").fill("E2E notes on osmosis");
    await page.locator("#doc-notes").fill(
      "Osmosis is the movement of water across a semi-permeable membrane from low to high solute concentration.",
    );
    await page.getByTestId("document-submit").click();

    // the lecture exists and is queued; the worker turns it into a summary
    await expect
      .poll(async () => {
        const list = await expectJson(await api.get("/lectures"), 200);
        return JSON.stringify(list).includes("E2E notes on osmosis");
      })
      .toBe(true);
    const lectures = (unwrap<Json[]>(await expectJson(await api.get("/lectures"), 200), "data") ??
      []) as Json[];
    const lecture = lectures.find((l) => String(l.title).includes("E2E notes on osmosis"))!;
    expect(lecture.source_type ?? "manual").toBe("manual");
    runQueue(stubBackendEnv());
    const done = await waitForLectureStatus(api, Number(lecture.id), "ready");
    expect(done.summary_id).toBeTruthy();

    // the page follows the lecture to its summary
    await expect(page).toHaveURL(new RegExp(`/summaries/${done.summary_id}$`), { timeout: 30_000 });
    await expect(page.getByText("STUB-SUMMARY").first()).toBeVisible();
  });

  test("a .txt file works; a wrong type, an empty body and strangers are refused", async ({ request }) => {
    const student = await createStudent(request, "DocFile");
    const other = await createStudent(request, "DocOther");
    const api = apiAs(request, student.token);

    const ok = await api.multipart("/documents", {
      source_type: "text",
      title: "E2E text file",
      file: { name: "notes.txt", mimeType: "text/plain", buffer: Buffer.from("Mitochondria make ATP.\n") },
    });
    expect(ok.status(), await ok.text()).toBe(201);
    const lectureId = Number((await ok.json()).lecture.id);
    runQueue(stubBackendEnv());
    expect((await waitForLectureStatus(api, lectureId, "ready")).summary_id).toBeTruthy();

    // not a PDF / not text, and a name that lies about the content
    const notPdf = await api.multipart("/documents", {
      source_type: "pdf",
      file: { name: "fake.pdf", mimeType: "application/pdf", buffer: Buffer.from("just some text, not a pdf") },
    });
    expect(notPdf.status()).toBe(422);
    const binaryAsText = await api.multipart("/documents", {
      source_type: "text",
      file: { name: "a.txt", mimeType: "text/plain", buffer: Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, 0, 0, 0, 0]) },
    });
    expect(binaryAsText.status()).toBe(422);
    expect((await api.post("/documents", { source_type: "manual", body: "" })).status()).toBe(422);

    // only the owner sees the lecture; guests are refused
    expect((await apiAs(request, other.token).get(`/documents/${lectureId}`)).status()).toBe(404);
    expect((await apiAs(request, null).post("/documents", { source_type: "manual", body: "x" })).status()).toBe(401);
  });
});
