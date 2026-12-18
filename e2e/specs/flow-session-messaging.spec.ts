import { BASE_URL } from "../support/env";
import { expect, signInWithToken, test, waitForHydration } from "../support/fixtures";

/** The messages pages long-poll, so the network never goes idle: wait for hydration only. */
async function openMessages(page: import("@playwright/test").Page, url: string) {
  await page.goto(url);
  await waitForHydration(page);
}
import {
  apiAs,
  expectJson,
  futureSlot,
  unwrap,
  waitForSessionStatus,
  type Json,
} from "../support/flow-helpers";
import {
  LANGS,
  VIEWPORTS,
  expectHealthyPage,
  horizontalOverflow,
  probeErrors,
  setAccountLocale,
} from "../support/lang";
import { createMentor, createStudent, freshToken } from "../support/roles";
import { startSessionNow } from "../support/sessions-b4-helpers";

/**
 * Flow e: Session -> messaging between student and mentor -> completion -> review -> earnings
 * visible for the mentor; a third user can never read the conversation.
 */

async function acceptedSession(request: Parameters<typeof createStudent>[0], label: string) {
  const mentor = await createMentor(request, { label: `${label}Mentor` });
  const student = await createStudent(request, `${label}Student`);
  const outsider = await createStudent(request, `${label}Outsider`);
  const s = apiAs(request, student.token);
  const m = apiAs(request, await freshToken(request, mentor));
  const slot = futureSlot(5, "11:00");
  const booked = unwrap<Json>(
    await expectJson(
      await s.post("/sessions", {
        mentor: mentor.slug,
        date: slot.date,
        time: slot.time,
        type: "chat",
        topic: `${label} topic`,
      }),
      201,
    ),
  );
  await expectJson(await m.post(`/sessions/${booked.id}`, { action: "accept" }), 200);
  return {
    mentor,
    student,
    outsider,
    s,
    m,
    o: apiAs(request, outsider.token),
    sessionId: Number(booked.id),
    slot,
  };
}

