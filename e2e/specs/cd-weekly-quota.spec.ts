// e2e-phase: base
import { API_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  registerUser,
  signInWithToken,
  test,
  type TestUser,
} from "../support/fixtures";
import { expectJson, makeWav, type Json } from "../support/flow-helpers";
import { LANGS, VIEWPORTS, horizontalOverflow, setAccountLocale } from "../support/lang";
import { phpEval } from "../support/roles";

/**
 * Client decision 2026-11-27 (#15): Free plan = 3 lectures per week, each up to 120 minutes, renewing weekly.
 * Enforced by the backend with an atomic reservation; a duplicate submit or a retry never consumes a second slot.
 */

type Req = import("@playwright/test").APIRequestContext;

function upload(request: Req, user: TestUser, seconds: number, no: number, extra: Record<string, string | number> = {}) {
  return request.post(`${API_URL}/lectures`, {
    headers: authHeaders(user.token),
    multipart: {
      audio: { name: `q${seconds}.wav`, mimeType: "audio/wav", buffer: makeWav(seconds) },
      course_name: "Quota course",
      lecture_no: no,
      language: "en",
      ...extra,
    },
  });
}

async function usage(request: Req, user: TestUser): Promise<Json> {
  const me = await expectJson(await request.get(`${API_URL}/auth/me`, { headers: authHeaders(user.token) }), 200);
  return me.usage as Json;
}

