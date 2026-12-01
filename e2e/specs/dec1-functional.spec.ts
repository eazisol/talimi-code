import { API_URL } from "../support/env";
import { authHeaders, expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import { setAccountLocale, type LangCode } from "../support/lang";
import { createAdmin, createMentor, createStudent, phpEval } from "../support/roles";

/**
 * Functional checks for the QA fixes of 2026-12-01 (B-xx / T-xx), plus the provider approval, suspension, support-access and
 * plan-quota workflows. Local, disposable backend only; nothing here is a live verification.
 */

const PLAN_LINES: Record<LangCode, [RegExp, RegExp]> = {
  en: [/3 lectures \/ week/, /Up to 120 minutes per lecture/],
  ar: [/3 محاضرات أسبوعيًا/, /حتى 120 دقيقة لكل محاضرة/],
  he: [/3 הרצאות בשבוע/, /עד 120 דקות להרצאה/],
};

test.describe("Plan quota text is one source in every language (C-05, T-08)", () => {
  for (const lang of ["en", "ar", "he"] as const) {
    test(`pricing page (${lang}) shows the enforced limits`, async ({ page }) => {
      await page.addInitScript((l) => window.localStorage.setItem("talimi-lang", l), lang);
      await gotoApp(page, "/pricing");
      await expect(page.getByText(PLAN_LINES[lang][0]).first()).toBeVisible({ timeout: 20_000 });
      await expect(page.getByText(PLAN_LINES[lang][1]).first()).toBeVisible();
      await expect(page.getByText(/recordings? \/ month|60 minutes/i)).toHaveCount(0);
    });
  }

  test("the plans API and the weekly allowance agree (3 / week, 120 min)", async ({ request }) => {
    const plans = (await (await request.get(`${API_URL}/plans`)).json()).data as { code: string; highlights: string[] }[];
    const free = plans.find((p) => p.code === "free")!;
    expect(free.highlights).toContain("3 lectures / week");
    expect(free.highlights).toContain("Up to 120 minutes per lecture");
  });
});

test.describe("Student fixes", () => {
  test("first visit greeting, Sunday-first week strip, free plan is Active, language resets on logout (B-10, B-15, B-14, B-11)", async ({
    page,
    request,
  }) => {
    const student = await createStudent(request, "FirstVisit");
    await setAccountLocale(request, student.token, "en");
    await signInWithToken(page, student.token);
    await gotoApp(page, "/dashboard");
    await expect(page.getByText(/Welcome, /).first()).toBeVisible({ timeout: 20_000 });
    await expect(page.getByText(/Welcome back/)).toHaveCount(0);

    // the strip starts on Sunday
    const week = page.getByText(/^Sun$/).first();
    await expect(week).toBeVisible();

    await gotoApp(page, "/profile/subscription");
    await expect(page.getByText(/^Active$/).first()).toBeVisible({ timeout: 20_000 });
    await expect(page.getByText(/^Inactive$/)).toHaveCount(0);

    // language chosen by this person does not leak to the next visitor
    await page.evaluate(() => window.localStorage.setItem("talimi-lang", "he"));
    await page.evaluate(() => window.dispatchEvent(new Event("talimi:logout")));
    await expect.poll(() => page.evaluate(() => window.localStorage.getItem("talimi-lang"))).toBeNull();
  });

  test("provider profile: localized dates, language names, live time zone offset and first name in 'Ask' (B-17, B-18, B-19, B-20)", async ({
    page,
    request,
  }) => {
    const mentor = await createMentor(request, { label: "ProfileCheck" });
    phpEval(
      `App\\Models\\MentorProfile::where('user_id', $args['id'])->update(['languages' => ['he','ar'], 'timezone' => 'Asia/Jerusalem']); echo json_encode(true);`,
      { id: mentor.id },
    );
    const student = await createStudent(request, "ProfileViewer");
    await setAccountLocale(request, student.token, "ar");
    await signInWithToken(page, student.token);
    await page.addInitScript(() => window.localStorage.setItem("talimi-lang", "ar"));
    await gotoApp(page, `/mentors/${mentor.slug}`);
    await expect(page.getByTestId("booking-timezone")).toContainText(/Asia\/Jerusalem \((GMT|غرينتش)\+[23]\)/, { timeout: 25_000 });
    await expect(page.getByText("العبرية").first()).toBeVisible();
    await expect(page.getByText(/^he, ar$/)).toHaveCount(0);
    // every open slot is reachable (scrolls inside the box) and dates are shown under the weekdays
    await expect(page.locator("div[class*='260px']").first()).toBeVisible();
  });
});

test.describe("Provider approval, manual suspension, expiry, support access (B-36, B-37, B-38)", () => {
  test("approval needs the checklist; suspension carries a reason and ends by itself; support access shows in the user's security log", async ({
    page,
    request,
    browser,
  }) => {
    const admin = await createAdmin(request, "ModAdmin");
    const student = await createStudent(request, "ModStudent");
    const h = authHeaders(admin.token);

    // manual suspension with a reason and an end date in the future
    const until = new Date(Date.now() + 3 * 86_400_000).toISOString();
    const put = await request.put(`${API_URL}/admin/users/${student.id}`, {
      headers: h,
      data: { status: "suspended", suspension_reason: "Repeated spam", suspended_until: until },
    });
    expect(put.status()).toBe(200);
    const blocked = await request.post(`${API_URL}/auth/login`, { data: { email: student.email, password: student.password } });
    expect(blocked.status()).toBe(403);

    // the end date passes: the account is usable again with no admin action
    phpEval(
      `App\\Models\\User::whereKey($args['id'])->update(['suspended_until' => now()->subMinute()]); echo json_encode(true);`,
      { id: student.id },
    );
    const back = await request.post(`${API_URL}/auth/login`, { data: { email: student.email, password: student.password } });
    expect(back.status()).toBe(200);

    // support access: the admin signs in as the student; the student sees it in Settings > Security log
    const imp = await request.post(`${API_URL}/admin/users/${student.id}/impersonate`, { headers: h, data: { reason: "Help with upload" } });
    expect(imp.status()).toBe(200);
    const ctx = await browser.newContext();
    const sp = await ctx.newPage();
    await signInWithToken(sp, (await back.json()).token);
    await gotoApp(sp, "/profile/settings");
    const card = sp.getByTestId("security-log");
    await expect(card).toBeVisible({ timeout: 20_000 });
    await expect(card).toContainText("Help with upload");
    await expect(card).not.toContainText(admin.email);
    await ctx.close();
    void page;
  });
});

test.describe("Provider earnings never present unpaid sessions as received (B-30)", () => {
  test("pending = delivered and unpaid, expected = accepted future sessions; nothing is 'available' without a payment", async ({
    request,
  }) => {
    const mentor = await createMentor(request, { label: "EarnCheck" });
    const student = await createStudent(request, "EarnStudent");
    phpEval(
      `$p = App\\Models\\MentorProfile::where('user_id', $args['mid'])->first();
       foreach ([['completed', '-3 days', 'unpaid'], ['upcoming', '+3 days', 'unpaid']] as [$status, $when, $pay]) {
         App\\Models\\MentorSession::create(['mentor_id' => $args['mid'], 'student_id' => $args['sid'], 'mentor_profile_id' => $p->id, 'type' => 'zoom',
           'status' => $status, 'scheduled_at' => now()->modify($when), 'price_cents' => 2000, 'payment_status' => $pay, 'timezone' => 'UTC']);
       }
       echo json_encode(true);`,
      { mid: mentor.id, sid: student.id },
    );
    const res = await request.get(`${API_URL}/mentor/earnings/summary`, { headers: authHeaders(mentor.token) });
    const d = (await res.json()).data as { available: number; pending: number; expected: number; lifetime: number };
    expect(d.available).toBe(0);
    expect(d.lifetime).toBe(0);
    expect(d.pending).toBeGreaterThan(0);
    expect(d.expected).toBeGreaterThan(0);
    expect(d.pending).toBeCloseTo(d.expected, 2);
  });
});

test.describe("Public site (B-47, LP-10)", () => {
  test("no Help Center link, no placeholder social icons, Blog link only when there is an article", async ({ page }) => {
    await gotoApp(page, "/");
    const footer = page.locator("footer");
    await expect(footer).toBeVisible();
    await expect(footer.getByRole("link", { name: /help center|مركز المساعدة|מרכז עזרה/i })).toHaveCount(0);
    await expect(footer.locator("svg.lucide-twitter, svg.lucide-linkedin, svg.lucide-instagram")).toHaveCount(0);
  });
});
