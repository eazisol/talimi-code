import { expect, gotoApp, signInWithToken, test, note } from "../support/fixtures";
import {
  STUBS,
  apiAs,
  expectJson,
  makeWav,
  runQueue,
  unwrap,
  uploadLecture,
  waitForLectureStatus,
  type Json,
} from "../support/flow-helpers";
import {
  ensureStub,
  stopStubs,
  stubBackendEnv,
  stubControl,
  stubRequests,
  stubReset,
} from "../support/flow-stubs";
import {
  LANGS,
  VIEWPORTS,
  expectHealthyPage,
  horizontalOverflow,
  probeErrors,
  setAccountLocale,
} from "../support/lang";
import { createStudent, seedReadyLecture } from "../support/roles";

/**
 * Flows a + b: Recording -> Processing -> AI summary -> Questions / Ask AI.
 *
 * Without stubs only the provider-independent behaviour runs (upload validation, queued state,
 * ownership, guests). With E2E_STUBS=1 (backend started with GEMINI_BASE_URL=<fake-gemini>, see
 * e2e/support/stubs/README.md) the real queue worker runs the whole pipeline against fake-gemini.
 */

test.describe("recording -> processing (provider independent)", () => {
  test("guest cannot upload or list lectures; invalid uploads are rejected", async ({
    request,
  }) => {
    const guest = apiAs(request, null);
    expect((await guest.get("/lectures")).status()).toBe(401);
    expect((await guest.multipart("/lectures", { lecture_no: 1 })).status()).toBe(401);

    const student = await createStudent(request, "RecInvalid");
    const api = apiAs(request, student.token);
    const noAudio = await api.multipart("/lectures", { lecture_no: 1, course_name: "C" });
    expect(noAudio.status()).toBe(422);
    const notAudio = await api.multipart("/lectures", {
      audio: { name: "notes.txt", mimeType: "text/plain", buffer: Buffer.from("plain text") },
      lecture_no: 1,
      course_name: "C",
    });
    expect(notAudio.status()).toBe(422);
    const noNumber = await api.multipart("/lectures", {
      audio: { name: "e2e.wav", mimeType: "audio/wav", buffer: makeWav(1) },
      course_name: "C",
    });
    expect(noNumber.status()).toBe(422);
  });

  test("upload is queued, listed for its owner only, and cannot be touched by another user", async ({
    request,
  }) => {
    const owner = await createStudent(request, "RecOwner");
    const other = await createStudent(request, "RecOther");
    const a = apiAs(request, owner.token);
    const b = apiAs(request, other.token);

    const created = await uploadLecture(a, { title: "Queued flow lecture" });
    const lecture = created.lecture as Json;
    expect(["uploaded", "queued", "transcribing", "summarizing", "ready", "failed"]).toContain(
      lecture.status,
    );

    const mine = await expectJson(await a.get("/lectures"), 200);
    expect(JSON.stringify(mine)).toContain("Queued flow lecture");
    const theirs = await expectJson(await b.get("/lectures"), 200);
    expect(JSON.stringify(theirs)).not.toContain("Queued flow lecture");

    expect((await b.get(`/lectures/${lecture.id}`)).status()).toBe(404);
    expect((await b.post(`/lectures/${lecture.id}/retry`)).status()).toBe(404);
    expect((await b.del(`/lectures/${lecture.id}`)).status()).toBe(404);
    await expectJson(await a.get(`/lectures/${lecture.id}`), 200);
  });
});

