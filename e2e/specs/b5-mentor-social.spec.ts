import type { APIRequestContext, Page } from "@playwright/test";
import { API_URL } from "../support/env";
import { authHeaders, expect, gotoApp, shot, test, waitForHydration } from "../support/fixtures";
import { createMentor, createStudent, type MentorUser } from "../support/roles";
import { socialSections } from "../../frontend/src/lib/i18n/social";
import { accountSections } from "../../frontend/src/lib/i18n/account";
import { mentorPagesSections } from "../../frontend/src/lib/i18n/mentor-pages";
import type { LangCode } from "../support/lang";
import {
  PHONE,
  bookViaApi,
  openAs,
  sessionAction,
  slotDays,
  closeOpenedContexts,
} from "../support/b5-mentor-helpers";

/**
 * Batch 5 / Agent B: review submission + moderation visibility, messaging between two users
 * (unread badge, ordering, live delivery) and the earnings screen. Two independent users per
 * test, plus cross-user negatives.
 */

const so = socialSections.en;
const mp = mentorPagesSections.en;
const ms = accountSections.en.messages;

async function completedSession(
  request: APIRequestContext,
  mentor: MentorUser,
  studentToken: string,
  topic: string,
  dayIndex = 1,
) {
  const day = (await slotDays(request, mentor.slug)).filter((d) => d.slots.length)[dayIndex];
  const res = await bookViaApi(request, studentToken, mentor.slug, day.date, day.slots[0], {
    topic,
  });
  expect(res.status(), await res.text()).toBe(201);
  const id = (await res.json()).data.id as number;
  expect((await sessionAction(request, mentor.token, id, "accept")).status()).toBe(200);
  expect((await sessionAction(request, mentor.token, id, "complete")).status()).toBe(200);
  return id;
}

/** Message pages long-poll, so "network idle" never comes: wait for hydration only. */
async function visit(page: Page, route: string) {
  await page.goto(route);
  await waitForHydration(page);
  await page.waitForTimeout(1500);
}

const lastName = (full: string) => full.split(/\s+/).slice(-1)[0];

/** Conversation list entries (left column) as visible text. */
function convList(page: Page) {
  return page.locator('div[class*="max-h-[60vh]"]').first().locator("button");
}

/** A message bubble inside the open thread (the list preview uses a different element). */
const bubble = (page: Page, text: string) =>
  page.locator("p.whitespace-pre-wrap", { hasText: text });

const unreadBadge = (loc: ReturnType<Page["locator"]>) =>
  loc.locator('div[class*="inline-flex"][class*="bg-primary"]');

test.afterEach(async () => {
  await closeOpenedContexts();
});

test.describe("review submission and moderation", () => {
  test("student reviews a completed session in the UI; mentor archives it; public page follows", async ({
    browser,
    request,
  }) => {
    const mentor = await createMentor(request, { label: "RevMentor" });
    const student = await createStudent(request, "RevStudent");
    const outsider = await createStudent(request, "RevOutsider");
    const id = await completedSession(request, mentor, student.token, "B5 review topic");
    const comment = "B5 great explanations";

    const sp = await openAs(browser, student);
    await gotoApp(sp, "/sessions");
    const row = sp.locator('div[class*="shadow-soft"]').filter({ hasText: "B5 review topic" });
    await row.getByRole("link", { name: so.sessions.leaveReview }).click();
    await expect(sp).toHaveURL(new RegExp(`/review/${id}$`));
    await sp
      .getByRole("button", { name: so.sessionReview.starsAria.replace("{count}", "4") })
      .click();
    await sp.getByRole("button", { name: so.sessionReview.tags[0] }).click();
    await sp.getByPlaceholder(so.sessionReview.textPlaceholder).fill(comment);
    await shot(sp, "b5-review-form");
    await sp.getByRole("button", { name: so.sessionReview.submit }).click();
    await expect(sp.getByText(so.sessionReview.submittedTitle)).toBeVisible();

    const mine = await request.get(`${API_URL}/reviews?mentor=${mentor.slug}`, {
      headers: authHeaders(student.token),
    });
    const pub = (await mine.json()).data as Array<{ rating: number; comment: string }>;
    expect(pub).toHaveLength(1);
    expect(pub[0]).toMatchObject({ rating: 4, comment });
    await gotoApp(sp, "/sessions");
    await expect(
      sp.locator('div[class*="shadow-soft"]').filter({ hasText: "B5 review topic" }),
    ).toContainText(so.sessions.reviewed);

    // public mentor page shows it
    await gotoApp(sp, `/mentors/${mentor.slug}`);
    await expect(sp.getByText(comment)).toBeVisible();

    // mentor sees it in the inbox and archives it
    const mpg = await openAs(browser, mentor);
    await gotoApp(mpg, "/mentor/reviews");
    await expect(mpg.getByText(comment)).toBeVisible();
    await mpg.getByRole("button", { name: mp.mentorReviews.archive }).click();
    await expect(mpg.getByText(mp.mentorReviews.archived)).toBeVisible();
    const after = await request.get(`${API_URL}/reviews?mentor=${mentor.slug}`, {
      headers: authHeaders(student.token),
    });
    expect((await after.json()).data).toHaveLength(0);
    await gotoApp(sp, `/mentors/${mentor.slug}`);
    await expect(sp.getByText(comment)).toHaveCount(0);

    // restoring republishes
    await gotoApp(mpg, "/mentor/reviews");
    await mpg.getByRole("button", { name: mp.mentorReviews.restore }).click();
    await expect(mpg.getByText(mp.mentorReviews.published).first()).toBeVisible();
    expect(
      (
        (
          await (
            await request.get(`${API_URL}/reviews?mentor=${mentor.slug}`, {
              headers: authHeaders(student.token),
            })
          ).json()
        ).data as unknown[]
      ).length,
    ).toBe(1);

    // an outsider cannot see the review page's session nor post a review (404 like a missing id)
    const op = await openAs(browser, outsider);
    await gotoApp(op, `/review/${id}`);
    await expect(op.getByText(so.sessionReview.sessionNotFound)).toBeVisible();
    const post = await request.post(`${API_URL}/sessions/${id}/review`, {
      headers: authHeaders(outsider.token),
      data: { rating: 1 },
    });
    expect(post.status()).toBe(404);
    const missing = await request.post(`${API_URL}/sessions/99999999/review`, {
      headers: authHeaders(outsider.token),
      data: { rating: 1 },
    });
    expect(missing.status()).toBe(404);
  });
});

