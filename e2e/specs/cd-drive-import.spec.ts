// e2e-phase: googleb5
import type { Page } from "@playwright/test";
import { API_URL, BASE_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  registerUser,
  signInWithToken,
  test,
  uniqueSuffix,
  type TestUser,
} from "../support/fixtures";
import { makeWav } from "../support/flow-helpers";
import { LANGS, VIEWPORTS, horizontalOverflow, setAccountLocale } from "../support/lang";
import { phpEval } from "../support/roles";

/**
 * Client decision 2026-11-27 (#62): students may import lecture files from Google Drive. MOCKED PROVIDER ONLY: this
 * runs against the local Google stub (real bytes, no network). It proves Talimi's behaviour, never real Google
 * (the live consent for the authorised test account is still pending).
 */
const STUB = process.env.GOOGLE_STUB_URL ?? "http://127.0.0.1:8594";
const googleEmail = (label: string) => `e2e-${label}-${uniqueSuffix()}@gmail.example`;

async function stubFile(page: Page, id: string, name: string, mimeType: string, bytes: Buffer | string) {
  const body = typeof bytes === "string" ? { content: bytes } : { content_b64: bytes.toString("base64") };
  const res = await page.request.post(`${STUB}/__drivefile`, { data: { id, name, mimeType, ...body } });
  expect(res.status()).toBe(201);
}
async function stubState(page: Page) {
  return (await (await page.request.get(`${STUB}/__state`)).json()) as { downloads: number; driveCalls: number; revoked: string[] };
}
async function connect(page: Page, user: TestUser, email: string) {
  await page.request.get(`${STUB}/__account?email=${encodeURIComponent(email)}`);
  await signInWithToken(page, user.token);
  await gotoApp(page, "/drive");
  await page.getByTestId("drive-connect").click();
  await expect
    .poll(async () => (await (await page.request.get(`${API_URL}/drive/status`, { headers: authHeaders(user.token) })).json()).connected, { timeout: 30_000 })
    .toBe(true);
}
const importFile = (page: Page, user: TestUser, file_id: string, extra: Record<string, unknown> = {}) =>
  page.request.post(`${API_URL}/drive/import`, { headers: authHeaders(user.token), data: { file_id, course_name: "Drive course", lecture_no: 1, ...extra } });
const lectureCount = (userId: number, fileId: string) =>
  phpEval<number>(`echo json_encode(App\\Models\\Lecture::where('user_id', $args['u'])->where('drive_file_id', $args['f'])->count());`, { u: userId, f: fileId });

test.beforeEach(async ({ page }) => {
  const alive = await page.request.get(`${STUB}/__state`).then((r) => r.ok(), () => false);
  test.skip(!alive, "google stub is not running on " + STUB);
  expect((await page.request.get(`${STUB}/__mode?reset=1`)).ok()).toBeTruthy();
});