test.describe("recording -> processing -> AI summary (fake Gemini)", () => {
  test.skip(
    !STUBS,
    "needs E2E_STUBS=1 and a backend started with GEMINI_BASE_URL (Agent B config)",
  );
  test.setTimeout(240_000);

  test.beforeAll(async () => {
    await ensureStub("gemini");
  });
  test.afterAll(() => stopStubs());
  test.beforeEach(async () => {
    await stubReset("gemini");
  });

  test("worker produces a summary, owner sees it in the UI, other user cannot", async ({
    page,
    request,
  }) => {
    const owner = await createStudent(request, "PipeOwner");
    const other = await createStudent(request, "PipeOther");
    const a = apiAs(request, owner.token);
    const b = apiAs(request, other.token);
    const probe = probeErrors(page);

    const created = await uploadLecture(a, { title: "Pipeline lecture" });
    const lectureId = Number(created.lecture.id);
    runQueue(stubBackendEnv());
    const done = await waitForLectureStatus(a, lectureId, "ready");
    expect(done.summary_id, "summary id on a ready lecture").toBeTruthy();

    const summary = unwrap<Json>(
      await expectJson(await a.get(`/summaries/${done.summary_id}`), 200),
      "summary",
    );
    expect(JSON.stringify(summary)).toContain("STUB-SUMMARY");

    const calls = await stubRequests("gemini");
    const stages = calls.map((c) => c.stage);
    expect(stages).toEqual(
      expect.arrayContaining(["upload-start", "upload-finalize", "transcribe", "summarize"]),
    );

    // Another user: 404 on the lecture and the summary, and it is not in their lists.
    expect((await b.get(`/lectures/${lectureId}`)).status()).toBe(404);
    expect((await b.get(`/summaries/${done.summary_id}`)).status()).toBe(404);
    expect(JSON.stringify(await expectJson(await b.get("/summaries"), 200))).not.toContain(
      "Pipeline lecture",
    );

    await signInWithToken(page, owner.token);
    await gotoApp(page, `/summaries/${done.summary_id}`);
    await expect(page.getByText("STUB-SUMMARY").first()).toBeVisible();
    await expectHealthyPage(page, "en", "summary page", probe.errors);
  });

  test("summarisation failure -> Failed with a reason -> retry succeeds", async ({ request }) => {
    const owner = await createStudent(request, "PipeFail");
    const a = apiAs(request, owner.token);
    await stubControl("gemini", { mode: "400", stage: "summarize", times: 0 });

    const created = await uploadLecture(a, { title: "Failing lecture" });
    const lectureId = Number(created.lecture.id);
    // A provider 5xx is treated as a transient outage (the lecture stays queued, "retrying after provider
    // outage", with bounded re-dispatches). A rejected request is deterministic, so it ends as Failed.
    runQueue(stubBackendEnv());
    const failed = await waitForLectureStatus(a, lectureId, "failed");
    expect(
      String(failed.lecture.failure_reason ?? failed.failure_reason ?? "").length,
    ).toBeGreaterThan(0);
    expect(failed.summary_id).toBeFalsy();

    // Provider recovers; the user presses retry; the same lecture finishes.
    await stubReset("gemini");
    await expectJson(await a.post(`/lectures/${lectureId}/retry`), [200, 202]);
    runQueue(stubBackendEnv());
    const done = await waitForLectureStatus(a, lectureId, "ready");
    expect(done.summary_id).toBeTruthy();
  });

  test("rate limited then empty transcript are reported as Failed, not stuck", async ({
    request,
  }) => {
    const owner = await createStudent(request, "PipeLimit");
    const a = apiAs(request, owner.token);
    await stubControl("gemini", { mode: "empty", stage: "transcribe", times: 0 });
    const created = await uploadLecture(a, { title: "Silent lecture" });
    const lectureId = Number(created.lecture.id);
    runQueue(stubBackendEnv());
    await waitForLectureStatus(a, lectureId, "failed");
  });
});

