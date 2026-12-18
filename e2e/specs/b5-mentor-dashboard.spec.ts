// e2e-phase: base
import type { APIRequestContext, Page } from "@playwright/test";
import { API_URL } from "../support/env";
import { authHeaders, expect, test } from "../support/fixtures";
import { createMentor, createStudent } from "../support/roles";
import { LANGS, horizontalOverflow, type LangCode } from "../support/lang";
import { loadAppDict, type AppDictAny } from "../support/app-dict";
import {
  PHONE,
  bookViaApi,
  closeOpenedContexts,
  openAs,
  sessionAction,
  slotDays,
} from "../support/b5-mentor-helpers";
import { startSessionNow } from "../support/sessions-b4-helpers";

/**
 * Feature #35: the /mentor home shows the provider's own data, never sample figures.
 * (No payouts, payment processing or pricing rules are touched.)
 */
const SAMPLE = ["Aisha Noor", "Yusuf Karim", "Mia Johnson", "Liam Park", "Noa Ben", "$2,840", "Psychologist", "Gold", "Dr. Chen"];

let appSections: Record<"en" | "ar" | "he", AppDictAny>;
test.beforeAll(async () => {
  appSections = await loadAppDict();
});
test.afterEach(() => closeOpenedContexts());

const statCard = (page: Page, label: string) =>
  page.locator('div[class*="shadow-soft"]').filter({ hasText: label }).first();

async function mentorJson(request: APIRequestContext, token: string, path: string) {
  const res = await request.get(`${API_URL}${path}`, { headers: authHeaders(token) });
  expect(res.status(), await res.text()).toBe(200);
  return (await res.json()).data ?? (await res.json());
}