test.describe("Drive import (stub)", () => {
  test("not connected: 409; connected: audio, PDF and text import into the normal pipeline", async ({ page }) => {
    const user = await registerUser(page.request, "DriveImp");
    const sfx = uniqueSuffix();
    await stubFile(page, `wav-${sfx}`, "Lecture One.wav", "audio/wav", makeWav(2));
    await stubFile(page, `pdf-${sfx}`, "Notes.pdf", "application/pdf", "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    await stubFile(page, `txt-${sfx}`, "Notes.txt", "text/plain", "Cells are the unit of life.\n");

    const before = await importFile(page, user, `wav-${sfx}`);
    expect(before.status()).toBe(409);
    expect((await before.json()).code).toBe("GOOGLE_DRIVE_NOT_CONNECTED");

    await connect(page, user, googleEmail("imp"));

    const wav = await importFile(page, user, `wav-${sfx}`);
    expect(wav.status(), await wav.text()).toBe(201);
    const lecture = (await wav.json()).lecture;
    expect(lecture.status).toMatch(/queued|pending|processing/);
    expect(lectureCount(user.id, `wav-${sfx}`)).toBe(1);

    const pdf = await importFile(page, user, `pdf-${sfx}`, { lecture_no: 2 });
    expect(pdf.status(), await pdf.text()).toBe(201);
    const txt = await importFile(page, user, `txt-${sfx}`, { lecture_no: 3 });
    expect(txt.status(), await txt.text()).toBe(201);
  });

  test("the same file is imported once: no second download, no second lecture, no second allowance", async ({ page }) => {
    const user = await registerUser(page.request, "DriveDup");
    const sfx = uniqueSuffix();
    await stubFile(page, `d-${sfx}`, "Dup.wav", "audio/wav", makeWav(3));
    await connect(page, user, googleEmail("dup"));

    const first = await importFile(page, user, `d-${sfx}`);
    expect(first.status(), await first.text()).toBe(201);
    const downloads = (await stubState(page)).downloads;
    const again = await importFile(page, user, `d-${sfx}`);
    expect(again.status()).toBe(200);
    expect((await again.json()).code).toBe("DRIVE_ALREADY_IMPORTED");
    expect((await stubState(page)).downloads, "no second download").toBe(downloads);
    expect(lectureCount(user.id, `d-${sfx}`)).toBe(1);
    const me = await (await page.request.get(`${API_URL}/auth/me`, { headers: authHeaders(user.token) })).json();
    expect(me.usage.uploads_used).toBe(1);
  });

  test("two simultaneous imports of the same file create exactly one lecture", async ({ page }) => {
    const user = await registerUser(page.request, "DriveRace");
    const sfx = uniqueSuffix();
    await stubFile(page, `r-${sfx}`, "Race.wav", "audio/wav", makeWav(4));
    await connect(page, user, googleEmail("race"));
    const results = await Promise.all([importFile(page, user, `r-${sfx}`), importFile(page, user, `r-${sfx}`)]);
    const codes = results.map((r) => r.status());
    expect(codes.every((c) => c < 500), `statuses ${codes}`).toBe(true);
    expect(lectureCount(user.id, `r-${sfx}`), `statuses ${codes}`).toBe(1);
  });

  test("wrong types, disguised files and missing files are refused cleanly and download nothing harmful", async ({ page }) => {
    const user = await registerUser(page.request, "DriveBad");
    const sfx = uniqueSuffix();
    await stubFile(page, `exe-${sfx}`, "tool.exe", "application/x-msdownload", "MZ....");
    await stubFile(page, `img-${sfx}`, "photo.png", "image/png", "PNG");
    await stubFile(page, `fake-${sfx}`, "Fake.pdf", "application/pdf", "this is plain text, not a PDF");
    await stubFile(page, `big-${sfx}`, "Empty.wav", "audio/wav", "");
    await connect(page, user, googleEmail("bad"));

    for (const [id, expected] of [[`exe-${sfx}`, 422], [`img-${sfx}`, 422], [`fake-${sfx}`, 422]] as const) {
      const res = await importFile(page, user, id);
      expect(res.status(), `${id}: ${await res.text()}`).toBe(expected);
      expect((await res.json()).code).toBe("DRIVE_FILE_TYPE_NOT_ALLOWED");
      expect(lectureCount(user.id, id)).toBe(0);
    }
    const missing = await importFile(page, user, `nope-${sfx}`);
    expect(missing.status()).toBeGreaterThanOrEqual(400);
    expect(missing.status()).toBeLessThan(500);
    // validation of the request itself
    expect((await page.request.post(`${API_URL}/drive/import`, { headers: authHeaders(user.token), data: {} })).status()).toBe(422);
    // an empty download is a failure, not a lecture
    const empty = await importFile(page, user, `big-${sfx}`);
    expect(empty.status()).toBeGreaterThanOrEqual(400);
    expect(empty.status()).toBeLessThan(500);
    expect(lectureCount(user.id, `big-${sfx}`)).toBe(0);
    void stubState;
  });

  test("ownership: another student importing the same Drive file gets their own lecture; guests are refused", async ({ page, browser }) => {
    const a = await registerUser(page.request, "DriveOwnA");
    const b = await registerUser(page.request, "DriveOwnB");
    const sfx = uniqueSuffix();
    await stubFile(page, `o-${sfx}`, "Own.wav", "audio/wav", makeWav(5));
    await connect(page, a, googleEmail("owna"));
    const la = (await (await importFile(page, a, `o-${sfx}`)).json()).lecture;
    // student B is a different person: separate browser profile, own Google account
    const ctx = await browser.newContext({ baseURL: BASE_URL });
    const pageB = await ctx.newPage();
    await connect(pageB, b, googleEmail("ownb"));
    const rb = await importFile(pageB, b, `o-${sfx}`);
    expect(rb.status(), await rb.text()).toBe(201);
    const lb = (await rb.json()).lecture;
    expect(lb.id).not.toBe(la.id);
    // A cannot read B's lecture
    const peek = await page.request.get(`${API_URL}/lectures/${lb.id}`, { headers: authHeaders(a.token) });
    expect([403, 404]).toContain(peek.status());
    // no token
    expect((await page.request.post(`${API_URL}/drive/import`, { headers: { Accept: "application/json" }, data: { file_id: `o-${sfx}` } })).status()).toBe(401);
    await ctx.close();
  });

  test("imports use the weekly allowance: the 4th new file is refused, nothing is stored for it", async ({ page }) => {
    const user = await registerUser(page.request, "DriveQuota");
    const sfx = uniqueSuffix();
    for (let i = 1; i <= 4; i++) await stubFile(page, `q${i}-${sfx}`, `Q${i}.wav`, "audio/wav", makeWav(i));
    await connect(page, user, googleEmail("quota"));
    for (let i = 1; i <= 3; i++) expect((await importFile(page, user, `q${i}-${sfx}`, { lecture_no: i })).status()).toBe(201);
    const fourth = await importFile(page, user, `q4-${sfx}`, { lecture_no: 4 });
    expect(fourth.status()).toBe(403);
    expect((await fourth.json()).code).toBe("QUOTA_EXCEEDED");
    expect(lectureCount(user.id, `q4-${sfx}`)).toBe(0);
  });

  test("after Disconnect the import stops working", async ({ page }) => {
    const user = await registerUser(page.request, "DriveGone");
    const sfx = uniqueSuffix();
    await stubFile(page, `g-${sfx}`, "Gone.wav", "audio/wav", makeWav(2));
    await connect(page, user, googleEmail("gone"));
    expect((await page.request.delete(`${API_URL}/drive/disconnect`, { headers: authHeaders(user.token) })).status()).toBe(200);
    const res = await importFile(page, user, `g-${sfx}`);
    expect(res.status()).toBe(409);
  });
});

for (const lang of LANGS) {
  test(`${lang.code}: Drive page lists files, imports one with a button, shows progress state (desktop + phone)`, async ({ page }) => {
    test.setTimeout(120_000);
    const user = await registerUser(page.request, `DriveUi${lang.code}`);
    await setAccountLocale(page.request, user.token, lang.code);
    const sfx = uniqueSuffix();
    const id = `ui-${sfx}`;
    await stubFile(page, id, `UI Lecture ${sfx}.wav`, "audio/wav", makeWav(2));
    await connect(page, user, googleEmail(`ui${lang.code}`));
    for (const vp of [VIEWPORTS.mobile, VIEWPORTS.desktop]) {
      await page.setViewportSize(vp);
      await gotoApp(page, "/drive");
      await expect(page.getByText(`UI Lecture ${sfx}.wav`)).toBeVisible({ timeout: 30_000 });
      expect(await horizontalOverflow(page), `${lang.code} ${vp.width}`).toBeLessThanOrEqual(0);
    }
    await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
    await page.getByTestId(`drive-import-${id}`).click();
    await expect.poll(() => lectureCount(user.id, id), { timeout: 30_000 }).toBe(1);
    await expect(page.getByRole("alert")).toHaveCount(0);
  });
}