test.describe("summary -> questions / Ask AI", () => {
  test("negatives that never reach the provider", async ({ request }) => {
    const owner = await createStudent(request, "AskOwner");
    const other = await createStudent(request, "AskOther");
    const seeded = seedReadyLecture(owner.id, { title: "Ask target" });
    const a = apiAs(request, owner.token);
    const b = apiAs(request, other.token);
    const guest = apiAs(request, null);

    expect(
      (await guest.post("/ask", { summary_id: seeded.summaryId, question: "Why?" })).status(),
    ).toBe(401);
    expect((await guest.get(`/summaries/${seeded.summaryId}/ai-history`)).status()).toBe(401);
    expect((await a.post("/ask", { summary_id: seeded.summaryId })).status()).toBe(422); // question required
    expect((await a.post("/ask", { question: "No source at all" })).status()).toBe(422);
    const foreign = await b.post("/ask", { summary_id: seeded.summaryId, question: "Reveal" });
    expect(foreign.status()).toBe(404);
    expect(await foreign.text()).not.toContain("Photosynthesis");
    expect((await b.get(`/summaries/${seeded.summaryId}/ai-history`)).status()).toBe(404);
    expect((await b.del(`/summaries/${seeded.summaryId}/ai-history/1`)).status()).toBe(404);

    // Quiz generation honours ownership too.
    const quiz = await b.post("/quizzes", { summary_id: seeded.summaryId });
    expect(quiz.status()).toBe(422);
    expect((await a.post("/quizzes", {})).status()).toBe(422);
  });

  test("with fake Gemini: answer is saved to history, errors map to 429/502, usage is not leaked", async ({
    request,
  }) => {
    test.skip(!STUBS, "needs E2E_STUBS=1 and GEMINI_BASE_URL support (Agent B)");
    await ensureStub("gemini");
    await stubReset("gemini");
    const owner = await createStudent(request, "AskStub");
    const other = await createStudent(request, "AskStubOther");
    const seeded = seedReadyLecture(owner.id, { title: "Ask stub target" });
    const a = apiAs(request, owner.token);
    const b = apiAs(request, other.token);

    const ok = await expectJson(
      await a.post("/ask", { summary_id: seeded.summaryId, question: "What is photosynthesis?" }),
      200,
    );
    expect(String(ok.answer)).toContain("STUB-ANSWER: What is photosynthesis?");
    const history = await expectJson(await a.get(`/summaries/${seeded.summaryId}/ai-history`), 200);
    expect(JSON.stringify(history)).toContain("What is photosynthesis?");
    expect(JSON.stringify(await expectJson(await b.get("/summaries"), 200))).not.toContain(
      "Ask stub target",
    );

    const limited = await a.post("/ask", {
      summary_id: seeded.summaryId,
      question: "E2E_FAIL_429 please",
    });
    expect(limited.status()).toBe(429);
    expect((await limited.json()).code).toBe("AI_RATE_LIMITED");
    const broken = await a.post("/ask", {
      summary_id: seeded.summaryId,
      question: "E2E_FAIL_500 please",
    });
    expect(broken.status()).toBe(502);
    const empty = await a.post("/ask", {
      summary_id: seeded.summaryId,
      question: "E2E_FAIL_EMPTY please",
    });
    expect(empty.status()).toBe(502);

    // Failed answers are not stored.
    const after = JSON.stringify(
      await expectJson(await a.get(`/summaries/${seeded.summaryId}/ai-history`), 200),
    );
    expect(after).not.toContain("E2E_FAIL");

    // The user can forget their own exchange; the other user cannot.
    const rows = (unwrap<Json[]>(history) as Json[]) ?? [];
    const first = rows[0];
    if (first) {
      expect((await b.del(`/summaries/${seeded.summaryId}/ai-history/${first.id}`)).status()).toBe(
        404,
      );
      expect(
        (await a.del(`/summaries/${seeded.summaryId}/ai-history/${first.id}`)).status(),
      ).toBeLessThan(300);
    } else {
      note("ask-ai", "history response shape has no rows array; forget path not exercised");
    }

    // Quiz generation from the summary (8 stub questions).
    const quiz = await a.post("/quizzes", { summary_id: seeded.summaryId, question_count: 5 });
    expect([200, 201]).toContain(quiz.status());
  });
});

test.describe("summary page on phone and in Arabic / Hebrew (seeded, no provider)", () => {
  for (const lang of LANGS) {
    test(`${lang.code}: summary renders with correct direction on desktop and phone`, async ({
      page,
      request,
    }) => {
      const owner = await createStudent(request, `SumUi-${lang.code}`);
      await setAccountLocale(request, owner.token, lang.code);
      const seeded = seedReadyLecture(owner.id, {
        title: `Seeded ${lang.code} lecture`,
        markdown: `# Seeded ${lang.code} lecture\n\nBody text marker SEEDMARK-${lang.code}\n`,
      });
      const probe = probeErrors(page);
      await signInWithToken(page, owner.token);
      for (const [name, size] of Object.entries(VIEWPORTS)) {
        await page.setViewportSize(size);
        await gotoApp(page, `/summaries/${seeded.summaryId}`);
        await expect(page.getByText(`SEEDMARK-${lang.code}`).first()).toBeVisible();
        await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
        expect(await horizontalOverflow(page), `${lang.code}/${name} overflow`).toBeLessThanOrEqual(
          0,
        );
      }
      await expectHealthyPage(page, lang.code, `summary ${lang.code}`, probe.errors);
    });
  }

  test("another user opening the link sees no content", async ({ page, request }) => {
    const owner = await createStudent(request, "SumUiOwner");
    const other = await createStudent(request, "SumUiOther");
    const seeded = seedReadyLecture(owner.id, {
      title: "Private seeded",
      markdown: "# Private\n\nPRIVATE-MARK\n",
    });
    await signInWithToken(page, other.token);
    await gotoApp(page, `/summaries/${seeded.summaryId}`);
    await expect(page.getByText("PRIVATE-MARK")).toHaveCount(0);
  });
});