test.describe("messaging between student and mentor", () => {
  test("start from the profile, unread badge, live delivery, list ordering", async ({
    browser,
    request,
  }) => {
    const mentorA = await createMentor(request, { label: "MsgA" });
    const mentorB = await createMentor(request, { label: "MsgB" });
    const student = await createStudent(request, "MsgStudent");

    const sp = await openAs(browser, student);
    await gotoApp(sp, `/mentors/${mentorA.slug}`);
    await sp
      .getByRole("button", {
        name: so.providerProfile.askFirst.replace("{name}", lastName(mentorA.name)),
      })
      .click();
    await expect(sp).toHaveURL(/\/messages\?c=\d+/);
    await expect(sp.getByText(ms.sayHello)).toBeVisible(); // thread finished loading
    await sp.getByPlaceholder(ms.writePlaceholder).fill("Hello A from B5");
    await sp.getByRole("button", { name: ms.send }).click();
    await expect(bubble(sp, "Hello A from B5")).toBeVisible();

    // second thread (with mentor B) created later => on top of the student's list
    const startB = await request.post(`${API_URL}/conversations`, {
      headers: authHeaders(student.token),
      data: { mentor: mentorB.slug, body: "Hello B from B5" },
    });
    expect(startB.status()).toBe(201);

    // park the student tab (its poll loop would queue behind the mentor's on the single-threaded dev API)
    await sp.goto("about:blank");

    // mentor A: unread badge "1", opening it clears it
    const ma = await openAs(browser, mentorA);
    await visit(ma, "/mentor/messages");
    const entry = convList(ma).filter({ hasText: student.name });
    await expect(entry).toHaveCount(1, { timeout: 45_000 });
    await expect(unreadBadge(entry)).toHaveText("1");
    await entry.click();
    await expect(bubble(ma, "Hello A from B5")).toBeVisible();
    await expect(unreadBadge(convList(ma).filter({ hasText: student.name }))).toHaveCount(0);

    // mentor replies
    await ma.getByPlaceholder(ms.writePlaceholder).fill("Reply from A");
    await ma.keyboard.press("Enter");
    await expect(bubble(ma, "Reply from A")).toBeVisible();

    await ma.context().close();

    // the student opens the thread and sees the reply; a second message arrives live (poll) without reload
    await visit(sp, "/messages");
    await expect(bubble(sp, "Reply from A")).toBeVisible({ timeout: 40_000 });
    const sent = await request.post(`${API_URL}/conversations`, {
      headers: authHeaders(mentorA.token),
      data: { user_id: student.id, body: "Live from A" },
    });
    expect(sent.status()).toBe(201);
    await expect(bubble(sp, "Live from A")).toBeVisible({ timeout: 40_000 });
    // ordering: A answered last, so A is first again after a reload
    await visit(sp, "/messages");
    await expect(convList(sp)).toHaveCount(2, { timeout: 40_000 });
    await expect(convList(sp).first()).toContainText(mentorA.name);
    await expect(convList(sp).nth(1)).toContainText(mentorB.name);
    await shot(sp, "b5-messages-student");

    // mentor B only ever sees the student's thread with B
    const mb = await openAs(browser, mentorB);
    await visit(mb, "/mentor/messages");
    await expect(convList(mb)).toHaveCount(1);
    await expect(mb.getByText("Hello A from B5")).toHaveCount(0);
  });

  test("cross-user: an outsider cannot read, poll or write into a thread", async ({ request }) => {
    const mentor = await createMentor(request, { label: "MsgX" });
    const student = await createStudent(request, "MsgXS");
    const outsider = await createStudent(request, "MsgXO");
    const started = await request.post(`${API_URL}/conversations`, {
      headers: authHeaders(student.token),
      data: { mentor: mentor.slug, body: "private B5 text" },
    });
    const cid = (await started.json()).data.id as number;
    for (const [method, path, data] of [
      ["get", `/conversations/${cid}`, undefined],
      ["get", `/conversations/${cid}/poll?timeout=0`, undefined],
      ["post", `/conversations/${cid}/messages`, { body: "intruder" }],
    ] as const) {
      const res = await request[method](`${API_URL}${path}`, {
        headers: authHeaders(outsider.token),
        data,
      });
      expect([403, 404], `${method} ${path}`).toContain(res.status());
      expect(await res.text()).not.toContain("private B5 text");
    }
  });
});

