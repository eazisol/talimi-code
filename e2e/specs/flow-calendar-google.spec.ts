import type { APIRequestContext } from "@playwright/test";
import { BASE_URL } from "../support/env";
import { expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import {
  BATCH4,
  STUBS,
  apiAs,
  expectJson,
  futureSlot,
  unwrap,
  type Json,
} from "../support/flow-helpers";
import { ensureStub, stopStubs, stubControl, stubReset, stubUrl } from "../support/flow-stubs";
import {
  LANGS,
  VIEWPORTS,
  expectHealthyPage,
  horizontalOverflow,
  probeErrors,
  setAccountLocale,
} from "../support/lang";
import { createMentor, createStudent, freshToken, type RoleUser } from "../support/roles";

/**
 * Flow g: Booking -> calendar event (student AND mentor calendars) -> Google sync with
 * fake-google (create / update / delete mirrored, no duplicates on re-sync) -> disconnect.
 *
 * The first describe runs on today's code. The second needs the backend started with the
 * fake-google env (E2E_STUBS=1, Agent F config keys) and is skipped otherwise.
 */

async function bookedAndAccepted(request: APIRequestContext, label: string) {
  const mentor = await createMentor(request, { label: `${label}Mentor` });
  const student = await createStudent(request, `${label}Student`);
  const outsider = await createStudent(request, `${label}Outsider`);
  const s = apiAs(request, student.token);
  const m = apiAs(request, await freshToken(request, mentor));
  const slot = futureSlot(6, "14:00");
  const topic = `${label} calendar topic`;
  const booked = unwrap<Json>(
    await expectJson(
      await s.post("/sessions", {
        mentor: mentor.slug,
        date: slot.date,
        time: slot.time,
        type: "chat",
        topic,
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
    topic,
  };
}

function itemsWindow(slot: { date: string }) {
  const from = new Date(Date.parse(`${slot.date}T00:00:00Z`) - 2 * 86_400_000)
    .toISOString()
    .slice(0, 10);
  const to = new Date(Date.parse(`${slot.date}T00:00:00Z`) + 2 * 86_400_000)
    .toISOString()
    .slice(0, 10);
  return `start=${from}&end=${to}`;
}

test.describe("booking -> calendar entries (no Google)", () => {
  test("accepted booking shows on the student's and the mentor's calendar, never on a third party's", async ({
    request,
  }) => {
    const { mentor, student, s, m, o, slot, topic } = await bookedAndAccepted(request, "CalA");
    const q = itemsWindow(slot);
    const studentItems = (await expectJson(await s.get(`/calendar/items?${q}`), 200))
      .data as Json[];
    const mentorItems = (await expectJson(await m.get(`/calendar/items?${q}`), 200)).data as Json[];
    const outsiderItems = (await expectJson(await o.get(`/calendar/items?${q}`), 200))
      .data as Json[];

    const sStudent = studentItems.filter((i) => i.source === "session" && i.title === topic);
    const sMentor = mentorItems.filter((i) => i.source === "session" && i.title === topic);
    expect(sStudent, "one session entry on the student's calendar").toHaveLength(1);
    expect(sMentor, "one session entry on the mentor's calendar").toHaveLength(1);
    expect(sStudent[0].counterpart_name).toBe(mentor.name);
    expect(sMentor[0].counterpart_name).toBe(student.name);
    expect(sStudent[0].status).toBe("upcoming");
    expect(JSON.stringify(outsiderItems)).not.toContain(topic);
    // Same instant for both parties.
    expect(sStudent[0].starts_at).toBe(sMentor[0].starts_at);
  });

  test("cancelling updates the calendar status; personal events are private CRUD", async ({
    request,
  }) => {
    const { s, m, o, sessionId, slot, topic } = await bookedAndAccepted(request, "CalB");
    const q = itemsWindow(slot);
    await expectJson(await s.post(`/sessions/${sessionId}`, { action: "cancel" }), 200);
    const items = (await expectJson(await m.get(`/calendar/items?${q}`), 200)).data as Json[];
    const entry = items.find((i) => i.source === "session" && i.title === topic);
    expect(
      entry === undefined || entry.status === "cancelled",
      "cancelled sessions are not shown as upcoming",
    ).toBe(true);

    // Personal event: create / update / delete, invalid payloads, foreign ids.
    const starts = `${slot.date}T09:00:00Z`;
    const ends = `${slot.date}T10:00:00Z`;
    const created = await expectJson(
      await s.post("/calendar/events", { title: "Exam prep", starts_at: starts, ends_at: ends }),
      201,
    );
    const id = Number(created.event.id);
    expect(created.event.synced_to_google).toBe(false);
    expect(
      (await s.post("/calendar/events", { title: "", starts_at: starts, ends_at: ends })).status(),
    ).toBe(422);
    expect(
      (
        await s.post("/calendar/events", { title: "Backwards", starts_at: ends, ends_at: starts })
      ).status(),
    ).toBe(422);
    expect(
      (
        await apiAs(request, null).post("/calendar/events", {
          title: "x",
          starts_at: starts,
          ends_at: ends,
        })
      ).status(),
    ).toBe(401);
    expect(
      (
        await o.put(`/calendar/events/${id}`, { title: "hijack", starts_at: starts, ends_at: ends })
      ).status(),
    ).toBe(404);
    expect((await o.del(`/calendar/events/${id}`)).status()).toBe(404);
    expect(
      JSON.stringify(await expectJson(await o.get(`/calendar/items?${q}`), 200)),
    ).not.toContain("Exam prep");
    const updated = await expectJson(
      await s.put(`/calendar/events/${id}`, {
        title: "Exam prep v2",
        starts_at: starts,
        ends_at: ends,
      }),
      200,
    );
    expect(updated.event.title).toBe("Exam prep v2");
    expect(JSON.stringify(await expectJson(await s.get(`/calendar/items?${q}`), 200))).toContain(
      "Exam prep v2",
    );
    await expectJson(await s.del(`/calendar/events/${id}`), 200);
    expect(
      JSON.stringify(await expectJson(await s.get(`/calendar/items?${q}`), 200)),
    ).not.toContain("Exam prep");
  });

  test("not connected: status says so and sync is refused cleanly", async ({ request }) => {
    const student = await createStudent(request, "CalNoGoogle");
    const api = apiAs(request, student.token);
    const status = await expectJson(await api.get("/calendar/status"), 200);
    expect(status.connected).toBe(false);
    const sync = await api.post("/calendar/sync");
    expect([401, 403, 409, 422]).toContain(sync.status());
    expect(typeof (await sync.json()).code).toBe("string");
    expect((await apiAs(request, null).get("/calendar/status")).status()).toBe(401);
    expect((await api.del("/calendar/disconnect")).status()).toBeLessThan(500);
  });

  for (const lang of LANGS) {
    test(`${lang.code}: calendar page renders for student and mentor (desktop + phone)`, async ({
      page,
      request,
      browser,
    }) => {
      const { student, mentor } = await bookedAndAccepted(request, `CalUi${lang.code}`);
      await setAccountLocale(request, student.token, lang.code);
      const probe = probeErrors(page);
      await signInWithToken(page, student.token);
      for (const [name, size] of Object.entries(VIEWPORTS)) {
        await page.setViewportSize(size);
        await gotoApp(page, "/calendar");
        await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
        expect(await horizontalOverflow(page), `${lang.code}/${name} overflow`).toBeLessThanOrEqual(
          0,
        );
      }
      await expectHealthyPage(page, lang.code, `calendar ${lang.code}`, probe.errors);

      const ctx = await browser.newContext({ baseURL: BASE_URL, viewport: VIEWPORTS.desktop });
      const mentorPage = await ctx.newPage();
      await signInWithToken(mentorPage, await freshToken(request, mentor));
      await gotoApp(mentorPage, "/calendar");
      await expect(mentorPage.getByText("This page didn't load")).toHaveCount(0);
      await ctx.close();
    });
  }
});

/** Walks the consent flow against fake-google and lets the backend store the tokens. */
async function connectGoogle(request: APIRequestContext, user: RoleUser) {
  const api = apiAs(request, user.token);
  const { authorization_url: url } = await expectJson(
    await api.post("/auth/google/calendar-url"),
    200,
  );
  const consent = new URL(url as string);
  expect(
    consent.origin,
    "consent URL must point at fake-google (GOOGLE_OAUTH_AUTH_URL, Agent F)",
  ).toBe(stubUrl("google"));
  consent.searchParams.set("login_hint", user.email);
  const hop1 = await request.get(consent.toString(), { maxRedirects: 0 });
  expect(hop1.status()).toBe(302);
  const callback = hop1.headers().location;
  const hop2 = await request.get(callback, { maxRedirects: 0 });
  expect([301, 302]).toContain(hop2.status());
  // The callback no longer attaches tokens by itself: it parks the grant behind a one-time code that the
  // signed-in initiator confirms (what the SPA's /auth/google/complete page does).
  const location = hop2.headers().location as string;
  expect(location).toContain("/auth/google/complete?code=");
  const code = new URL(location).searchParams.get("code") as string;
  await expectJson(await api.post("/auth/google/confirm-link", { code }), 200);
  await expect
    .poll(async () => (await (await api.get("/calendar/status")).json()).connected)
    .toBe(true);
}

async function googleEvents(email: string): Promise<Json[]> {
  const res = await fetch(`${stubUrl("google")}/__events?user=${encodeURIComponent(email)}`);
  return (await res.json()).data as Json[];
}

const live = (events: Json[]) => events.filter((e) => e.status !== "cancelled");

test.describe("calendar -> Google sync (fake Google)", () => {
  test.skip(
    !STUBS,
    "needs E2E_STUBS=1 and a backend started with the fake-google env (Agent F config keys)",
  );
  test.setTimeout(240_000);

  test.beforeAll(async () => {
    await ensureStub("google");
  });
  test.afterAll(() => stopStubs());
  test.beforeEach(async () => {
    await stubReset("google");
  });

  test("session + personal events mirror to both calendars without duplicates, then disconnect", async ({
    request,
  }) => {
    const { student, mentor, s, m, sessionId, topic, slot } = await bookedAndAccepted(
      request,
      "GSync",
    );
    await connectGoogle(request, student);
    await connectGoogle(request, mentor);

    // Connected status and first sync mirror the accepted session on BOTH calendars.
    await expectJson(await s.post("/calendar/sync"), 200);
    await expectJson(await m.post("/calendar/sync"), 200);
    const sessionOn = async (email: string) =>
      live(await googleEvents(email)).filter((e) => JSON.stringify(e).includes(topic));
    await expect.poll(async () => (await sessionOn(student.email)).length).toBe(1);
    await expect.poll(async () => (await sessionOn(mentor.email)).length).toBe(1);

    // Re-sync is idempotent: still exactly one event each, same ids.
    const before = (await sessionOn(student.email)).map((e) => e.id);
    await expectJson(await s.post("/calendar/sync"), 200);
    await expectJson(await s.post("/calendar/sync"), 200);
    expect((await sessionOn(student.email)).map((e) => e.id)).toEqual(before);
    const status = await expectJson(await s.get("/calendar/status"), 200);
    expect(status.connected).toBe(true);
    expect(Number(status.synced_events)).toBeGreaterThanOrEqual(1);

    // Personal event: created straight away on Google, updated in place, deleted.
    const starts = `${slot.date}T07:00:00Z`;
    const ends = `${slot.date}T08:00:00Z`;
    const created = await expectJson(
      await s.post("/calendar/events", {
        title: "Mirrored exam prep",
        starts_at: starts,
        ends_at: ends,
      }),
      201,
    );
    const eventId = Number(created.event.id);
    await expect
      .poll(
        async () =>
          live(await googleEvents(student.email)).filter((e) =>
            JSON.stringify(e).includes("Mirrored exam prep"),
          ).length,
      )
      .toBe(1);
    await expectJson(
      await s.put(`/calendar/events/${eventId}`, {
        title: "Mirrored exam prep v2",
        starts_at: starts,
        ends_at: ends,
      }),
      200,
    );
    await expect
      .poll(
        async () =>
          live(await googleEvents(student.email)).filter((e) =>
            JSON.stringify(e).includes("Mirrored exam prep v2"),
          ).length,
      )
      .toBe(1);
    expect(
      live(await googleEvents(student.email)).filter((e) =>
        JSON.stringify(e).includes("Mirrored exam prep"),
      ),
      "update patched in place, no duplicate",
    ).toHaveLength(1);
    await expectJson(await s.del(`/calendar/events/${eventId}`), 200);
    await expect
      .poll(
        async () =>
          live(await googleEvents(student.email)).filter((e) =>
            JSON.stringify(e).includes("Mirrored exam prep"),
          ).length,
      )
      .toBe(0);

    // Cancelling the session removes it from Google on the next sync, for both people.
    await expectJson(await s.post(`/sessions/${sessionId}`, { action: "cancel" }), 200);
    await expectJson(await s.post("/calendar/sync"), 200);
    await expectJson(await m.post("/calendar/sync"), 200);
    await expect.poll(async () => (await sessionOn(student.email)).length).toBe(0);
    await expect.poll(async () => (await sessionOn(mentor.email)).length).toBe(0);

    // An event created inside Google comes back as a busy block on the Talimi calendar.
    await fetch(`${stubUrl("google")}/__seed`, {
      method: "POST",
      headers: { "content-type": "application/json" },
      body: JSON.stringify({
        user: student.email,
        summary: "Dentist appointment",
        start: `${slot.date}T12:00:00Z`,
        end: `${slot.date}T13:00:00Z`,
      }),
    });
    await expectJson(await s.post("/calendar/sync"), 200);
    const items = (await expectJson(await s.get(`/calendar/items?${itemsWindow(slot)}`), 200))
      .data as Json[];
    expect(
      items.some((i) => i.source === "google"),
      "external Google event imported as busy",
    ).toBe(true);

    // Disconnect: status flips, imported blocks vanish, revoke reached Google, other user unaffected.
    await expectJson(await s.del("/calendar/disconnect"), 200);
    expect((await expectJson(await s.get("/calendar/status"), 200)).connected).toBe(false);
    const after = (await expectJson(await s.get(`/calendar/items?${itemsWindow(slot)}`), 200))
      .data as Json[];
    expect(after.some((i) => i.source === "google")).toBe(false);
    const requests = (await (await fetch(`${stubUrl("google")}/__requests`)).json()).data as Array<{
      path: string;
    }>;
    expect(
      requests.some((r) => r.path === "/revoke"),
      "token revoked at Google",
    ).toBe(true);
    expect((await expectJson(await m.get("/calendar/status"), 200)).connected).toBe(true);
    expect((await s.post("/calendar/sync")).status()).toBeGreaterThanOrEqual(400);
  });

  test("Google failures degrade cleanly: 429, forced 410, revoked refresh token", async ({
    request,
  }) => {
    const student = await createStudent(request, "GFail");
    const s = apiAs(request, student.token);
    await connectGoogle(request, student);
    await stubControl("google", {
      failNext: { status: 429, times: 1, reason: "rateLimitExceeded" },
    });
    const limited = await s.post("/calendar/sync");
    expect(limited.status()).toBe(429);
    expect(typeof (await limited.json()).code).toBe("string");
    await expectJson(await s.post("/calendar/sync"), 200);

    await stubControl("google", { expireSync: true });
    await expectJson(await s.post("/calendar/sync"), 200); // falls back to a full sync, never 5xx
    await stubControl("google", { expireSync: false });

    await stubControl("google", { expiresIn: 1 });
    await stubControl("google", { refreshFails: true });
    const dead = await s.post("/calendar/sync");
    expect(dead.status()).toBeLessThan(500);
  });

  test("sync tokens: second sync is incremental (Batch 4 Agent F)", async ({ request }) => {
    // By design the sync lists a -1/+1 month window on every run and never uses a syncToken
    // (see the batch 4 calendar report), so this is intentionally not run. Remove the fixme only
    // if incremental sync is ever approved and built.
    test.fixme(true, "incremental syncToken sync is not implemented (design decision)");
    const student = await createStudent(request, "GToken");
    const s = apiAs(request, student.token);
    await connectGoogle(request, student);
    await expectJson(await s.post("/calendar/sync"), 200);
    await expectJson(await s.post("/calendar/sync"), 200);
    const requests = (await (await fetch(`${stubUrl("google")}/__requests`)).json()).data as Array<{
      query: Record<string, string>;
    }>;
    expect(
      requests.some((r) => r.query?.syncToken),
      "second list call sent a syncToken",
    ).toBe(true);
  });
});