test.describe("weekly allowance (API)", () => {
  test("3 lectures per week, the 4th is refused with the renewal date; usage reports it", async ({ request }) => {
    const user = await registerUser(request, "QuotaFour");
    const before = await usage(request, user);
    expect(before.mode).toBe("weekly");
    expect(before.uploads_limit).toBe(3);
    expect(before.max_lecture_minutes).toBe(120);

    for (let i = 1; i <= 3; i++) {
      expect((await upload(request, user, i, i)).status(), `lecture ${i}`).toBe(201);
    }
    const fourth = await upload(request, user, 4, 4);
    expect(fourth.status()).toBe(403);
    const body = await fourth.json();
    expect(body.code).toBe("QUOTA_EXCEEDED");
    expect(body.renews_at).toBeTruthy();

    const after = await usage(request, user);
    expect(after.uploads_used).toBe(3);
    expect(after.remaining).toBe(0);
  });

  test("the same file submitted twice is one lecture and uses one slot (duplicate prevention)", async ({ request }) => {
    const user = await registerUser(request, "QuotaDup");
    const a = await upload(request, user, 2, 1);
    const b = await upload(request, user, 2, 1);
    expect(a.status()).toBe(201);
    expect([200, 201]).toContain(b.status());
    const idA = (await a.json()).lecture.id;
    expect(idA).toBeGreaterThan(0);
    expect((await b.json()).lecture.id).toBe(idA);
    expect((await usage(request, user)).uploads_used).toBe(1);
  });

  test("concurrent uploads can never exceed the allowance (atomic reservation)", async ({ request }) => {
    const user = await registerUser(request, "QuotaRace");
    const results = await Promise.all([1, 2, 3, 4, 5, 6].map((n) => upload(request, user, n, n)));
    const codes = results.map((r) => r.status());
    expect(codes.filter((c) => c === 201).length, `statuses ${codes}`).toBe(3);
    expect(codes.filter((c) => c === 403).length).toBe(3);
    expect((await usage(request, user)).uploads_used).toBe(3);
    const rows = phpEval<number>(`echo json_encode(App\\Models\\Lecture::where('user_id', $args['id'])->count());`, { id: user.id });
    expect(rows).toBe(3);
  });

  test("the allowance renews when a new week starts, and allowances are per user", async ({ request }) => {
    const user = await registerUser(request, "QuotaRenew");
    const other = await registerUser(request, "QuotaOther");
    for (let i = 1; i <= 3; i++) expect((await upload(request, user, i, i)).status()).toBe(201);
    expect((await upload(request, user, 4, 4)).status()).toBe(403);
    // another student is untouched
    expect((await upload(request, other, 1, 1)).status()).toBe(201);

    // move this user's reservations into last week (disposable DB only)
    phpEval(
      `App\\Models\\LectureQuotaSlot::where('user_id', $args['id'])->update(['week_start' => now()->subWeeks(2)->toDateString()]); echo json_encode(true);`,
      { id: user.id },
    );
    const renewed = await usage(request, user);
    expect(renewed.uploads_used).toBe(0);
    expect((await upload(request, user, 5, 5)).status(), "renewed week accepts a lecture").toBe(201);
  });

  test("a failed lecture that is retried does not consume another slot", async ({ request }) => {
    const user = await registerUser(request, "QuotaRetry");
    const first = await upload(request, user, 1, 1);
    expect(first.status()).toBe(201);
    const id = (await first.json()).lecture.id as number;
    expect(id).toBeGreaterThan(0);
    phpEval(`App\\Models\\Lecture::whereKey($args['id'])->update(['status' => 'failed']); echo json_encode(true);`, { id });
    const used = (await usage(request, user)).uploads_used as number;
    const retry = await request.post(`${API_URL}/lectures/${id}/retry`, { headers: authHeaders(user.token) });
    expect(retry.status(), await retry.text()).toBe(200);
    expect((await usage(request, user)).uploads_used).toBe(used);
  });

  test("a 121-minute lecture is refused, a 120-minute one is accepted, and neither is miscounted", async ({ request }) => {
    const user = await registerUser(request, "QuotaLen");
    // 8-bit mono at 100 Hz: one byte per 10 ms, so the file is real audio of the stated length but under 1 MB
    const wavOfMinutes = (minutes: number) => {
      const bytes = minutes * 60 * 100;
      const h = Buffer.alloc(44);
      h.write("RIFF", 0);
      h.writeUInt32LE(36 + bytes, 4);
      h.write("WAVEfmt ", 8);
      h.writeUInt32LE(16, 16);
      h.writeUInt16LE(1, 20);
      h.writeUInt16LE(1, 22);
      h.writeUInt32LE(100, 24);
      h.writeUInt32LE(100, 28);
      h.writeUInt16LE(1, 32);
      h.writeUInt16LE(8, 34);
      h.write("data", 36);
      h.writeUInt32LE(bytes, 40);
      return Buffer.concat([h, Buffer.alloc(bytes, 128)]);
    };
    const send = (minutes: number, no: number) =>
      request.post(`${API_URL}/lectures`, {
        headers: authHeaders(user.token),
        multipart: {
          audio: { name: `long${minutes}.wav`, mimeType: "audio/wav", buffer: wavOfMinutes(minutes) },
          course_name: "Quota course",
          lecture_no: no,
          language: "en",
        },
      });
    const tooLong = await send(121, 1);
    expect(tooLong.status(), await tooLong.text()).toBe(422);
    expect((await tooLong.json()).code).toBe("LECTURE_TOO_LONG");
    expect((await usage(request, user)).uploads_used, "a refused upload consumes nothing").toBe(0);

    const ok = await send(120, 2);
    expect(ok.status(), await ok.text()).toBe(201);
    expect((await usage(request, user)).uploads_used).toBe(1);
  });
});

for (const lang of LANGS) {
  test(`${lang.code}: dashboard shows the weekly allowance, remaining and renewal (desktop + phone)`, async ({ page, request }) => {
    test.setTimeout(90_000);
    const user = await registerUser(request, `QuotaUi${lang.code}`);
    await setAccountLocale(request, user.token, lang.code);
    expect((await upload(request, user, 1, 1)).status()).toBe(201);
    await signInWithToken(page, user.token);
    for (const vp of [VIEWPORTS.desktop, VIEWPORTS.mobile]) {
      await page.setViewportSize(vp);
      await gotoApp(page, "/dashboard");
      await expect(page.getByTestId("dashboard-allowance-heading")).toBeVisible({ timeout: 20_000 });
      await expect(page.getByTestId("dashboard-allowance-text")).toContainText(/1/);
      await expect(page.getByTestId("dashboard-allowance-text")).toContainText(/3/);
      await expect(page.getByTestId("dashboard-allowance-remaining")).toBeVisible();
      expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
    }
    await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
    // the Subscription page tells the same story
    await gotoApp(page, "/profile/subscription");
    await expect(page.locator("main, body").first()).toContainText(/1/);
    await expect(page.getByText(/Monthly uploads|uploads this month/i)).toHaveCount(0);
  });
}
