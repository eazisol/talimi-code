import { execFileSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import type { Page } from "@playwright/test";
import { API_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  registerUser,
  shot,
  signInWithToken,
  test,
  uniqueSuffix,
} from "../support/fixtures";
import {
  LANGS,
  horizontalOverflow,
  probeErrors,
  setAccountLocale,
  type LangCode,
} from "../support/lang";

/**
 * Calendar week grid, local events, mentor sessions and timezone display.
 * No Google involved here (see calendar-google.spec.ts for the OAuth stub).
 */

const backendDir = path.resolve(
  path.dirname(fileURLToPath(import.meta.url)),
  "..",
  "..",
  "backend",
);

const weekdayOf = (date: string) => new Date(`${date}T12:00:00Z`).getUTCDay();
const addDays = (date: string, days: number) =>
  new Date(new Date(`${date}T12:00:00Z`).getTime() + days * 86_400_000).toISOString().slice(0, 10);

async function headerDates(page: Page) {
  return page
    .locator('[data-testid="calendar-day-header"]')
    .evaluateAll((nodes) => nodes.map((n) => (n as HTMLElement).dataset.date ?? ""));
}

/** Jerusalem calendar date for an instant, computed in the test (independent of the browser). */
function jerusalemDate(instant: Date) {
  return new Intl.DateTimeFormat("en-CA", { timeZone: "Asia/Jerusalem" }).format(instant);
}

async function openCalendar(page: Page, token: string) {
  await signInWithToken(page, token);
  await gotoApp(page, "/calendar");
  await expect(page.getByTestId("calendar-grid-area")).toBeVisible();
  await expect(page.getByTestId("calendar-day-header").first()).toBeVisible();
}

/** Seeds one confirmed mentor session for a student straight into the disposable DB. */
function seedSession(studentId: number, scheduledAtUtc: string, topic: string) {
  const code = `
$m = App\\Models\\User::create(['name'=>'Mentor Seed','email'=>'mentor-seed-${uniqueSuffix()}@example.test','password'=>'x','role'=>'mentor']);
$p = App\\Models\\MentorProfile::create(['user_id'=>$m->id,'slug'=>'mentor-seed-'.$m->id,'timezone'=>'Asia/Jerusalem']);
App\\Models\\MentorSession::create(['mentor_profile_id'=>$p->id,'mentor_id'=>$m->id,'student_id'=>${studentId},'type'=>'zoom','status'=>'upcoming','scheduled_at'=>'${scheduledAtUtc}','duration_minutes'=>60,'timezone'=>'Asia/Jerusalem','topic'=>'${topic}']);
echo 'seeded';`;
  execFileSync("php", ["artisan", "tinker", `--execute=${code.replace(/\n/g, " ")}`], {
    cwd: backendDir,
    stdio: "pipe",
  });
}

async function createEventViaApi(
  page: Page,
  token: string,
  body: Record<string, unknown>,
): Promise<number> {
  const res = await page.request.post(`${API_URL}/calendar/events`, {
    headers: authHeaders(token),
    data: body,
  });
  expect(res.status(), await res.text()).toBe(201);
  return (await res.json()).event.id;
}

test.describe("calendar week grid", () => {
  for (const lang of LANGS) {
    test(`Sunday-first week, navigation and today highlight (${lang.code})`, async ({ page }) => {
      const errors = probeErrors(page);
      const user = await registerUser(page.request, `CalWeek-${lang.code}`);
      await setAccountLocale(page.request, user.token, lang.code as LangCode);
      await openCalendar(page, user.token);

      await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);

      // Seven columns, Sunday first, Saturday last, consecutive days.
      const dates = await headerDates(page);
      expect(dates).toHaveLength(7);
      expect(weekdayOf(dates[0])).toBe(0);
      expect(weekdayOf(dates[6])).toBe(6);
      for (let i = 1; i < 7; i++) expect(dates[i]).toBe(addDays(dates[0], i));

      // Today (Jerusalem) is inside the week and is the only highlighted header.
      const today = jerusalemDate(new Date());
      expect(dates).toContain(today);
      const current = page.locator('[data-testid="calendar-day-header"][aria-current="date"]');
      await expect(current).toHaveCount(1);
      await expect(current).toHaveAttribute("data-date", today);

      // Without Google the grid is still shown (it holds Talimi's own events), plus a sync prompt.
      await expect(page.getByTestId("calendar-sync-banner")).toBeVisible();

      // Next / previous move exactly one week and keep the Sunday start.
      const label = page.getByTestId("calendar-range-label");
      const first = await label.innerText();
      const range = page.locator("div.flex.flex-wrap.items-center.gap-2.text-sm.font-medium");
      const arrows = range.locator("> button.h-8.w-8");
      await arrows.last().click(); // next (in RTL the chevrons are mirrored, not swapped)
      await expect.poll(async () => (await headerDates(page))[0]).toBe(addDays(dates[0], 7));
      expect(await label.innerText()).not.toBe(first);
      await arrows.first().click();
      await arrows.first().click();
      await expect.poll(async () => (await headerDates(page))[0]).toBe(addDays(dates[0], -7));
      expect(weekdayOf((await headerDates(page))[0])).toBe(0);

      // Today returns to the current week.
      await page.getByTestId("calendar-today").click();
      await expect.poll(async () => (await headerDates(page))[0]).toBe(dates[0]);

      expect(await horizontalOverflow(page), "page-level horizontal overflow").toBeLessThanOrEqual(
        0,
      );
      await shot(page, `calendar-week-${lang.code}`);
      expect(errors.errors, errors.errors.join("\n")).toEqual([]);
    });
  }

  for (const [from, to] of [
    ["2026-10-22", "2026-10-29"], // clocks go back Sun 2026-10-25 (25-hour day)
    ["2026-03-24", "2026-03-31"], // clocks go forward Fri 2026-03-27 (23-hour day)
  ]) {
    test(`every day appears exactly once across the DST change (${from})`, async ({ page }) => {
      const user = await registerUser(page.request, "CalDst");
      await openCalendar(page, user.token);
      await page.locator('input[type="date"]').first().fill(from);
      await page.locator('input[type="date"]').nth(1).fill(to);
      const expected = Array.from({ length: 8 }, (_, i) => addDays(from, i));
      await expect.poll(() => headerDates(page)).toEqual(expected);
    });
  }

  test("phone viewport: grid scrolls inside its card, page does not overflow", async ({
    browser,
  }) => {
    const context = await browser.newContext({
      viewport: { width: 390, height: 844 },
      isMobile: true,
      hasTouch: true,
    });
    const page = await context.newPage();
    const user = await registerUser(page.request, "CalPhone");
    await setAccountLocale(page.request, user.token, "ar");
    await openCalendar(page, user.token);

    await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
    expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
    expect(await headerDates(page)).toHaveLength(7);
    await shot(page, "calendar-week-phone-ar");
    await context.close();
  });
});

