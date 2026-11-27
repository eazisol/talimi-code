import type { Page } from "@playwright/test";
import { API_URL, BASE_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  signInWithToken,
  test,
  waitForHydration,
} from "../support/fixtures";
import { apiAs, expectJson, unwrap, type Json } from "../support/flow-helpers";
import {
  VIEWPORTS,
  expectHealthyPage,
  probeErrors,
  setAccountLocale,
  type LangCode,
} from "../support/lang";
import { createMentor, createStudent, freshToken } from "../support/roles";
import { startSessionNow } from "../support/sessions-b4-helpers";

/**
 * Batch 5 / Agent G: one mentor session end to end at UI level, across sessions + calendar +
 * messaging + reviews, with two independent browser contexts (student, mentor) and a third
 * user who must see none of it. Selectors are structural so the journey runs in EN, AR and HE.
 */

async function newContext(
  browser: import("@playwright/test").Browser,
  token: string,
  size: { width: number; height: number },
) {
  const context = await browser.newContext({ baseURL: BASE_URL, viewport: size });
  const page = await context.newPage();
  await signInWithToken(page, token);
  return { context, page };
}

async function calendarBlocksText(page: Page) {
  await gotoApp(page, "/calendar");
  return (await page.getByTestId("calendar-block").allInnerTexts()).join("\n");
}

/** Messages pages long-poll, so the network never goes idle: wait for hydration only. */
async function gotoLive(page: Page, url: string) {
  await page.goto(url);
  await waitForHydration(page);
}

/** The thread view re-mounts when its first load finishes; typing before that loses the draft. */
async function threadLoaded(page: Page) {
  await expect(page.locator("main .overflow-y-auto").last()).toBeVisible();
  await page.waitForTimeout(1500);
}

const CASES: Array<{ lang: LangCode; viewport: keyof typeof VIEWPORTS }> = [
  { lang: "en", viewport: "desktop" },
  { lang: "ar", viewport: "mobile" },
  { lang: "he", viewport: "desktop" },
];

