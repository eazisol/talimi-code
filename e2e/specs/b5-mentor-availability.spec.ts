import { API_URL } from "../support/env";
import { authHeaders, expect, gotoApp, shot, test } from "../support/fixtures";
import { createMentor, createStudent } from "../support/roles";
import { mentorB5Sections } from "../../frontend/src/lib/i18n/mentor-b5";
import { PHONE, openAs, slotDays, closeOpenedContexts } from "../support/b5-mentor-helpers";

/**
 * Batch 5 / Agent B: the mentor availability editor (/mentor/settings), driven through the
 * UI; every claim is checked against what students really see in the public slots API.
 */

const ta = mentorB5Sections.en.mentorB5.availability;

/** First date at least `minAhead` days from today (UTC) that falls on `weekday` (0=Sunday). */
function nextDateOn(weekday: number, minAhead = 2) {
  const d = new Date();
  d.setUTCDate(d.getUTCDate() + minAhead);
  while (d.getUTCDay() !== weekday) d.setUTCDate(d.getUTCDate() + 1);
  return d.toISOString().slice(0, 10);
}

async function save(page: import("@playwright/test").Page) {
  const done = page.waitForResponse(
    (r) => r.url().endsWith("/mentor/availability") && r.request().method() === "PUT",
  );
  await page.getByTestId("avail-save").click();
  expect((await done).status()).toBe(200);
}

async function savedRules(request: import("@playwright/test").APIRequestContext, token: string) {
  const res = await request.get(`${API_URL}/mentor/availability`, { headers: authHeaders(token) });
  expect(res.status()).toBe(200);
  return (await res.json()) as {
    data: Array<{ weekday: number; start_time: string; end_time: string; slot_minutes: number }>;
    exceptions: Array<{ id: number; date: string; note: string | null }>;
  };
}

test.afterEach(async () => {
  await closeOpenedContexts();
});