test.describe("earnings screen", () => {
  test("a completed session shows gross, fee and net; other mentors and students see none", async ({
    browser,
    request,
  }) => {
    const mentor = await createMentor(request, { label: "EarnMentor", zoomPriceCents: 3000 });
    const other = await createMentor(request, { label: "EarnOther" });
    const student = await createStudent(request, "EarnStudent");
    await completedSession(request, mentor, student.token, "B5 earn topic");

    const mpg = await openAs(browser, mentor);
    // Mentor pages poll for messages, so the network is never idle: wait for hydration instead.
    await visit(mpg, "/mentor/earnings");
    const row = mpg.getByRole("row").filter({ hasText: student.name });
    await expect(row).toHaveCount(1);
    await expect(row).toContainText("$30.00");
    await expect(row).toContainText("-$4.50");
    await expect(row).toContainText("$25.50");
    await expect(row).toContainText(mp.mentorEarnings.statusPending);
    await expect(mpg.getByText("$25.50").first()).toBeVisible();
    await shot(mpg, "b5-earnings-desktop");

    const op = await openAs(browser, other);
    await visit(op, "/mentor/earnings");
    await expect(op.getByText(mp.mentorEarnings.empty)).toBeVisible();
    await expect(op.getByText(student.name)).toHaveCount(0);

    for (const path of ["/mentor/earnings", "/mentor/earnings/summary"]) {
      const res = await request.get(`${API_URL}${path}`, { headers: authHeaders(student.token) });
      expect(res.status()).toBe(403);
    }
  });

  for (const lang of ["ar", "he"] as const) {
    test(`${lang} phone: earnings, messages and reviews render RTL without overflow`, async ({
      browser,
      request,
    }) => {
      const L: LangCode = lang;
      const mentor = await createMentor(request, { label: `SocRtl${lang}` });
      const student = await createStudent(request, `SocRtlS${lang}`);
      await completedSession(request, mentor, student.token, "B5 rtl earn");
      await request.post(`${API_URL}/conversations`, {
        headers: authHeaders(student.token),
        data: { mentor: mentor.slug, body: "rtl hello" },
      });
      const mpg = await openAs(browser, mentor, { lang, viewport: PHONE, request });
      const dict = mentorPagesSections[L];
      await gotoApp(mpg, "/mentor/earnings");
      await expect(mpg.locator("html")).toHaveAttribute("dir", "rtl");
      await expect(mpg.getByText(dict.mentorEarnings.transactions)).toBeVisible();
      for (const route of [
        "/mentor/earnings",
        "/mentor/messages",
        "/mentor/reviews",
        "/mentor/sessions",
      ]) {
        await visit(mpg, route);
        const overflow = await mpg.evaluate(
          () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
        );
        expect(overflow, `${route} overflow`).toBeLessThanOrEqual(1);
      }
      await shot(mpg, `b5-mentor-${lang}-phone`);
      const sp = await openAs(browser, student, { lang, viewport: PHONE, request });
      for (const route of ["/messages", "/sessions", "/review/0"]) {
        await visit(sp, route);
        const overflow = await sp.evaluate(
          () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
        );
        expect(overflow, `${route} overflow`).toBeLessThanOrEqual(1);
      }
    });
  }
});