test.describe("session -> messaging -> completion -> review -> earnings", () => {
  test("full lifecycle with two independent users and an outsider", async ({ request }) => {
    const { mentor, student, s, m, o, sessionId } = await acceptedSession(request, "Life");

    // Messaging: student opens the thread, mentor replies, both see the same history.
    const opened = unwrap<Json>(
      await expectJson(
        await s.post("/conversations", {
          mentor: mentor.slug,
          body: "Hello mentor, ready for tomorrow?",
        }),
        201,
      ),
    );
    const cid = Number(opened.id);
    const reply = await expectJson(
      await m.post(`/conversations/${cid}/messages`, { body: "Yes, see you then." }),
      201,
    );
    expect(JSON.stringify(reply)).toContain("Yes, see you then.");
    const studentView = await expectJson(await s.get(`/conversations/${cid}`), 200);
    const mentorView = await expectJson(await m.get(`/conversations/${cid}`), 200);
    for (const view of [studentView, mentorView]) {
      const text = JSON.stringify(view);
      expect(text).toContain("Hello mentor, ready for tomorrow?");
      expect(text).toContain("Yes, see you then.");
    }
    // Re-opening the same pair reuses the conversation (no duplicate threads).
    const again = unwrap<Json>(
      await expectJson(
        await s.post("/conversations", { mentor: mentor.slug, body: "One more thing" }),
        201,
      ),
    );
    expect(Number(again.id)).toBe(cid);
    // Messages are validated.
    expect((await s.post(`/conversations/${cid}/messages`, { body: "" })).status()).toBe(422);
    expect(
      (await s.post(`/conversations/${cid}/messages`, { body: "x".repeat(5001) })).status(),
    ).toBe(422);

    // Outsider: no access at all.
    expect((await o.get(`/conversations/${cid}`)).status()).toBe(403);
    expect((await o.get(`/conversations/${cid}/poll`)).status()).toBe(403);
    expect((await o.post(`/conversations/${cid}/messages`, { body: "intruder" })).status()).toBe(
      403,
    );
    expect(JSON.stringify(await expectJson(await o.get("/conversations"), 200))).not.toContain(
      "Hello mentor",
    );
    expect((await o.post("/conversations", { mentor: mentor.slug, body: "mine" })).status()).toBe(
      201,
    ); // own separate thread

    // Review is impossible before completion, student cannot complete their own session.
    expect((await s.post(`/sessions/${sessionId}/review`, { rating: 5 })).status()).toBe(422);
    expect((await s.post(`/sessions/${sessionId}`, { action: "complete" })).status()).toBe(403);

    // Mentor completes; earnings now list it.
    startSessionNow(sessionId);
    await expectJson(await m.post(`/sessions/${sessionId}`, { action: "complete" }), 200);
    await waitForSessionStatus(s, sessionId, "completed");
    const earnings = await expectJson(await m.get("/mentor/earnings"), 200);
    const row = (earnings.data as Json[]).find((r) => Number(r.id) === sessionId);
    expect(row, "completed session appears in the mentor's earnings").toBeTruthy();
    expect(row!.student).toBe(student.name);
    expect(Number(row!.amount)).toBeGreaterThanOrEqual(0);
    expect(Number(row!.net)).toBeLessThanOrEqual(Number(row!.amount));
    const summary = await expectJson(await m.get("/mentor/earnings/summary"), 200);
    expect(JSON.stringify(summary).length).toBeGreaterThan(5);
    // Other people's earnings are not mine.
    expect(
      JSON.stringify(
        await expectJson(
          await apiAs(request, await freshToken(request, mentor)).get("/mentor/students"),
          200,
        ),
      ),
    ).toContain(student.email);

    // Review: only the student, rating bounds enforced, mentor/outsider cannot review.
    expect((await s.post(`/sessions/${sessionId}/review`, { rating: 0 })).status()).toBe(422);
    expect((await s.post(`/sessions/${sessionId}/review`, { rating: 6 })).status()).toBe(422);
    expect((await m.post(`/sessions/${sessionId}/review`, { rating: 5 })).status()).toBe(403);
    expect((await o.post(`/sessions/${sessionId}/review`, { rating: 5 })).status()).toBe(404); // outsider: same as a missing id
    const review = unwrap<Json>(
      await expectJson(
        await s.post(`/sessions/${sessionId}/review`, {
          rating: 5,
          comment: "Excellent session",
          recommend: true,
        }),
        201,
      ),
    );
    expect(review.rating).toBe(5);
    // Public mentor page now carries the review and a rating.
    const reviews = await expectJson(
      await apiAs(request, null).get(`/reviews?mentor=${mentor.slug}`),
      [200, 401],
    );
    if (reviews.data) expect(JSON.stringify(reviews)).toContain("Excellent session");
    const pub = unwrap<Json>(
      await expectJson(await apiAs(request, null).get(`/mentors/${mentor.slug}`), 200),
    );
    expect(Number(pub.reviews)).toBe(1);
    expect(Number(pub.rating)).toBe(5);
    // Current rule (Batch 7/8): neither the student nor the mentor may archive or publish a
    // review; a mentor can only flag it and an admin decides. The review stays public.
    const reviewId = Number(review.id);
    expect(
      (await s.put(`/reviews/${reviewId}`, { status: "archived" })).status(),
    ).toBeGreaterThanOrEqual(403);
    expect((await m.put(`/reviews/${reviewId}`, { status: "archived" })).status()).toBe(422);
    const afterAttempt = await expectJson(await m.get(`/reviews?mentor=${mentor.slug}`), 200);
    expect(JSON.stringify(afterAttempt)).toContain("Excellent session");
  });

  test("a cancelled or declined session never reaches earnings and cannot be reviewed", async ({
    request,
  }) => {
    const { mentor, s, m, sessionId } = await acceptedSession(request, "Cancel");
    await expectJson(
      await s.post(`/sessions/${sessionId}`, { action: "cancel", reason: "Sick" }),
      200,
    );
    await waitForSessionStatus(m, sessionId, "cancelled");
    const earnings = await expectJson(await m.get("/mentor/earnings"), 200);
    expect((earnings.data as Json[]).map((r) => Number(r.id))).not.toContain(sessionId);
    expect((await s.post(`/sessions/${sessionId}/review`, { rating: 5 })).status()).toBe(422);
    void mentor;
  });

  test("messaging negatives: self thread, unknown mentor, guest", async ({ request }) => {
    const mentor = await createMentor(request, { label: "MsgMentor" });
    const student = await createStudent(request, "MsgStudent");
    const s = apiAs(request, student.token);
    const m = apiAs(request, await freshToken(request, mentor));
    expect((await apiAs(request, null).get("/conversations")).status()).toBe(401);
    expect(
      (await m.post("/conversations", { mentor: mentor.slug, body: "to myself" })).status(),
    ).toBe(422);
    expect((await s.post("/conversations", { mentor: "no-such-mentor", body: "x" })).status()).toBe(
      404,
    );
    expect((await s.get("/conversations/99999999")).status()).toBe(404);
  });
});

test.describe("messaging + session UI", () => {
  for (const lang of LANGS) {
    test(`${lang.code}: both users see the thread (desktop + phone)`, async ({
      page,
      request,
      browser,
    }) => {
      const { mentor, student, s, m, sessionId } = await acceptedSession(request, `Ui${lang.code}`);
      await setAccountLocale(request, student.token, lang.code);
      const text = `Thread message ${lang.code} ${Date.now().toString(36)}`;
      const opened = unwrap<Json>(
        await expectJson(await s.post("/conversations", { mentor: mentor.slug, body: text }), 201),
      );
      await expectJson(
        await m.post(`/conversations/${opened.id}/messages`, { body: `${text} reply` }),
        201,
      );
      const probe = probeErrors(page);

      await signInWithToken(page, student.token);
      for (const [name, size] of Object.entries(VIEWPORTS)) {
        await page.setViewportSize(size);
        await openMessages(page, "/messages");
        await expect(page.getByText(mentor.name).first()).toBeVisible();
        await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
        expect(await horizontalOverflow(page), `${lang.code}/${name} overflow`).toBeLessThanOrEqual(
          0,
        );
      }
      await expectHealthyPage(page, lang.code, `student messages ${lang.code}`, probe.errors);

      // php artisan serve is single-threaded: park the student page so its long-poll cannot
      // starve the mentor page below.
      await page.goto("about:blank");
      const ctx = await browser.newContext({ baseURL: BASE_URL, viewport: VIEWPORTS.desktop });
      const mentorPage = await ctx.newPage();
      await signInWithToken(mentorPage, await freshToken(request, mentor));
      await openMessages(mentorPage, "/mentor/messages");
      await expect(mentorPage.getByText(student.name).first()).toBeVisible();
      await ctx.close();
      void sessionId;
    });
  }
});