test.describe("mentor availability editor", () => {
  test("add, edit and remove weekly windows; students see exactly the saved schedule", async ({
    browser,
    request,
  }) => {
    const mentor = await createMentor(request, { label: "AvailMentor", availability: false });
    const page = await openAs(browser, mentor);
    await gotoApp(page, "/mentor/settings");

    // no rules saved: the editor shows an honest empty state (no phantom sample windows)
    await expect(page.getByText(ta.emptyWindows)).toBeVisible();
    await expect(page.getByTestId("avail-rule")).toHaveCount(0);

    // add a Tuesday 10:00-12:00 window with 60 minute slots
    await page.getByTestId("avail-add").click();
    const rule = page.getByTestId("avail-rule").first();
    await rule.locator("select").selectOption("2");
    await rule.locator('input[type="time"]').nth(0).fill("10:00");
    await rule.locator('input[type="time"]').nth(1).fill("12:00");
    await rule.locator('input[type="number"]').fill("60");
    await save(page);
    await expect(page.getByText(ta.saved)).toBeVisible();

    let saved = await savedRules(request, mentor.token);
    expect(saved.data).toHaveLength(1);
    expect(saved.data[0]).toMatchObject({ weekday: 2, slot_minutes: 60 });
    const tuesday = nextDateOn(2);
    let days = await slotDays(request, mentor.slug, 21);
    expect(days.find((d) => d.date === tuesday)?.slots).toEqual(["10:00", "11:00"]);
    expect(days.filter((d) => d.weekday !== 2 && d.slots.length)).toHaveLength(0);

    // edit: shorten to 10:00-11:00, move to Wednesday
    await page.reload();
    await page.waitForLoadState("networkidle");
    const edit = page.getByTestId("avail-rule").first();
    await expect(edit.locator('input[type="time"]').nth(0)).toHaveValue("10:00");
    await edit.locator("select").selectOption("3");
    await edit.locator('input[type="time"]').nth(1).fill("11:00");
    await save(page);
    const wednesday = nextDateOn(3);
    days = await slotDays(request, mentor.slug, 21);
    expect(days.find((d) => d.date === wednesday)?.slots).toEqual(["10:00"]);
    expect(days.find((d) => d.date === tuesday)?.slots ?? []).toEqual([]);

    // second window then remove the first
    await page.getByTestId("avail-add").click();
    await expect(page.getByTestId("avail-rule")).toHaveCount(2);
    await page
      .getByTestId("avail-rule")
      .first()
      .getByRole("button", { name: ta.removeWindow })
      .click();
    await expect(page.getByTestId("avail-rule")).toHaveCount(1);
    await save(page);
    saved = await savedRules(request, mentor.token);
    expect(saved.data).toHaveLength(1);
    expect(saved.data[0].weekday).toBe(2); // the added default window (Tuesday 10:00-13:00)

    // remove everything: persists as EMPTY after a reload (regression: used to show sample rows)
    await page
      .getByTestId("avail-rule")
      .first()
      .getByRole("button", { name: ta.removeWindow })
      .click();
    await save(page);
    await page.reload();
    await page.waitForLoadState("networkidle");
    await expect(page.getByText(ta.emptyWindows)).toBeVisible();
    await expect(page.getByTestId("avail-rule")).toHaveCount(0);
    expect((await savedRules(request, mentor.token)).data).toHaveLength(0);
    days = await slotDays(request, mentor.slug, 21);
    expect(days.flatMap((d) => d.slots)).toHaveLength(0);
    await shot(page, "b5-avail-desktop");
  });

  test("invalid window (end before start) is rejected and nothing changes", async ({
    browser,
    request,
  }) => {
    const mentor = await createMentor(request, { label: "AvailBad", availability: false });
    const page = await openAs(browser, mentor);
    await gotoApp(page, "/mentor/settings");
    await page.getByTestId("avail-add").click();
    const rule = page.getByTestId("avail-rule").first();
    await rule.locator('input[type="time"]').nth(0).fill("15:00");
    await rule.locator('input[type="time"]').nth(1).fill("09:00");
    await page.getByTestId("avail-save").click();
    await expect(page.getByText(ta.saved)).toHaveCount(0);
    await expect(page.locator("[data-sonner-toast]").first()).toBeVisible();
    expect((await savedRules(request, mentor.token)).data).toHaveLength(0);
  });

  test("days off: block a date, students lose its slots; remove it and they return", async ({
    browser,
    request,
  }) => {
    const mentor = await createMentor(request, { label: "AvailOff" });
    const page = await openAs(browser, mentor);
    await gotoApp(page, "/mentor/settings");
    const target = nextDateOn(4, 3);
    let days = await slotDays(request, mentor.slug, 21);
    expect(days.find((d) => d.date === target)?.slots.length).toBeGreaterThan(0);

    await expect(page.getByText(ta.noBlocked)).toBeVisible();
    await page.getByTestId("avail-ex-date").fill(target);
    await page.getByTestId("avail-ex-note").fill("Exam week");
    await page.getByTestId("avail-ex-block").click();
    await expect(page.getByTestId("avail-ex-row")).toHaveCount(1);
    await expect(page.getByTestId("avail-ex-row")).toContainText(target);
    await expect(page.getByTestId("avail-ex-row")).toContainText("Exam week");
    days = await slotDays(request, mentor.slug, 21);
    expect(days.find((d) => d.date === target)?.slots ?? []).toEqual([]);

    // persists after reload
    await page.reload();
    await page.waitForLoadState("networkidle");
    await expect(page.getByTestId("avail-ex-row")).toHaveCount(1);

    const removed = page.waitForResponse(
      (r) => r.url().includes("/availability/exceptions/") && r.request().method() === "DELETE",
    );
    await page.getByTestId("avail-ex-row").getByRole("button", { name: ta.removeBlocked }).click();
    await removed;
    await expect(page.getByTestId("avail-ex-row")).toHaveCount(0);
    days = await slotDays(request, mentor.slug, 21);
    expect(days.find((d) => d.date === target)?.slots.length).toBeGreaterThan(0);
    expect((await savedRules(request, mentor.token)).exceptions).toHaveLength(0);
  });

  test("timezone: choose a zone in the UI (persisted); junk zone is a 422; a student cannot reach it", async ({
    browser,
    request,
  }) => {
    const mentor = await createMentor(request, { label: "AvailTz" });
    const page = await openAs(browser, mentor);
    await gotoApp(page, "/mentor/settings");
    await page.getByTestId("avail-tz").selectOption("Europe/London");
    await expect(page.getByText(ta.timezoneUpdated)).toBeVisible();
    const profile = await request.get(`${API_URL}/mentor/profile`, {
      headers: authHeaders(mentor.token),
    });
    expect((await profile.json()).data.timezone).toBe("Europe/London");
    // slots are now generated in London time
    const days = await slotDays(request, mentor.slug, 3);
    expect(days.length).toBeGreaterThan(0);

    const junk = await request.put(`${API_URL}/mentor/profile`, {
      headers: authHeaders(mentor.token),
      data: { timezone: "Mars/Olympus" },
    });
    expect(junk.status()).toBe(422);
    const still = await request.get(`${API_URL}/mentor/profile`, {
      headers: authHeaders(mentor.token),
    });
    expect((await still.json()).data.timezone).toBe("Europe/London");

    // a student: the API refuses and the page does not show the editor
    const student = await createStudent(request, "AvailStudent");
    const denied = await request.put(`${API_URL}/mentor/availability`, {
      headers: authHeaders(student.token),
      data: { rules: [] },
    });
    expect(denied.status()).toBe(403);
    const sp = await openAs(browser, student);
    await gotoApp(sp, "/mentor/settings");
    await expect(sp.getByTestId("avail-save")).toHaveCount(0);
  });

  for (const lang of ["ar", "he"] as const) {
    test(`${lang} phone: editor is translated, RTL and has no horizontal overflow`, async ({
      browser,
      request,
    }) => {
      const dict = mentorB5Sections[lang].mentorB5.availability;
      const mentor = await createMentor(request, { label: `AvailRtl${lang}` });
      const page = await openAs(browser, mentor, { lang, viewport: PHONE, request });
      await gotoApp(page, "/mentor/settings");
      await expect(page.getByRole("heading", { name: dict.title })).toBeVisible();
      await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
      await expect(page.getByRole("button", { name: dict.addWindow })).toBeVisible();
      await expect(page.getByRole("heading", { name: dict.daysOffTitle })).toBeVisible();
      await expect(page.getByRole("button", { name: ta.addWindow })).toHaveCount(0);
      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      );
      expect(overflow).toBeLessThanOrEqual(1);
      // weekday options use the localized labels (index 0 = Sunday)
      await expect(
        page.getByTestId("avail-rule").first().locator("select option").nth(0),
      ).toHaveText(dict.weekdays[0]);
      await shot(page, `b5-avail-${lang}-phone`);
    });
  }
});
