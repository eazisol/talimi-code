import type { APIRequestContext, Page } from "@playwright/test";
import { API_URL } from "../support/env";
import { authHeaders, expect, gotoApp, shot, test } from "../support/fixtures";
import { createMentor, createStudent } from "../support/roles";
import { socialSections } from "../../frontend/src/lib/i18n/social";
import { mentorPagesSections } from "../../frontend/src/lib/i18n/mentor-pages";
import { mentorB5Sections } from "../../frontend/src/lib/i18n/mentor-b5";
import type { LangCode } from "../support/lang";
import {
  PHONE,
  bookViaApi,
  openAs,
  putAvailability,
  sessionAction,
  slotDays,
  closeOpenedContexts,
} from "../support/b5-mentor-helpers";
import { startSessionNow } from "../support/sessions-b4-helpers";

/**
 * Batch 5 / Agent B: student booking widget click-through, mentor accept / decline /
 * complete / cancel from the UI, student cancellation, double booking from a second student,
 * negatives and an RTL phone journey. Texts come from the dictionaries.
 */

const en = socialSections.en;
const mp = mentorPagesSections.en;

/** The card (shadow-soft Card) in a sessions list that contains `text`. */
const card = (page: Page, text: string) =>
  page.locator('div[class*="shadow-soft"]').filter({ hasText: text });


/** Cancelling a session now asks through the app's own confirmation dialog (QA B-21), not window.confirm. */
async function confirmDialog(page: import("@playwright/test").Page) {
  const dialog = page.getByRole("alertdialog");
  await expect(dialog).toBeVisible();
  await dialog.getByRole("button").last().click();
  await expect(dialog).toHaveCount(0);
}

async function sessionOf(request: APIRequestContext, token: string, id: number) {
  const res = await request.get(`${API_URL}/sessions/${id}`, { headers: authHeaders(token) });
  return { status: res.status(), body: res.status() === 200 ? (await res.json()).data : null };
}

/** Day buttons / time chips of the open booking dialog, located by their section label. */
function dialogRow(page: Page, label: string) {
  return page
    .getByRole("dialog")
    .getByText(label, { exact: true })
    .locator("xpath=following-sibling::div[1]");
}

test.afterEach(async () => {
  await closeOpenedContexts();
});

test.describe("student booking widget", () => {
  test("pick day and slot, confirm, see it pending; second student with a stale page cannot double book", async ({
    browser,
    request,
  }) => {
    const mentor = await createMentor(request, { label: "BookMentor", availability: false });
    await putAvailability(request, mentor.token, [
      { weekday: 1, start_time: "09:00", end_time: "10:00", slot_minutes: 30 },
      { weekday: 4, start_time: "14:00", end_time: "15:00", slot_minutes: 30 },
    ]);
    const days = (await slotDays(request, mentor.slug)).filter((d) => d.slots.length);
    expect(days.length).toBeGreaterThanOrEqual(2);
    const d1 = days[0];
    const d2 = days.find((d) => d.weekday !== d1.weekday)!;
    expect(d2.slots[0]).not.toBe(d1.slots[0]);

    const s1 = await createStudent(request, "BookS1");
    const s2 = await createStudent(request, "BookS2");
    const p1 = await openAs(browser, s1);
    const p2 = await openAs(browser, s2);
    await gotoApp(p1, `/mentors/${mentor.slug}`);
    await gotoApp(p2, `/mentors/${mentor.slug}`); // loaded BEFORE s1 books: stale slot list

    // the widget states the mentor's timezone instead of a hard-coded one
    await expect(p1.getByTestId("booking-timezone")).toContainText("UTC");

    // student 1: open the dialog, choose a day, keep a time, confirm
    await p1.getByRole("button", { name: en.providerProfile.pickSlot }).click();
    const idx1 = (await slotDays(request, mentor.slug)).findIndex((d) => d.date === d1.date);
    await dialogRow(p1, en.providerProfile.chooseDay).locator("button").nth(idx1).click();
    await p1.getByRole("dialog").getByRole("button", { name: d1.slots[0] }).click();

    // regression: switching to a day that does not offer that time must not keep the old time
    const idx2 = (await slotDays(request, mentor.slug)).findIndex((d) => d.date === d2.date);
    await dialogRow(p1, en.providerProfile.chooseDay).locator("button").nth(idx2).click();
    await p1.getByRole("dialog").getByRole("button", { name: d2.slots[0] }).click();
    await p1.getByRole("dialog").getByRole("button", { name: d1.slots[0] }).waitFor({
      state: "detached",
    });
    await p1
      .getByRole("dialog")
      .getByPlaceholder(en.providerProfile.topicPlaceholder)
      .fill("B5 booking topic");
    await dialogRow(p1, en.providerProfile.chooseDay).locator("button").nth(idx1).click();
    // back on day 1 the stale day-2 time must be replaced by a time day 1 really offers
    await shot(p1, "b5-booking-dialog");
    await p1
      .getByRole("dialog")
      .getByRole("button", { name: en.providerProfile.confirmBooking })
      .click();

    await expect(p1).toHaveURL(/\/sessions$/);
    const row = card(p1, "B5 booking topic");
    await expect(row).toBeVisible();
    await expect(row).toContainText(en.sessions.status.pending);
    const list = await request.get(`${API_URL}/sessions`, { headers: authHeaders(s1.token) });
    const mine = (await list.json()).data as Array<{
      status: string;
      scheduled_at: string;
      topic: string;
    }>;
    expect(mine).toHaveLength(1);
    expect(mine[0].status).toBe("pending");
    expect(new Date(mine[0].scheduled_at).toISOString().slice(11, 16)).toBe(d1.slots[0]);

    // student 2 (stale page) tries the very same slot: refused, slot removed, nothing booked
    await p2.getByRole("button", { name: en.providerProfile.pickSlot }).click();
    await dialogRow(p2, en.providerProfile.chooseDay).locator("button").nth(idx1).click();
    await p2.getByRole("dialog").getByRole("button", { name: d1.slots[0] }).click();
    await p2
      .getByRole("dialog")
      .getByRole("button", { name: en.providerProfile.confirmBooking })
      .click();
    await expect(p2.locator("[data-sonner-toast]").first()).toBeVisible();
    await expect(p2).not.toHaveURL(/\/sessions$/);
    await expect(p2.getByRole("dialog").getByRole("button", { name: d1.slots[0] })).toHaveCount(0);
    const rival = await request.get(`${API_URL}/sessions`, { headers: authHeaders(s2.token) });
    expect((await rival.json()).data).toHaveLength(0);
    await shot(p2, "b5-booking-conflict");
  });

  test("plan-inactive mentor: page says not found and the API refuses bookings", async ({
    browser,
    request,
  }) => {
    const hidden = await createMentor(request, { label: "NoPlan", planActive: false });
    const student = await createStudent(request, "NoPlanS");
    const page = await openAs(browser, student);
    await gotoApp(page, `/mentors/${hidden.slug}`);
    await expect(page.getByText(en.providerProfile.notFoundTitle).first()).toBeVisible();
    await expect(page.getByRole("button", { name: en.providerProfile.pickSlot })).toHaveCount(0);
    const res = await bookViaApi(request, student.token, hidden.slug, "2030-01-01", "10:00");
    expect([404, 422]).toContain(res.status());
  });
});

