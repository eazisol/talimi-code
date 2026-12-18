import type { APIRequestContext } from "@playwright/test";
import { API_URL } from "../support/env";
import { authHeaders, expect, gotoApp, shot, test } from "../support/fixtures";
import { horizontalOverflow } from "../support/lang";
import { createAdmin, createMentor, createStudent, phpEval } from "../support/roles";
import { DESKTOP, PHONE, closeOpenedContexts, openAs } from "../support/b5-mentor-helpers";

/**
 * 2026-12-03 requirements: Admin Expenses, subjects (provider picker, request, admin approval), provider-controlled
 * session materials, post-meeting rating prompt, USD/ILS breakdown, subscription cancellation. Disposable backend only:
 * no provider is contacted, nothing here is "live".
 */

test.afterEach(async () => {
  await closeOpenedContexts();
});

function completedSession(mentorUserId: number, profileId: number, studentId: number) {
  return phpEval<number>(
    `$s = App\\Models\\MentorSession::create(['mentor_profile_id' => $args['p'], 'mentor_id' => $args['m'], 'student_id' => $args['s'], 'type' => 'zoom', 'status' => 'completed', 'scheduled_at' => now()->subDay(), 'completed_at' => now()->subHours(20), 'duration_minutes' => 30, 'timezone' => 'UTC', 'price_cents' => 0, 'payment_status' => 'unpaid']); echo json_encode($s->id);`,
    { p: profileId, m: mentorUserId, s: studentId },
  );
}

test.describe("Admin Expenses", () => {
  test("unknown cost is never zero; a rate prices only later usage; filters and CSV work", async ({
    browser,
    request,
  }) => {
    const admin = await createAdmin(request, "Expenses Admin");
    phpEval(
      `$r = app(App\\Services\\AiUsageRecorder::class); $r->record('gemini', 'e2e-model', 'summarize', null, 900, ['input' => 2000, 'output' => 1000]); $r->record('openai', 'e2e-audio', 'transcribe', null, 700, ['input' => 10, 'output' => 5, 'audio_seconds' => 600]); echo json_encode(true);`,
    );
    const page = await openAs(browser, admin, { viewport: DESKTOP });
    await gotoApp(page, "/admin/expenses");
    await expect(page.getByTestId("expense-totals")).toBeVisible({ timeout: 25_000 });
    await expect(page.getByTestId("expense-totals")).toContainText("Unknown");
    await expect(page.getByTestId("expense-totals")).not.toContainText("0.0000");
    await expect(page.getByTestId("expense-chart")).toBeVisible();
    await shot(page, "dec3-expenses-unknown");

    // add an official-style rate (effective yesterday): it must NOT re-price the earlier rows
    const rate = page.getByTestId("rates-card");
    await rate.locator("input").first().fill("e2e-model");
    await rate.getByLabel(/Price per 1,000,000/i).or(rate.locator("input[inputmode=numeric]")).fill("0.5");
    await rate.locator("input[type=date]").fill(new Date(Date.now() - 86_400_000).toISOString().slice(0, 10));
    await rate.getByRole("button", { name: "Add rate" }).click();
    await expect(page.getByText("Rate saved.")).toBeVisible();
    await expect(page.getByTestId("expense-totals")).toContainText("Unknown");

    // filter to one provider
    await page.getByTestId("expense-filters").locator("input").nth(2).fill("openai");
    await expect(page.getByTestId("expense-totals")).toContainText("1");

    // CSV download is a real file
    const [download] = await Promise.all([
      page.waitForEvent("download"),
      page.getByRole("button", { name: "Export CSV" }).click(),
    ]);
    expect(download.suggestedFilename()).toMatch(/\.csv$/);
    expect(await horizontalOverflow(page)).toBe(0);
  });

  test("non-admins cannot read expenses (API)", async ({ request }) => {
    const student = await createStudent(request, "Expenses Student");
    const res = await request.get(`${API_URL}/admin/expenses/summary`, { headers: authHeaders(student.token) });
    expect(res.status()).toBe(403);
  });

  test("phone layout has no horizontal overflow and Arabic renders translated labels", async ({
    browser,
    request,
  }) => {
    const admin = await createAdmin(request, "Expenses AR");
    const page = await openAs(browser, admin, { lang: "ar", viewport: PHONE, request });
    await gotoApp(page, "/admin/expenses");
    await expect(page.getByRole("heading", { name: "المصروفات" }).first()).toBeVisible({ timeout: 25_000 });
    expect(await horizontalOverflow(page)).toBe(0);
    await shot(page, "dec3-expenses-ar-phone");
  });
});

