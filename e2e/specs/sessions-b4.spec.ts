import type { APIRequestContext } from "@playwright/test";
import { API_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  registerUser,
  shot,
  signInWithToken,
  test,
} from "../support/fixtures";
import { LANGS, setAccountLocale, setGuestLang } from "../support/lang";
import { createEligibleMentor, firstSlot, startSessionNow } from "../support/sessions-b4-helpers";

/**
 * Batch 4 / Agent D: bookings, sessions, messaging, reviews and earnings. Data comes from the
 * API (fresh users each test, bookable mentor seeded in the disposable DB); assertions use
 * structure and API state, never hard-coded translations.
 */

async function book(
  request: APIRequestContext,
  token: string,
  slug: string,
  date: string,
  time: string,
) {
  return request.post(`${API_URL}/sessions`, {
    headers: authHeaders(token),
    data: { mentor: slug, date, time, type: "zoom", topic: "E2E topic" },
  });
}

async function act(request: APIRequestContext, token: string, id: number, action: string) {
  return request.post(`${API_URL}/sessions/${id}`, {
    headers: authHeaders(token),
    data: { action },
  });
}

test.describe("sessions api journeys", () => {
  test("book, double-book rejected, lifecycle, invalid transitions, review", async ({
    request,
  }) => {
    const mentor = await createEligibleMentor(request, "Mentor");
    const student = await registerUser(request, "Student");
    const rival = await registerUser(request, "Rival");
    const slot = await firstSlot(request, mentor.slug);

    const first = await book(request, student.token, mentor.slug, slot.date, slot.time);
    expect(first.status(), await first.text()).toBe(201);
    const id = (await first.json()).data.id as number;

    // Same slot, second student: clean validation error, no 500.
    const second = await book(request, rival.token, mentor.slug, slot.date, slot.time);
    expect(second.status()).toBe(422);

    // The slot disappears from the public list.
    const after = await firstSlot(request, mentor.slug);
    expect(`${after.date} ${after.time}`).not.toBe(`${slot.date} ${slot.time}`);

    // Wrong people / wrong moves.
    expect((await act(request, student.token, id, "accept")).status()).toBe(403);
    expect((await act(request, rival.token, id, "cancel")).status()).toBe(403);
    expect((await act(request, mentor.token, id, "complete")).status()).toBe(422);

    expect((await act(request, mentor.token, id, "accept")).status()).toBe(200);
    expect((await act(request, mentor.token, id, "accept")).status()).toBe(422);
    startSessionNow(id);
    expect((await act(request, mentor.token, id, "complete")).status()).toBe(200);
    expect((await act(request, student.token, id, "cancel")).status()).toBe(422);

    // Review: only the student, rating bounds, once.
    const review = (token: string, rating: number) =>
      request.post(`${API_URL}/sessions/${id}/review`, {
        headers: authHeaders(token),
        data: { rating, comment: "great" },
      });
    expect((await review(rival.token, 5)).status()).toBe(404); // outsider: same as a missing id
    expect((await review(student.token, 9)).status()).toBe(422);
    expect((await review(student.token, 5)).status()).toBe(201);
    expect((await review(student.token, 4)).status()).toBe(200);

    // Mentor earnings: completed + unpaid -> pending net = 20.00 - 5% (client-confirmed default) = 19.00
    const summary = await request.get(`${API_URL}/mentor/earnings/summary`, {
      headers: authHeaders(mentor.token),
    });
    expect(summary.status()).toBe(200);
    const data = (await summary.json()).data;
    expect(data.pending).toBe(19);
    expect(data.available).toBe(0);
  });

  test("messaging: students reach any eligible provider directly, nobody else; outsiders locked out of existing threads", async ({
    request,
  }) => {
    const mentor = await createEligibleMentor(request, "MsgMentor");
    const student = await registerUser(request, "MsgStudent");
    const other = await registerUser(request, "MsgOther");

    // Client decision 2026-11-27 (#34): a student may message any eligible PROVIDER directly, but there is no
    // student-to-student (or other cross-role) messaging.
    const crossRole = await request.post(`${API_URL}/conversations`, {
      headers: authHeaders(student.token),
      data: { user_id: other.id, body: "hi" },
    });
    expect([403, 404, 422], `student to student: ${crossRole.status()}`).toContain(crossRole.status());

    const started = await request.post(`${API_URL}/conversations`, {
      headers: authHeaders(student.token),
      data: { mentor: mentor.slug, body: "hello mentor" },
    });
    expect(started.status(), await started.text()).toBe(201);
    const cid = (await started.json()).data.id as number;

    for (const path of [`conversations/${cid}`, `conversations/${cid}/poll?timeout=0`]) {
      const res = await request.get(`${API_URL}/${path}`, { headers: authHeaders(other.token) });
      expect(res.status(), path).toBe(403);
    }
    const poll = await request.get(`${API_URL}/conversations/${cid}/poll?after_id=0&timeout=0`, {
      headers: authHeaders(mentor.token),
    });
    expect(poll.status()).toBe(200);
    expect((await poll.json()).data.messages.length).toBe(1);
  });

  test("an unapproved / plan-inactive mentor cannot be booked", async ({ request }) => {
    const inactive = await createEligibleMentor(request, "NoPlan", { plan: false });
    const student = await registerUser(request, "NoPlanStudent");
    const res = await book(request, student.token, inactive.slug, "2030-01-07", "10:00");
    expect(res.status()).toBe(422);
    expect((await res.json()).code).toBe("PROVIDER_UNAVAILABLE");
  });
});