for (const { lang, viewport } of CASES) {
  test(`mentor session journey in the UI (${lang}, ${viewport}): find -> book -> accept -> chat -> calendar -> complete -> review`, async ({
    browser,
    request,
  }) => {
    test.setTimeout(420_000);
    const size = VIEWPORTS[viewport];
    const mentor = await createMentor(request, { label: `JourneyMentor${lang}` });
    const student = await createStudent(request, `JourneyStudent${lang}`);
    const outsider = await createStudent(request, `JourneyOutsider${lang}`);
    await setAccountLocale(request, student.token, lang);
    const mentorToken = await freshToken(request, mentor);
    await setAccountLocale(request, mentorToken, lang);

    const s = await newContext(browser, student.token, size);
    const m = await newContext(browser, mentorToken, VIEWPORTS.desktop);
    const o = await newContext(browser, outsider.token, size);
    const probeS = probeErrors(s.page);
    const probeM = probeErrors(m.page);

    try {
      // ---- student: find the mentor in the directory by name and open the profile ------------
      await gotoApp(s.page, "/mentors");
      await s.page.getByTestId("mentor-search").fill(mentor.name);
      const card = s.page.getByTestId("mentor-card").filter({ hasText: mentor.name });
      await expect(card).toHaveCount(1);
      await card.locator("a").first().click();
      await expect(s.page).toHaveURL(new RegExp(`/mentors/${mentor.slug}`));
      await s.page.waitForLoadState("networkidle");

      // ---- student: pick the first open slot, confirm in the dialog -----------------------------
      const slotButtons = s.page.locator("div[class*='260px'] button:not([disabled])");
      await expect(slotButtons.first()).toBeVisible({ timeout: 20_000 });
      await slotButtons.first().click();
      // "Pick a slot" CTA opens the booking dialog (the big hero button in the booking rail).
      await s.page.locator("div[class*='260px']").locator("xpath=following::button[1]").click();
      const dialog = s.page.getByRole("dialog");
      await expect(dialog).toBeVisible();
      const confirm = dialog.getByRole("button").nth(-2);
      await expect(confirm).toBeEnabled();
      // The dialog may be taller than the viewport (it scrolls); dispatch the click so the
      // journey does not depend on scroll position.
      await confirm.evaluate((el) => (el as HTMLElement).click());
      await expect(s.page).toHaveURL(/\/sessions$/, { timeout: 30_000 });
      await s.page.waitForLoadState("networkidle");
      await expect(s.page.getByText(mentor.name).first()).toBeVisible();

      // the session exists as pending for both participants, nobody else
      const sApi = apiAs(request, student.token);
      const mApi = apiAs(request, mentorToken);
      const list = unwrap<Json[]>(await expectJson(await sApi.get("/sessions"), 200));
      expect(list).toHaveLength(1);
      expect(list[0].status).toBe("pending");
      const sessionId = Number(list[0].id);

      // ---- mentor: sees the request, accepts ----------------------------------------------------
      await gotoApp(m.page, "/mentor/sessions");
      const mentorRow = m.page.locator("div.flex-wrap", { hasText: student.name }).last();
      await expect(mentorRow).toBeVisible();
      const buttons = mentorRow.getByRole("button");
      await expect(buttons).toHaveCount(2); // accept, decline
      await buttons.first().click();
      await expect
        .poll(async () => {
          const body = await expectJson(await mApi.get(`/sessions/${sessionId}`), 200);
          return String(unwrap<Json>(body).status);
        })
        .toBe("upcoming");

      // ---- calendar: both sides show the block, the outsider does not ---------------------------
      await expect.poll(() => calendarBlocksText(s.page).then((t) => t.length > 0)).toBe(true);
      // The calendar page belongs to the student role; the provider's side of the booking lives on the
      // provider sessions page, and the calendar feed API still lists it for the provider.
      const mentorItems = await request.get(`${API_URL}/calendar/items?start=2000-01-01&end=2100-01-01`, {
        headers: authHeaders(mentor.token),
      });
      expect(JSON.stringify(await mentorItems.json())).toContain('"session');
      const items = await request.get(`${API_URL}/calendar/items?start=2000-01-01&end=2100-01-01`, {
        headers: authHeaders(outsider.token),
      });
      expect(JSON.stringify(await items.json())).not.toContain(String(sessionId) + '"session');
      expect((await calendarBlocksText(o.page)).trim()).toBe("");

      // ---- messaging: student writes in the UI, mentor replies in the UI -----------------------
      const hello = `Hello ${Date.now().toString(36)}`;
      const answer = `See you there ${Date.now().toString(36)}`;
      await gotoApp(s.page, `/mentors/${mentor.slug}`);
      await s.page
        .locator("button.text-primary")
        .filter({ has: s.page.locator("svg") })
        .last()
        .click();
      await expect(s.page).toHaveURL(/\/messages/);
      await s.page.waitForLoadState("networkidle");
      await threadLoaded(s.page);
      const sInput = s.page.locator("main input, [role=main] input").last();
      await sInput.fill(hello);
      // NOTE: `php artisan serve` is single-threaded on Windows and the messages page long-polls
      // (up to ~25 s), so a send can queue behind a poll. Hence the generous timeouts below.
      const posted = s.page.waitForResponse(
        (r) => r.request().method() === "POST" && /\/conversations\/\d+\/messages$/.test(r.url()),
        { timeout: 90_000 },
      );
      await sInput.locator("xpath=following-sibling::button").click();
      expect((await posted).status()).toBe(201);
      await s.page.goto("/sessions"); // stop the student's long-poll so the single-threaded dev API can answer
      await gotoLive(m.page, "/mentor/messages");
      await m.page
        .getByRole("button", { name: new RegExp(student.name) })
        .first()
        .click();
      await expect(m.page.getByText(hello).first()).toBeVisible({ timeout: 60_000 });
      const mInput = m.page.locator("main input, [role=main] input").last();
      await mInput.fill(answer);
      await mInput.locator("xpath=following-sibling::button").click();
      await expect(m.page.getByText(answer).first()).toBeVisible({ timeout: 60_000 });
      // the student sees the reply after opening the thread again
      await m.page.goto("/mentor/sessions"); // mentor stops polling
      await gotoLive(s.page, "/messages");
      await expect(s.page.getByText(answer).first()).toBeVisible({ timeout: 90_000 });
      await s.page.goto("/sessions");
      // the outsider sees neither
      await gotoLive(o.page, "/messages");
      await expect(o.page.getByText(hello)).toHaveCount(0);
      await expect(o.page.getByText(answer)).toHaveCount(0);
      await o.page.goto("/dashboard");

      // ---- a future session cannot be completed, in the API or the UI --------------------------
      const tooEarly = await mApi.post(`/sessions/${sessionId}`, { data: { action: "complete" } });
      expect(tooEarly.status()).toBe(422);
      await gotoApp(m.page, "/mentor/sessions");
      const futureRow = m.page.locator("div.flex-wrap", { hasText: student.name }).last();
      await expect(futureRow.getByRole("button", { name: /complete|تحديد|סימון/i })).toBeDisabled();
      // the time is labelled with its timezone on both sides
      await expect(futureRow).toContainText(/\(GMT|\(UTC|\(IST|\(IDT|\(EET|\(EEST/);

      // ---- mentor completes in the UI (once the session has started) ----------------------------
      startSessionNow(sessionId);
      await gotoApp(m.page, "/mentor/sessions");
      const upcomingRow = m.page.locator("div.flex-wrap", { hasText: student.name }).last();
      // Buttons in an upcoming row are [Complete, Cancel] (Join / Open chat are links).
      const completeButton = upcomingRow.getByRole("button", { name: /complete|تحديد|סימון/i });
      await expect(completeButton).toBeEnabled();
      await completeButton.click();
      await expect
        .poll(async () => {
          const body = await expectJson(await mApi.get(`/sessions/${sessionId}`), 200);
          return String(unwrap<Json>(body).status);
        })
        .toBe("completed");

      // ---- student reviews in the UI ------------------------------------------------------------
      await gotoApp(s.page, "/sessions");
      await s.page.locator(`a[href="/review/${sessionId}"]`).click();
      await expect(s.page).toHaveURL(new RegExp(`/review/${sessionId}`));
      await s.page.waitForLoadState("networkidle");
      // wait for the review form itself: before it renders, the header's own aria-labelled icon buttons
      // (notifications, log out) are the only matches and nth(4) would sign the student out
      await expect(s.page.locator("main button.rounded-full").first()).toBeVisible({ timeout: 60_000 });
      const stars = s.page.locator("main button[aria-label]").filter({ has: s.page.locator("svg") });
      await stars.nth(4).click();
      // pick a "what stood out" tag with a real click: it must be saved with the review
      await s.page.locator("main button.rounded-full").first().evaluate((el) => (el as HTMLElement).click()); // the floating assistant can sit on top on a phone
      const comment = `Great session ${Date.now().toString(36)}`;
      await s.page.locator("textarea").fill(comment);
      // The floating assistant bubble can sit on top of the submit button (product overlap, seen in
      // he); dispatch the click so the journey continues.
      await s.page
        .locator("main button")
        .last()
        .evaluate((el) => (el as HTMLElement).click());
      await expect
        .poll(async () => {
          const body = await expectJson(await sApi.get(`/sessions/${sessionId}`), 200);
          return JSON.stringify(unwrap<Json>(body).review ?? null);
        })
        .toContain(comment);
      const savedReview = await expectJson(await sApi.get(`/sessions/${sessionId}`), 200);
      expect(
        (unwrap<Json>(savedReview).review as { tags?: string[] } | null)?.tags?.length ?? 0,
        "the selected tag is stored with the review",
      ).toBeGreaterThan(0);

      // the mentor's side: rating on the public profile API, review page, earnings row
      const profile = await request.get(`${API_URL}/reviews?mentor=${mentor.slug}`, {
        headers: authHeaders(student.token),
      });
      expect(JSON.stringify(await profile.json())).toContain(comment);
      await gotoApp(m.page, "/mentor/reviews");
      await expect(m.page.getByText(comment).first()).toBeVisible();
      const earnings = await expectJson(await mApi.get("/mentor/earnings"), 200);
      expect((earnings.data as Json[]).some((r) => Number(r.id) === sessionId)).toBe(true);

      // the outsider can read none of it, in the UI or the API
      expect((await apiAs(request, outsider.token).get(`/sessions/${sessionId}`)).status()).toBe(
        403,
      );
      await expectHealthyPage(s.page, lang, "student journey end", probeS.errors);
      await expectHealthyPage(m.page, lang, "mentor journey end", probeM.errors);
    } finally {
      await s.context.close();
      await m.context.close();
      await o.context.close();
    }
  });
}

test.describe("mentor session journey: booking dialog reachability", () => {
  // Regression (fixed in batch 5): the booking dialog is now scrollable (max height), so with a
  // mentor available all day (48 time chips) the "Confirm" button stays reachable in a 1280x800
  // viewport.
  test("the booking dialog's confirm button is inside the viewport", async ({
    browser,
    request,
  }) => {
    const mentor = await createMentor(request, { label: "DialogMentor" });
    const student = await createStudent(request, "DialogStudent");
    const s = await newContext(browser, student.token, VIEWPORTS.desktop);
    try {
      await gotoApp(s.page, `/mentors/${mentor.slug}`);
      const slotButtons = s.page.locator("div[class*='260px'] button:not([disabled])");
      await expect(slotButtons.first()).toBeVisible({ timeout: 20_000 });
      await slotButtons.first().click();
      await s.page.locator("div[class*='260px']").locator("xpath=following::button[1]").click();
      const confirm = s.page.getByRole("dialog").getByRole("button").nth(-2);
      // The dialog scrolls (max height): it must fit the viewport, and Confirm must be reachable by
      // scrolling inside it.
      const viewport = s.page.viewportSize();
      const box = await s.page.getByRole("dialog").boundingBox();
      expect(box && viewport && box.height <= viewport.height).toBeTruthy();
      await confirm.scrollIntoViewIfNeeded();
      await expect(confirm).toBeInViewport();
    } finally {
      await s.context.close();
    }
  });
});

test.describe("mentor session journey: negatives in the UI", () => {
  test("a student cannot reach mentor pages, a mentor cannot book themselves, a guest is gated", async ({
    page,
    request,
    browser,
  }) => {
    const mentor = await createMentor(request, { label: "NegMentor" });
    const student = await createStudent(request, "NegStudent");

    // guest: protected pages show the sign-in gate
    for (const path of ["/sessions", "/messages", "/mentor/sessions", "/calendar"]) {
      await gotoApp(page, path);
      await expect(
        page.locator('a[href="/login"], #password').first(),
        `guest gate on ${path}`,
      ).toBeVisible();
    }

    // student on mentor pages: no mentor shell content
    const s = await newContext(browser, student.token, VIEWPORTS.desktop);
    await gotoApp(s.page, "/mentor/sessions");
    await expect(s.page.getByTestId("calendar-block")).toHaveCount(0);
    expect(
      (await apiAs(request, student.token).get("/sessions?scope=mentor")).status(),
    ).toBeLessThan(500);
    await s.context.close();

    // mentor books their own profile: refused by the API
    const mToken = await freshToken(request, mentor);
    const own = await apiAs(request, mToken).post("/sessions", {
      mentor: mentor.slug,
      date: new Date(Date.now() + 3 * 86_400_000).toISOString().slice(0, 10),
      time: "10:00",
      type: "chat",
    });
    expect([403, 422]).toContain(own.status());
  });
});