test.describe("Subjects", () => {
  test("provider picks subjects, requests a missing one, admin approves, provider is notified", async ({
    browser,
    request,
  }) => {
    const mentor = await createMentor(request, { label: "Subject Mentor" });
    const admin = await createAdmin(request, "Subject Admin");

    const mp = await openAs(browser, mentor, { viewport: DESKTOP });
    await gotoApp(mp, "/mentor/settings");
    const picker = mp.getByTestId("subject-picker");
    await expect(picker).toBeVisible({ timeout: 25_000 });
    await picker.getByPlaceholder("Search subjects…").fill("nursing");
    await picker.getByRole("button", { name: "Nursing" }).click();
    await picker.getByRole("button", { name: "Save subjects" }).click();
    await expect(mp.getByText("Saved.").first()).toBeVisible();

    const filtered = await request.get(`${API_URL}/mentors?subject=medicine-health--nursing`);
    expect((await filtered.json()).total).toBe(1);

    const missing = mp.getByTestId("subject-missing");
    const name = `E2E Quantum ${Date.now() % 100000}`;
    await missing.getByPlaceholder("Subject name").fill(name);
    await missing.getByRole("button", { name: "Send request" }).click();
    await expect(mp.getByText("Request sent to the admin.")).toBeVisible();

    const ap = await openAs(browser, admin, { viewport: DESKTOP });
    await gotoApp(ap, "/admin/subjects");
    const reqs = ap.getByTestId("subject-requests");
    await expect(reqs.getByText(name)).toBeVisible({ timeout: 25_000 });
    await reqs.locator("li", { hasText: name }).locator("select").selectOption({ label: "Exact Sciences" });
    await reqs.locator("li", { hasText: name }).getByRole("button", { name: "Approve" }).click();
    await expect(ap.getByText("Request updated.")).toBeVisible();
    await shot(ap, "dec3-subjects-admin");

    const notes = await request.get(`${API_URL}/notifications`, { headers: authHeaders(mentor.token) });
    expect(JSON.stringify(await notes.json())).toContain("subject.request_approved");
  });

  test("Hebrew picker shows translated subject names", async ({ browser, request }) => {
    const mentor = await createMentor(request, { label: "Subject HE" });
    const page = await openAs(browser, mentor, { lang: "he", viewport: DESKTOP, request });
    await gotoApp(page, "/mentor/settings");
    const picker = page.getByTestId("subject-picker");
    await expect(picker.getByRole("button", { name: "פסיכולוגיה" })).toBeVisible({ timeout: 25_000 });
    await picker.getByPlaceholder("חיפוש מקצוע…").fill("רפואה");
    await expect(picker.getByRole("button", { name: "רפואה", exact: true })).toBeVisible();
  });
});