test.describe("local calendar events", () => {
  test("create, edit and delete an event through the UI (stored locally, owner only)", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "CalLocal");
    const other = await registerUser(page.request, "CalOther");
    await openCalendar(page, user.token);

    const dates = await headerDates(page);
    const day = dates[3]; // Wednesday of the current week
    const title = `Study ${uniqueSuffix()}`;

    await page.getByTestId("calendar-add-event").click();
    await page.locator("#event-title").fill(title);
    await page.locator("#event-date").fill(day);
    await page.locator("#event-start").fill("10:00");
    await page.locator("#event-end").fill("11:30");
    await page.locator("form button[type=submit]").click();

    const block = page.getByTestId("calendar-block").filter({ hasText: title });
    await expect(block).toHaveCount(1);
    await expect(block).toHaveAttribute("data-source", "event");

    // The API holds it as UTC: 10:00 Jerusalem is 08:00Z or 07:00Z depending on DST.
    const items = await (
      await page.request.get(`${API_URL}/calendar/items?start=${day}&end=${day}`, {
        headers: authHeaders(user.token),
      })
    ).json();
    const stored = items.data.find((i: { title: string }) => i.title === title);
    expect(stored).toBeTruthy();
    expect(new Date(stored.ends_at).getTime() - new Date(stored.starts_at).getTime()).toBe(
      90 * 60_000,
    );

    // Another user sees nothing and cannot touch it.
    const foreign = await page.request.get(`${API_URL}/calendar/items?start=${day}&end=${day}`, {
      headers: authHeaders(other.token),
    });
    expect((await foreign.json()).data).toHaveLength(0);
    const hijack = await page.request.delete(`${API_URL}/calendar/events/${stored.event_id}`, {
      headers: authHeaders(other.token),
    });
    expect(hijack.status()).toBe(404);

    // Edit.
    await block.click();
    await page.getByTestId("event-edit").click();
    await page.locator("#event-title").fill(`${title} v2`);
    await page.locator("form button[type=submit]").click();
    await expect(page.getByTestId("calendar-block").filter({ hasText: `${title} v2` })).toHaveCount(
      1,
    );

    // Delete.
    await page
      .getByTestId("calendar-block")
      .filter({ hasText: `${title} v2` })
      .click();
    await page.getByTestId("event-delete").click();
    await expect(page.getByTestId("calendar-block").filter({ hasText: title })).toHaveCount(0);
    await shot(page, "calendar-local-events");
  });

  test("an end before the start is rejected in the form and by the API", async ({ page }) => {
    const user = await registerUser(page.request, "CalBad");
    await openCalendar(page, user.token);
    await page.getByTestId("calendar-add-event").click();
    await page.locator("#event-title").fill("Backwards");
    await page.locator("#event-start").fill("12:00");
    await page.locator("#event-end").fill("11:00");
    await page.locator("form button[type=submit]").click();
    await expect(page.getByRole("alert")).toBeVisible();

    const res = await page.request.post(`${API_URL}/calendar/events`, {
      headers: authHeaders(user.token),
      data: { title: "x", starts_at: "2026-05-01T10:00:00Z", ends_at: "2026-05-01T09:00:00Z" },
    });
    expect(res.status()).toBe(422);
  });

  test("a multi-day all-day event is drawn on every day it covers; overlapping events sit side by side", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "CalMulti");
    await openCalendar(page, user.token);
    const dates = await headerDates(page);

    // Sunday..Tuesday as Jerusalem calendar days (midnight to 23:59:59).
    const startUtc = new Date(`${dates[0]}T00:00:00Z`).getTime() - 3 * 3_600_000;
    const endUtc = new Date(`${dates[2]}T23:59:59Z`).getTime() - 3 * 3_600_000;
    const title = `Camp ${uniqueSuffix()}`;
    await createEventViaApi(page, user.token, {
      title,
      is_all_day: true,
      starts_at: new Date(startUtc).toISOString(),
      ends_at: new Date(endUtc).toISOString(),
    });
    const a = `Overlap A ${uniqueSuffix()}`;
    const b = `Overlap B ${uniqueSuffix()}`;
    for (const t of [a, b]) {
      await createEventViaApi(page, user.token, {
        title: t,
        starts_at: new Date(`${dates[4]}T09:00:00Z`).toISOString(),
        ends_at: new Date(`${dates[4]}T10:00:00Z`).toISOString(),
      });
    }

    await page.reload();
    await expect(page.getByTestId("calendar-day-header").first()).toBeVisible();
    await expect(page.getByTestId("calendar-block").filter({ hasText: title })).toHaveCount(3);

    const boxA = await page.getByTestId("calendar-block").filter({ hasText: a }).boundingBox();
    const boxB = await page.getByTestId("calendar-block").filter({ hasText: b }).boundingBox();
    expect(boxA && boxB).toBeTruthy();
    // Same time, so they must not cover each other horizontally.
    const overlapX =
      Math.min(boxA!.x + boxA!.width, boxB!.x + boxB!.width) - Math.max(boxA!.x, boxB!.x);
    expect(overlapX).toBeLessThanOrEqual(1);
    await shot(page, "calendar-multiday-overlap");
  });
});