test.describe("mentor dashboard shows real data (EN)", () => {
  test("a new provider sees empty states and real prices, no invented figures", async ({
    browser,
    request,
  }) => {
    const t = appSections.en;
    const mentor = await createMentor(request, { label: "DashEmpty" });
    const page = await openAs(browser, mentor, { request });
    await page.goto("/mentor");
    await expect(page.getByRole("heading", { name: new RegExp(mentor.name.split(" ")[0]) })).toBeVisible();
    // real profession from the profile (createMentor sets "Tutor"), not the old "Psychologist" sample
    await expect(page.getByText("Tutor", { exact: true })).toBeVisible();

    await expect(statCard(page, t.mentor.activeStudents)).toContainText("0");
    await expect(statCard(page, t.mentor.avgRating)).toContainText("—");
    await expect(statCard(page, t.mentor.earningsMtd)).toContainText("$0.00");
    // prices come from the profile ($20 chat, $30 zoom in createMentor)
    await expect(page.getByText("$20", { exact: true })).toBeVisible();
    await expect(page.getByText("$30", { exact: true })).toBeVisible();
    // empty states instead of invented rows
    await expect(page.getByText(t.mentorSessions.empty).first()).toBeVisible();
    await expect(page.getByText(t.mentorReviews.empty)).toBeVisible();
    await expect(page.getByText(t.mentor.unreadNone)).toBeVisible();
    // availability: createMentor opens all 7 days
    await expect(page.locator('div[class*="border-primary"][class*="bg-secondary"]')).toHaveCount(7);
    const body = await page.locator("main").innerText();
    for (const fake of SAMPLE) expect(body, fake).not.toContain(fake);
  });

  test("with bookings and a review the numbers, requests, agenda and review are the real ones; accept works", async ({
    browser,
    request,
  }) => {
    const t = appSections.en;
    const mentor = await createMentor(request, { label: "DashData" });
    const student = await createStudent(request, "DashStu");
    const days = (await slotDays(request, mentor.slug, 14)).filter((d) => d.slots.length > 2);
    const book = async (i: number) => {
      const day = days[i];
      const res = await bookViaApi(request, student.token, mentor.slug, day.date, day.slots[0], {
        topic: `Real topic ${i}`,
      });
      expect(res.status(), await res.text()).toBeLessThan(300);
      return (await res.json()).data.id as number;
    };
    const done = await book(0);
    const upcoming = await book(1);
    const pending = await book(2);
    expect((await sessionAction(request, mentor.token, done, "accept")).status()).toBeLessThan(300);
    expect((await sessionAction(request, mentor.token, upcoming, "accept")).status()).toBeLessThan(300);
    startSessionNow(done);
    expect((await sessionAction(request, mentor.token, done, "complete")).status()).toBeLessThan(300);
    const review = await request.post(`${API_URL}/sessions/${done}/review`, {
      headers: authHeaders(student.token),
      data: { rating: 5, comment: "Genuinely helpful session" },
    });
    expect(review.status(), await review.text()).toBeLessThan(300);

    const page = await openAs(browser, mentor, { request });
    await page.goto("/mentor");

    // figures match the API the other screens use
    const students = await mentorJson(request, mentor.token, "/mentor/students");
    await expect(statCard(page, t.mentor.activeStudents)).toContainText(String(students.length));
    const summary = await mentorJson(request, mentor.token, "/mentor/earnings/summary");
    await expect(statCard(page, t.mentor.earningsMtd)).toContainText(`$${summary.this_month.toFixed(2)}`);
    await expect(statCard(page, t.mentor.avgRating)).toContainText("5.0");

    // agenda: the confirmed session and the pending one, with the student's real name and topic
    await expect(page.getByText(student.name).first()).toBeVisible();
    await expect(page.getByText("Real topic 1")).toBeVisible();
    await expect(page.getByText("Real topic 2").first()).toBeVisible();
    // the review the student wrote
    await expect(page.getByText("Genuinely helpful session")).toBeVisible();

    // incoming request: accept it from the dashboard
    const accept = page.getByRole("button", { name: t.mentor.accept });
    await expect(accept).toHaveCount(1);
    await accept.click();
    await expect(page.getByText(t.mentorSessions.accepted)).toBeVisible();
    await expect(page.getByRole("button", { name: t.mentor.accept })).toHaveCount(0);
    const list = await mentorJson(request, mentor.token, "/sessions?scope=mentor");
    expect(list.find((s: { id: number }) => s.id === pending).status).toBe("upcoming");
  });

  test("editing prices on the dashboard saves to the profile", async ({ browser, request }) => {
    const t = appSections.en;
    const mentor = await createMentor(request, { label: "DashPrice" });
    const page = await openAs(browser, mentor, { request });
    await page.goto("/mentor");
    await page.getByRole("button", { name: t.mentor.edit }).click();
    const inputs = page.getByRole("dialog").locator('input[type="number"]');
    await inputs.nth(0).fill("11");
    await inputs.nth(1).fill("22");
    await page.getByRole("button", { name: t.mentor.savePricing }).click();
    await expect(page.getByText(t.mentorB4.saved)).toBeVisible();
    await expect(page.getByText("$11", { exact: true })).toBeVisible();
    const profile = await mentorJson(request, mentor.token, "/mentor/profile");
    expect(Number(profile.chat_price)).toBe(11);
    expect(Number(profile.zoom_price)).toBe(22);
  });

  test("earnings: payout/export controls do nothing, so they are disabled; figures come from the API", async ({
    browser,
    request,
  }) => {
    const t = appSections.en;
    const mentor = await createMentor(request, { label: "DashEarn" });
    const page = await openAs(browser, mentor, { request });
    await page.goto("/mentor/earnings");
    await expect(page.getByRole("button", { name: t.mentorEarnings.withdraw })).toBeDisabled();
    await expect(page.getByRole("button", { name: t.mentorEarnings.export })).toBeDisabled();
    await expect(page.getByText(t.mentorEarnings.empty)).toBeVisible();
    // Available balance / Lifetime are hidden until payment tracking exists; This month and Pending stay
    await expect(page.getByText(t.mentorEarnings.availableBalance)).toHaveCount(0);
    await expect(page.getByText(t.mentorEarnings.lifetime)).toHaveCount(0);
    const summary = await mentorJson(request, mentor.token, "/mentor/earnings/summary");
    await expect(statCard(page, t.mentorEarnings.thisMonth)).toContainText(
      `$${summary.this_month.toFixed(2)}`,
    );
    await expect(statCard(page, t.mentorEarnings.pending)).toContainText(
      `$${summary.pending.toFixed(2)}`,
    );
    // the dashboard card shows the same figures and no balance row
    await page.goto("/mentor");
    await expect(page.getByText(t.mentorEarnings.availableBalance)).toHaveCount(0);
    await expect(page.getByText(t.mentorEarnings.thisMonth).first()).toBeVisible();
  });
});

for (const lang of LANGS.filter((l) => l.code !== "en")) {
  test(`${lang.code} phone: dashboard is translated, RTL and free of sample data`, async ({
    browser,
    request,
  }) => {
    const t = appSections[lang.code as LangCode];
    const mentor = await createMentor(request, { label: `DashRtl${lang.code}` });
    const page = await openAs(browser, mentor, { lang: lang.code, viewport: PHONE, request });
    await page.goto("/mentor");
    await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
    await expect(page.getByText(t.mentor.availabilityHintLive)).toBeVisible();
    await expect(page.getByText(t.mentor.unreadNone)).toBeVisible();
    await expect(page.getByText(t.mentorSessions.empty).first()).toBeVisible();
    expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
    const body = await page.locator("main").innerText();
    for (const fake of SAMPLE) expect(body, fake).not.toContain(fake);
  });
}