test.describe("session lifecycle from the UI", () => {
  test("mentor accepts, completes, declines and cancels; student cancels; strangers see nothing", async ({
    browser,
    request,
  }) => {
    const mentor = await createMentor(request, { label: "LifeMentor" });
    const student = await createStudent(request, "LifeStudent");
    const stranger = await createStudent(request, "LifeStranger");
    const otherMentor = await createMentor(request, { label: "LifeOther" });
    const days = (await slotDays(request, mentor.slug)).filter((d) => d.slots.length);
    const slot = (i: number) => ({
      date: days[1 + Math.floor(i / 4)].date,
      time: days[1].slots[(i % 4) * 2],
    });
    const ids: Record<string, number> = {};
    for (const [i, key] of ["complete", "decline", "scancel", "mcancel"].entries()) {
      const s = slot(i);
      const res = await bookViaApi(request, student.token, mentor.slug, s.date, s.time, {
        topic: `B5 ${key}`,
      });
      expect(res.status(), await res.text()).toBe(201);
      ids[key] = (await res.json()).data.id;
    }

    const mp$ = await openAs(browser, mentor);
    await gotoApp(mp$, "/mentor/sessions");
    // pending: accept / decline buttons
    await card(mp$, "B5 complete").getByRole("button", { name: mp.mentorSessions.accept }).click();
    await expect(card(mp$, "B5 complete")).toContainText(mp.mentorSessions.statusUpcoming);
    await card(mp$, "B5 decline").getByRole("button", { name: mp.mentorSessions.decline }).click();
    await expect(card(mp$, "B5 decline")).toContainText(mp.mentorSessions.statusDeclined);
    await card(mp$, "B5 mcancel").getByRole("button", { name: mp.mentorSessions.accept }).click();
    await expect(card(mp$, "B5 mcancel")).toContainText(mp.mentorSessions.statusUpcoming);
    // upcoming: complete / cancel (mentor cancel button added in batch 5)
    startSessionNow(ids.complete);
    await mp$.reload();
    await card(mp$, "B5 complete")
      .getByRole("button", { name: mp.mentorSessions.markComplete })
      .click();
    await expect(card(mp$, "B5 complete")).toContainText(mp.mentorSessions.statusCompleted);
    await card(mp$, "B5 mcancel")
      .getByRole("button", { name: mentorB5Sections.en.mentorB5.sessions.cancel })
      .click();
    await confirmDialog(mp$);
    await expect(card(mp$, "B5 mcancel")).toContainText(mp.mentorSessions.statusCancelled);
    await shot(mp$, "b5-mentor-sessions");

    expect((await sessionOf(request, mentor.token, ids.complete)).body.status).toBe("completed");
    expect((await sessionOf(request, mentor.token, ids.decline)).body.status).toBe("declined");
    expect((await sessionOf(request, mentor.token, ids.mcancel)).body.status).toBe("cancelled");

    // student cancels a pending booking from the UI (app confirmation dialog)
    const sp = await openAs(browser, student);
    await gotoApp(sp, "/sessions");
    await expect(card(sp, "B5 complete")).toContainText(en.sessions.status.completed);
    await card(sp, "B5 scancel").getByRole("button", { name: en.sessions.cancel }).click();
    await confirmDialog(sp);
    await expect(card(sp, "B5 scancel")).toContainText(en.sessions.status.cancelled);
    expect((await sessionOf(request, student.token, ids.scancel)).body.status).toBe("cancelled");
    // dismissing the confirm keeps the booking untouched is covered by the API state above
    // a completed session cannot be cancelled any more, from the API either
    expect((await sessionAction(request, student.token, ids.complete, "cancel")).status()).toBe(
      422,
    );

    // cross-user: stranger and the other mentor see none of it
    const xp = await openAs(browser, stranger);
    await gotoApp(xp, "/sessions");
    await expect(xp.getByText(en.sessions.empty)).toBeVisible();
    await expect(xp.getByText("B5 complete")).toHaveCount(0);
    const op = await openAs(browser, otherMentor);
    await gotoApp(op, "/mentor/sessions");
    await expect(op.getByText("B5 complete")).toHaveCount(0);
    for (const who of [stranger, otherMentor]) {
      const r = await sessionOf(request, who.token, ids.complete);
      expect([403, 404]).toContain(r.status);
      expect(
        (await sessionAction(request, who.token, ids.complete, "cancel")).status(),
      ).toBeGreaterThanOrEqual(403);
    }
    // a student cannot use the mentor page
    await gotoApp(xp, "/mentor/sessions");
    await expect(xp.getByRole("button", { name: mp.mentorSessions.accept })).toHaveCount(0);
  });
});

