import type { Page } from "@playwright/test";
import { expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import { apiAs, expectJson } from "../support/flow-helpers";
import { createStudent, phpEval } from "../support/roles";

/**
 * Batch 11 verification of the planner G5 UI: assignment done/reopen, goal +1, reminder snooze (pending only) and dismiss,
 * the reminders opt-out Switch, a 390px phone without horizontal overflow, and AR/HE RTL without English leaking for the
 * planner-g5 keys. Everything goes through the real API on the disposable DB; no provider is called.
 */

async function overflow(page: Page) {
  return page.evaluate(() => {
    const d = document.documentElement;
    return Math.max(d.scrollWidth, document.body.scrollWidth) - window.innerWidth;
  });
}

const iso = (offsetMs: number) => new Date(Date.now() + offsetMs).toISOString();

async function seed(request: Parameters<typeof apiAs>[0], token: string) {
  const api = apiAs(request, token);
  await expectJson(
    await api.post("/assistant/assignments", { title: "Late lab report", due_at: iso(-3 * 3600e3) }),
    201,
  );
  await expectJson(
    await api.post("/assistant/assignments", { title: "Soon essay", due_at: iso(2 * 24 * 3600e3) }),
    201,
  );
  await expectJson(await api.post("/assistant/goals", { title: "Read chapters", target: 2, progress: 0 }), 201);
  const upcoming = await expectJson(
    await api.post("/assistant/reminders", { title: "Upcoming call", remind_at: iso(5 * 3600e3) }),
    201,
  );
  const missed = await expectJson(
    await api.post("/assistant/reminders", { title: "Lapsed item", remind_at: iso(-2 * 3600e3) }),
    201,
  );
  const sent = await expectJson(
    await api.post("/assistant/reminders", { title: "Delivered reminder", remind_at: iso(-5 * 3600e3) }),
    201,
  );
  phpEval(`App\\Models\\StudentReminder::whereKey($args['id'])->update(['sent_at' => now()]); echo json_encode(true);`, {
    id: sent.reminder.id,
  });
  return { upcomingId: upcoming.reminder.id as number, missedId: missed.reminder.id as number };
}

/**
 * GET as the signed-in student, waiting out the API's 60-requests-a-minute per-user limit: this journey
 * (UI polling plus its own checks) legitimately uses a large share of one user's minute.
 */
async function getJson(api: ReturnType<typeof apiAs>, path: string) {
  for (let attempt = 0; attempt < 4; attempt += 1) {
    const response = await api.get(path);
    if (response.status() !== 429) return expectJson(response, 200);
    const wait = Math.min(30, Math.max(1, Number(response.headers()["retry-after"] ?? 5)));
    await new Promise((resolve) => setTimeout(resolve, wait * 1000));
  }
  return expectJson(await api.get(path), 200);
}

test.describe("b11 planner (desktop)", () => {
  test.use({ viewport: { width: 1280, height: 800 } });

  test("assignment done/reopen, goal +1, snooze (pending only), dismiss, opt-out switch", async ({ page, request }) => {
    const student = await createStudent(request, "B11Planner");
    const ids = await seed(request, student.token);
    const api = apiAs(request, student.token);
    await signInWithToken(page, student.token);
    await gotoApp(page, "/planner");

    // overdue / due-soon badges
    await expect(page.getByText("Late lab report")).toBeVisible();
    await expect(page.getByText("Overdue", { exact: true })).toBeVisible();
    await expect(page.getByText("Due soon", { exact: true })).toBeVisible();

    // done -> hidden from the open list -> shown with "Show completed" -> reopen
    await page
      .locator("div.p-4", { hasText: "Late lab report" })
      .getByRole("button", { name: "Mark done" })
      .click();
    await expect(page.getByText("Late lab report")).toHaveCount(0);
    let list = await expectJson(await api.get("/assistant/assignments"), 200);
    expect(list.data.find((a: { title: string }) => a.title === "Late lab report").status).toBe("done");
    await page.getByRole("button", { name: "Show completed" }).click();
    await expect(page.getByText("Late lab report")).toBeVisible();
    await page
      .locator("div.p-4", { hasText: "Late lab report" })
      .getByRole("button", { name: "Reopen" })
      .click();
    await expect
      .poll(async () => {
        list = await expectJson(await api.get("/assistant/assignments"), 200);
        return list.data.find((a: { title: string }) => a.title === "Late lab report").status;
      })
      .toBe("pending");

    // goal +1 twice reaches the target and removes the +1 button
    await page.getByRole("tab", { name: "Goals" }).click();
    const goalCard = page.locator("div.p-4", { hasText: "Read chapters" });
    await goalCard.getByRole("button", { name: "Add 1 progress" }).click();
    await expect(goalCard.getByText(/^1\/2/)).toBeVisible();
    await goalCard.getByRole("button", { name: "Add 1 progress" }).click();
    await expect(goalCard.getByText("Goal reached")).toBeVisible();
    await expect(goalCard.getByRole("button", { name: "Add 1 progress" })).toHaveCount(0);
    const goals = await expectJson(await api.get("/assistant/goals"), 200);
    expect(goals.data[0].progress).toBe(2);

    // reminders: a delivered reminder can be snoozed (re-armed) or deleted, but not dismissed twice
    await page.getByRole("tab", { name: "Reminders" }).click();
    const up = page.locator("div.p-4", { hasText: "Upcoming call" });
    const sentCard = page.locator("div.p-4", { hasText: "Delivered reminder" });
    // opening the planner delivers anything already due (no scheduler needed), so a lapsed reminder
    // shows as Sent instead of Missed
    await expect(page.locator("div.p-4", { hasText: "Lapsed item" }).getByText("Sent", { exact: true })).toBeVisible();
    await expect(sentCard.getByRole("button", { name: "In 1 hour" })).toHaveCount(1);
    await expect(sentCard.getByRole("button", { name: "Dismiss" })).toHaveCount(0);
    await expect(sentCard.getByRole("button", { name: "Delete" })).toBeVisible();
    // snoozing the delivered reminder re-arms it for the new time
    await sentCard.getByRole("button", { name: "In 1 hour" }).click();
    await expect
      .poll(async () => {
        const rows = (await expectJson(await api.get("/assistant/reminders"), 200)).data as Array<{
          title: string;
          sent_at: string | null;
        }>;
        return rows.find((r) => r.title === "Delivered reminder")?.sent_at ?? "rearmed";
      }, { intervals: [1_000] })
      .toBe("rearmed");

    const before = (await expectJson(await api.get(`/assistant/reminders/${ids.upcomingId}`), 200)).reminder.remind_at;
    await up.getByRole("button", { name: "In 1 hour" }).click();
    await expect
      .poll(async () => (await expectJson(await api.get(`/assistant/reminders/${ids.upcomingId}`), 200)).reminder.remind_at)
      .not.toBe(before);
    const after = (await expectJson(await api.get(`/assistant/reminders/${ids.upcomingId}`), 200)).reminder;
    expect(new Date(after.remind_at).getTime() - new Date(before).getTime()).toBe(3600e3);
    expect(after.sent_at).toBeNull();

    // snooze a missed (past) reminder: moves to the future, never into the past
    const missed = page.locator("div.p-4", { hasText: "Lapsed item" });
    await missed.getByRole("button", { name: "Tomorrow, same time" }).click();
    await expect
      .poll(async () => new Date((await expectJson(await api.get(`/assistant/reminders/${ids.missedId}`), 200)).reminder.remind_at).getTime())
      .toBeGreaterThan(Date.now());

    // dismiss = delete
    await up.getByRole("button", { name: "Dismiss" }).click();
    await expect(page.getByText("Upcoming call")).toHaveCount(0);
    const rem = await expectJson(await api.get("/assistant/reminders"), 200);
    expect(JSON.stringify(rem)).not.toContain("Upcoming call");

    // opt-out switch persists
    await page.getByRole("tab", { name: "Preferences" }).click();
    const sw = page.getByRole("switch").nth(1);
    await expect(sw).toBeChecked();
    await sw.click();
    await expect(sw).not.toBeChecked();
    await expect
      // one request a second: this test already makes ~60 calls as one user and the API allows 60/min per user
      .poll(async () => (await getJson(api, "/assistant/preferences")).preferences.reminders_enabled, {
        intervals: [1_000],
      })
      .toBe(false);
    await page.reload();
    // the click can land on server-rendered markup before hydration; retry until the panel is really open
    await expect(async () => {
      await page.getByRole("tab", { name: "Preferences" }).click();
      await expect(page.getByRole("switch").nth(1)).toBeVisible({ timeout: 2_000 });
    }).toPass({ timeout: 20_000 });
    await expect(page.getByRole("switch").nth(1)).not.toBeChecked();
    // wellbeing stays off
    const prefs = await getJson(api, "/assistant/preferences");
    expect(prefs.preferences.wellbeing_suggestions_enabled).toBe(false);
  });
});

test.describe("b11 planner (phone 390px)", () => {
  test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

  test("every tab fits the phone width without horizontal overflow", async ({ page, request }) => {
    const student = await createStudent(request, "B11Phone");
    await seed(request, student.token);
    await signInWithToken(page, student.token);
    await gotoApp(page, "/planner");
    await expect(page.getByText("Late lab report")).toBeVisible();
    for (const tab of ["Assignments", "Goals", "Reminders", "Preferences"]) {
      await page.getByRole("tab", { name: tab }).click();
      expect(await overflow(page), `${tab} overflow`).toBeLessThanOrEqual(0);
    }
  });
});

for (const [lang, snoozeHour, snoozeDay, dismiss, markDone, overdue] of [
  ["ar", "بعد ساعة", "غداً في نفس الوقت", "إخفاء", "تحديد كمكتمل", "متأخر"],
  ["he", "בעוד שעה", "מחר באותה שעה", "סגור", "סמנו כהושלם", "באיחור"],
] as const) {
  test.describe(`b11 planner RTL ${lang} (phone 390px)`, () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test(`planner-g5 strings are ${lang}, page is rtl, no overflow, no English leak`, async ({ page, request }) => {
      const student = await createStudent(request, `B11${lang}`);
      await seed(request, student.token);
      await apiAs(request, student.token).put("/profile", { locale: lang });
      await page.addInitScript((value) => {
        try {
          window.localStorage.setItem("talimi-lang", value);
        } catch {
          /* storage unavailable */
        }
      }, lang);
      await signInWithToken(page, student.token);
      await gotoApp(page, "/planner");
      await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
      await expect(page.getByText("Late lab report")).toBeVisible();
      await expect(page.getByText(overdue, { exact: true })).toBeVisible();
      await expect(page.getByRole("button", { name: markDone }).first()).toBeVisible();
      expect(await overflow(page)).toBeLessThanOrEqual(0);

      const g5English = [
        "Overdue",
        "Due soon",
        "Due today",
        "Mark done",
        "Reopen",
        "Snooze",
        "In 1 hour",
        "Tomorrow, same time",
        "Dismiss",
        "Goal reached",
        "Show completed",
        "Hide completed",
        "Missed",
        "Loading your planner",
      ];
      const bodyAssign = await page.locator("main").innerText();
      for (const s of g5English) expect(bodyAssign, `assignments tab leaks "${s}"`).not.toContain(s);

      await page.getByRole("tab").nth(3).click(); // reminders (tabs: assignments, goals, exams, reminders, progress, preferences)
      await expect(page.getByRole("button", { name: snoozeHour }).first()).toBeVisible();
      await expect(page.getByRole("button", { name: snoozeDay }).first()).toBeVisible();
      await expect(page.getByRole("button", { name: dismiss }).first()).toBeVisible();
      expect(await overflow(page)).toBeLessThanOrEqual(0);
      const bodyRem = await page.locator("main").innerText();
      for (const s of g5English) expect(bodyRem, `reminders tab leaks "${s}"`).not.toContain(s);

      await page.getByRole("tab").nth(1).click(); // goals
      expect(await overflow(page)).toBeLessThanOrEqual(0);
      const bodyGoals = await page.locator("main").innerText();
      for (const s of g5English) expect(bodyGoals, `goals tab leaks "${s}"`).not.toContain(s);
      await page.getByRole("tab").nth(5).click(); // preferences
      expect(await overflow(page)).toBeLessThanOrEqual(0);
    });
  });
}