test.describe("Session materials and rating prompt", () => {
  test("nothing visible until shared; revoke removes access; prompt for both sides", async ({
    browser,
    request,
  }) => {
    const mentor = await createMentor(request, { label: "Materials Mentor" });
    const student = await createStudent(request, "Materials Student");
    const sessionId = completedSession(mentor.id, mentor.profileId, student.id);

    const mp = await openAs(browser, mentor, { viewport: DESKTOP });
    await gotoApp(mp, "/mentor/sessions");
    await mp.getByRole("tab", { name: /completed/i }).click();
    await mp.getByTestId("materials-toggle-provider").first().click();
    const panel = mp.getByTestId("provider-materials");
    await panel.getByLabel("Summary text").fill("We covered limits and continuity.");
    await panel.getByRole("button", { name: "Save" }).first().click();
    await expect(mp.getByText("Saved.").first()).toBeVisible();

    // student sees nothing yet
    const before = await request.get(`${API_URL}/sessions/${sessionId}/materials`, { headers: authHeaders(student.token) });
    expect((await before.json()).data).toHaveLength(0);

    await panel.getByRole("button", { name: "Share with student" }).first().click();
    await expect(panel.getByRole("button", { name: "Revoke access" }).first()).toBeVisible();

    const sp = await openAs(browser, student, { viewport: DESKTOP });
    await gotoApp(sp, "/sessions");
    await sp.getByRole("tab", { name: /completed/i }).click();
    await sp.getByTestId("materials-toggle-student").first().click();
    await expect(sp.getByTestId("student-materials")).toContainText("We covered limits and continuity.");
    await shot(sp, "dec3-materials-student");

    // revoke -> gone
    await panel.getByRole("button", { name: "Revoke access" }).first().click();
    await expect.poll(async () => {
      const r = await request.get(`${API_URL}/sessions/${sessionId}/materials`, { headers: authHeaders(student.token) });
      return (await r.json()).data.length;
    }).toBe(0);

    // rating prompt on both dashboards
    await gotoApp(sp, "/dashboard");
    await expect(sp.getByTestId("pending-ratings")).toBeVisible({ timeout: 25_000 });
    await gotoApp(mp, "/mentor");
    await expect(mp.getByTestId("pending-ratings")).toBeVisible({ timeout: 25_000 });
  });
});

test.describe("Billing", () => {
  test("USD/ILS breakdown on checkout and subscription cancellation without refund", async ({
    browser,
    request,
  }) => {
    const student = await createStudent(request, "Billing Student");
    phpEval(
      `$plan = App\\Models\\Plan::where('price_cents', '>', 0)->first() ?: App\\Models\\Plan::create(['code' => 'student', 'name' => 'E2E Paid', 'price_cents' => 1000, 'interval' => 'month', 'features' => []]); App\\Models\\Subscription::create(['user_id' => $args['u'], 'plan_id' => $plan->id, 'status' => 'active', 'started_at' => now(), 'ends_at' => now()->addDays(20)]); echo json_encode($plan->price_cents);`,
      { u: student.id },
    );
    const page = await openAs(browser, student, { viewport: DESKTOP });
    await gotoApp(page, "/checkout");
    const bd = page.getByTestId("price-breakdown");
    await expect(bd).toBeVisible({ timeout: 25_000 });
    await expect(bd).toContainText("VAT (18%)");
    await bd.getByLabel("Currency").selectOption("ILS");
    await expect(bd).toContainText(/₪|ILS/);

    await gotoApp(page, "/profile/settings");
    const card = page.getByTestId("subscription-card");
    await expect(card).toContainText("No refund");
    page.once("dialog", (d) => void d.accept());
    await card.getByRole("button", { name: "Stop renewal" }).click();
    await expect(card).toContainText("Renewal stopped");
    await expect(card.getByRole("button", { name: "Stop renewal" })).toHaveCount(0);
    await shot(page, "dec3-subscription-cancelled");
  });
});

test.describe("Commission policy", () => {
  test("an old saved percentage is flagged; the confirmed 5 % policy row clears the warning", async ({
    browser,
    request,
  }) => {
    const admin = await createAdmin(request, "Commission Admin");
    phpEval(
      `App\\Models\\CommissionSetting::create(['model' => 'percentage', 'percentage_rate' => 0.15, 'fixed_fee_cents' => 0, 'currency' => 'ILS', 'note' => 'e2e old setting']); echo json_encode(true);`,
    );
    const page = await openAs(browser, admin, { viewport: DESKTOP });
    await gotoApp(page, "/admin/orders");
    await expect(page.getByTestId("commission-policy-warning")).toBeVisible({ timeout: 25_000 });
    phpEval(`echo json_encode(App\\Support\\CommissionPolicy::apply());`);
    await gotoApp(page, "/admin/orders");
    await expect(page.getByTestId("commission-settings")).toBeVisible({ timeout: 25_000 });
    await expect(page.getByTestId("commission-policy-warning")).toHaveCount(0);
    await shot(page, "dec3-commission-policy");
  });
});