test.describe("mentor sessions on the calendar", () => {
  test("a booked session appears for the student and links to no other user", async ({
    page,
    request,
  }) => {
    const student = await registerUser(page.request, "CalSession");
    const stranger = await registerUser(page.request, "CalStranger");
    const topic = `Mentor chat ${uniqueSuffix()}`;

    // Two days from now at 12:00 UTC (14:00 or 15:00 Jerusalem).
    const when = new Date(Date.now() + 2 * 86_400_000);
    when.setUTCHours(12, 0, 0, 0);
    seedSession(student.id, when.toISOString().replace("T", " ").slice(0, 19), topic);

    await openCalendar(page, student.token);
    // The session may fall in next week when today is Friday/Saturday.
    const day = jerusalemDate(when);
    if (!(await headerDates(page)).includes(day)) {
      await page
        .locator("div.flex.flex-wrap.items-center.gap-2.text-sm.font-medium > button.h-8.w-8")
        .last()
        .click();
    }
    await expect(page.getByTestId("calendar-block").filter({ hasText: topic })).toHaveCount(1);

    const strangerItems = await request.get(`${API_URL}/calendar/items?start=${day}&end=${day}`, {
      headers: authHeaders(stranger.token),
    });
    expect((await strangerItems.json()).data).toHaveLength(0);
    await shot(page, "calendar-session");
  });
});

test.describe("timezone display (app timezone, not the browser's)", () => {
  for (const timezoneId of ["Asia/Jerusalem", "America/Los_Angeles", "Pacific/Auckland"]) {
    test(`an event at 10:00Z shows Jerusalem time with the browser in ${timezoneId}`, async ({
      browser,
    }) => {
      const context = await browser.newContext({ timezoneId, locale: "en-US" });
      const page = await context.newPage();
      const user = await registerUser(page.request, "CalTz");

      // Today's Jerusalem date, event at 10:00Z -> 12:00 (winter) or 13:00 (summer) in Jerusalem.
      const now = new Date();
      const day = jerusalemDate(now);
      const instant = new Date(`${day}T10:00:00Z`);
      const hourJerusalem = Number(
        new Intl.DateTimeFormat("en-GB", {
          timeZone: "Asia/Jerusalem",
          hour: "2-digit",
          hour12: false,
        }).format(instant),
      );
      const title = `Tz ${uniqueSuffix()}`;
      await createEventViaApi(page, user.token, {
        title,
        starts_at: instant.toISOString(),
        ends_at: new Date(instant.getTime() + 3_600_000).toISOString(),
      });

      await openCalendar(page, user.token);
      const block = page.getByTestId("calendar-block").filter({ hasText: title });
      await expect(block).toHaveCount(1);

      const expected = `${hourJerusalem % 12 === 0 ? 12 : hourJerusalem % 12}:00 ${hourJerusalem >= 12 ? "PM" : "AM"}`;
      await expect(block).toContainText(expected);
      // And it sits in today's column regardless of the browser zone.
      await expect(
        page.locator(`[data-testid="calendar-day-header"][data-date="${day}"]`),
      ).toHaveAttribute("aria-current", "date");
      await context.close();
    });
  }
});