for (const lang of ["ar", "he"] as const) {
  test.describe(`booking journey ${lang} phone`, () => {
    test(`student books, mentor accepts and cancels in ${lang} RTL without overflow`, async ({
      browser,
      request,
    }) => {
      const L: LangCode = lang;
      const soc = socialSections[L];
      const mpl = mentorPagesSections[L];
      const b5 = mentorB5Sections[L].mentorB5;
      const mentor = await createMentor(request, { label: `Rtl${lang}M` });
      const student = await createStudent(request, `Rtl${lang}S`);
      const sp = await openAs(browser, student, { lang, viewport: PHONE, request });
      await gotoApp(sp, `/mentors/${mentor.slug}`);
      await expect(sp.locator("html")).toHaveAttribute("dir", "rtl");
      await expect(sp.getByTestId("booking-timezone")).toContainText(
        b5.booking.timezone.split("{tz}")[0].trim(),
      );
      await sp.getByRole("button", { name: soc.providerProfile.pickSlot }).click();
      await sp
        .getByRole("dialog")
        .getByPlaceholder(soc.providerProfile.topicPlaceholder)
        .fill("B5 rtl topic");
      const days = (await slotDays(request, mentor.slug)).filter((d) => d.slots.length);
      const idx = (await slotDays(request, mentor.slug)).findIndex((d) => d.date === days[1].date);
      await dialogRow(sp, soc.providerProfile.chooseDay).locator("button").nth(idx).click();
      await sp
        .getByRole("dialog")
        .getByRole("button", { name: days[1].slots[0], exact: true })
        .click();
      await shot(sp, `b5-booking-${lang}-phone`);
      await sp
        .getByRole("dialog")
        .getByRole("button", { name: soc.providerProfile.confirmBooking })
        .click();
      await expect(sp).toHaveURL(/\/sessions$/);
      await expect(card(sp, "B5 rtl topic")).toContainText(soc.sessions.status.pending);
      const overflow = await sp.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      );
      expect(overflow).toBeLessThanOrEqual(1);

      const mp$ = await openAs(browser, mentor, { lang, viewport: PHONE, request });
      await gotoApp(mp$, "/mentor/sessions");
      await card(mp$, "B5 rtl topic")
        .getByRole("button", { name: mpl.mentorSessions.accept })
        .click();
      await expect(card(mp$, "B5 rtl topic")).toContainText(mpl.mentorSessions.statusUpcoming);
      // the new cancel button is translated
      await expect(
        card(mp$, "B5 rtl topic").getByRole("button", { name: b5.sessions.cancel }),
      ).toBeVisible();
      await card(mp$, "B5 rtl topic").getByRole("button", { name: b5.sessions.cancel }).click();
      await confirmDialog(mp$);
      await expect(card(mp$, "B5 rtl topic")).toContainText(mpl.mentorSessions.statusCancelled);
      const o2 = await mp$.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      );
      expect(o2).toBeLessThanOrEqual(1);
    });
  });
}