for (const { code: lang, dir } of LANGS) {
  for (const vp of [
    { name: "desktop", width: 1280, height: 800 },
    { name: "phone", width: 390, height: 844 },
  ]) {
    test(`sessions ui renders for student and mentor (${lang}, ${vp.name})`, async ({
      browser,
      request,
    }) => {
      const mentor = await createEligibleMentor(request, `Ui-${lang}-${vp.name}`);
      const student = await registerUser(request, `UiS-${lang}-${vp.name}`);
      const slot = await firstSlot(request, mentor.slug);
      const booked = await book(request, student.token, mentor.slug, slot.date, slot.time);
      expect(booked.status()).toBe(201);
      const id = (await booked.json()).data.id as number;

      // Student: /sessions lists the pending booking and offers cancel.
      const sCtx = await browser.newContext({ viewport: { width: vp.width, height: vp.height } });
      const sPage = await sCtx.newPage();
      await setAccountLocale(request, student.token, lang);
      await setGuestLang(sPage, lang);
      await signInWithToken(sPage, student.token);
      await gotoApp(sPage, "/sessions");
      await expect(sPage.locator("html")).toHaveAttribute("dir", dir);
      await expect(sPage.locator("main .shadow-soft").first()).toBeVisible();
      await expect(sPage.getByText(mentor.name).first()).toBeVisible();
      const overflow = await sPage.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      );
      expect(overflow).toBeLessThanOrEqual(1);
      await shot(sPage, `sessions-student-${lang}-${vp.name}`);
      await sCtx.close();

      // Mentor: request visible, accept through the UI, API confirms status.
      const mCtx = await browser.newContext({ viewport: { width: vp.width, height: vp.height } });
      const mPage = await mCtx.newPage();
      await setAccountLocale(request, mentor.token, lang);
      await setGuestLang(mPage, lang);
      await signInWithToken(mPage, mentor.token);
      await gotoApp(mPage, "/mentor/sessions");
      await expect(mPage.getByText(student.name).first()).toBeVisible();
      await shot(mPage, `sessions-mentor-${lang}-${vp.name}`);
      const accept = mPage.locator("main button").filter({
        has: mPage.locator('svg[class*="lucide-circle-check"], svg[class*="lucide-check-circle"]'),
      });
      await accept.first().click();
      await expect
        .poll(async () => {
          const r = await request.get(`${API_URL}/sessions/${id}`, {
            headers: authHeaders(mentor.token),
          });
          return (await r.json()).data.status;
        })
        .toBe("upcoming");

      for (const route of ["/mentor/earnings", "/mentor/students", "/mentor/reviews"]) {
        await gotoApp(mPage, route);
        await expect(mPage.locator("main")).toBeVisible();
        const o = await mPage.evaluate(
          () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
        );
        expect(o, route).toBeLessThanOrEqual(1);
      }
      await shot(mPage, `sessions-earnings-${lang}-${vp.name}`);
      await mCtx.close();
    });
  }
}
