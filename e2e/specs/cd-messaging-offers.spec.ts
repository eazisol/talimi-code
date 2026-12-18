// e2e-phase: base
import { API_URL, BASE_URL } from "../support/env";
import {
  authHeaders,
  expect,
  registerUser,
  signInWithToken,
  test,
  waitForHydration,
  type TestUser,
} from "../support/fixtures";
import { expectJson, unwrap, type Json } from "../support/flow-helpers";
import { LANGS, VIEWPORTS, horizontalOverflow, setAccountLocale } from "../support/lang";
import { phpEval } from "../support/roles";
import { createEligibleMentor, type TestMentor } from "../support/sessions-b4-helpers";

/**
 * Client decisions 2026-11-27: (#34) a student may message any eligible provider directly; the provider can, inside
 * the conversation, send a Request Booking or Request Payment card. Payment cards never charge anything.
 */
type Req = import("@playwright/test").APIRequestContext;

const api = (request: Req, token: string) => ({
  get: (p: string) => request.get(`${API_URL}${p}`, { headers: authHeaders(token) }),
  post: (p: string, data?: unknown, extra: Record<string, string> = {}) =>
    request.post(`${API_URL}${p}`, { headers: { ...authHeaders(token), ...extra }, data }),
});

async function thread(request: Req, student: TestUser, mentor: TestMentor) {
  const s = api(request, student.token);
  const opened = unwrap<Json>(
    await expectJson(await s.post("/conversations", { mentor: mentor.slug, body: "Hello, can you help me?" }), 201),
  );
  return opened.id as number;
}

/** Two real, bookable slots of the provider ("YYYY-MM-DD HH:mm" in the provider's timezone). */
async function providerSlots(request: Req, mentor: TestMentor, conversationId: number, n = 2) {
  const body = await expectJson(await api(request, mentor.token).get(`/conversations/${conversationId}/offer-slots`), 200);
  const days = (body.data.days ?? body.days) as Array<{ date: string; slots: string[] }>;
  const all = days.flatMap((d) => d.slots.map((t) => `${d.date} ${t}`));
  expect(all.length, "provider has real slots").toBeGreaterThanOrEqual(n + 2);
  return all.slice(2, 2 + n); // skip the very first ones (may be too close to now)
}

test.describe("direct messaging policy (API)", () => {
  test("a student can write to any eligible provider with no booking; hidden providers are unreachable", async ({ request }) => {
    const student = await registerUser(request, "MsgStudent");
    const mentor = await createEligibleMentor(request, "MsgOpen");
    expect(await thread(request, student, mentor)).toBeGreaterThan(0);

    const hidden = await createEligibleMentor(request, "MsgHidden");
    phpEval(`App\\Models\\MentorProfile::where('slug', $args['slug'])->update(['is_listed' => false]); echo json_encode(true);`, { slug: hidden.slug });
    const res = await api(request, student.token).post("/conversations", { mentor: hidden.slug, body: "hi" });
    expect(res.status()).toBe(404);
  });

  test("a provider cannot start a thread with an unrelated student; strangers cannot read or write", async ({ request }) => {
    const student = await registerUser(request, "MsgA");
    const stranger = await registerUser(request, "MsgStranger");
    const mentor = await createEligibleMentor(request, "MsgProv");
    const id = await thread(request, student, mentor);

    const cold = await api(request, mentor.token).post("/conversations", { user_id: stranger.id, body: "hello" });
    expect([403, 404, 422], `provider-initiated cold message: ${cold.status()}`).toContain(cold.status());

    const peek = await api(request, stranger.token).get(`/conversations/${id}`);
    expect([403, 404]).toContain(peek.status());
    const write = await api(request, stranger.token).post(`/conversations/${id}/messages`, { body: "intrude" });
    expect([403, 404]).toContain(write.status());

    // student to student / provider to provider is not messaging either
    const otherMentor = await createEligibleMentor(request, "MsgProv2");
    const p2p = await api(request, mentor.token).post("/conversations", { user_id: otherMentor.id, body: "x" });
    expect(p2p.status()).toBeGreaterThanOrEqual(400);
    const s2s = await api(request, student.token).post("/conversations", { user_id: stranger.id, body: "x" });
    expect(s2s.status()).toBeGreaterThanOrEqual(400);
  });
});

test.describe("payment offers (API, never a real payment)", () => {
  test("provider asks for an amount; it is idempotent, answered once, never marked paid, chat continues", async ({ request }) => {
    const student = await registerUser(request, "PayStudent");
    const mentor = await createEligibleMentor(request, "PayProv");
    const id = await thread(request, student, mentor);
    const p = api(request, mentor.token);
    const s = api(request, student.token);

    const first = await p.post(`/conversations/${id}/offers`, { kind: "payment", amount_cents: 2500, title: "Extra help" }, { "Idempotency-Key": "pay-1" });
    expect(first.status(), await first.text()).toBe(201);
    const offer = (await first.json()).data as Json;
    expect(offer.status).toBe("pending");
    expect(offer.amount_cents).toBe(2500);
    expect(offer.payment_processed).toBe(false);

    const again = await p.post(`/conversations/${id}/offers`, { kind: "payment", amount_cents: 2500, title: "Extra help" }, { "Idempotency-Key": "pay-1" });
    expect(again.status()).toBe(200);
    expect(((await again.json()).data as Json).id, "same key = same offer").toBe(offer.id);

    // a student cannot send offers
    expect((await s.post(`/conversations/${id}/offers`, { kind: "payment", amount_cents: 100 })).status()).toBe(403);
    // the provider cannot answer their own offer; an outsider cannot touch it
    expect((await p.post(`/offers/${offer.id}/accept`, {})).status()).toBeGreaterThanOrEqual(403);
    const outsider = await registerUser(request, "PayOutsider");
    expect([403, 404]).toContain((await api(request, outsider.token).post(`/offers/${offer.id}/accept`, {})).status());
    expect([403, 404]).toContain((await api(request, outsider.token).get(`/offers/${offer.id}/history`)).status());

    const accepted = await s.post(`/offers/${offer.id}/accept`, {});
    expect(accepted.status(), await accepted.text()).toBe(200);
    const done = (await accepted.json()).data as Json;
    expect(done.status).toBe("accepted");
    expect(done.payment_processed, "accepting never means a payment happened").toBe(false);
    expect(JSON.stringify(done).toLowerCase()).not.toMatch(/"status":"paid"/);

    // answered once only: accepting again is a harmless repeat (idempotent), the other answers are refused
    const repeat = await s.post(`/offers/${offer.id}/accept`, {});
    expect(repeat.status()).toBe(200);
    expect(((await repeat.json()).data as Json).status).toBe("accepted");
    expect((await s.post(`/offers/${offer.id}/decline`, {})).status()).toBeGreaterThanOrEqual(400);
    expect((await p.post(`/offers/${offer.id}/cancel`, {})).status()).toBeGreaterThanOrEqual(400);

    // the conversation is not blocked
    expect((await s.post(`/conversations/${id}/messages`, { body: "Thanks, noted" })).status()).toBe(201);
    // audit trail for the participants
    const history = await expectJson(await p.get(`/offers/${offer.id}/history`), 200);
    expect(JSON.stringify(history).toLowerCase()).toMatch(/accept/);
  });

  test("decline and cancel work; limits and bad amounts are refused", async ({ request }) => {
    const student = await registerUser(request, "PayDeclStudent");
    const mentor = await createEligibleMentor(request, "PayDeclProv");
    const id = await thread(request, student, mentor);
    const p = api(request, mentor.token);
    const s = api(request, student.token);

    const a = ((await (await p.post(`/conversations/${id}/offers`, { kind: "payment", amount_cents: 1000 })).json()).data) as Json;
    const b = ((await (await p.post(`/conversations/${id}/offers`, { kind: "payment", amount_cents: 2000 })).json()).data) as Json;
    expect(((await (await s.post(`/offers/${a.id}/decline`, {})).json()).data as Json).status).toBe("declined");
    expect(((await (await p.post(`/offers/${b.id}/cancel`, {})).json()).data as Json).status).toBe("cancelled");
    expect((await s.post(`/offers/${b.id}/accept`, {})).status(), "cancelled offer cannot be accepted").toBeGreaterThanOrEqual(400);

    for (const bad of [0, -5, 1.5, 99_999_999_999]) {
      expect((await p.post(`/conversations/${id}/offers`, { kind: "payment", amount_cents: bad })).status(), `amount ${bad}`).toBe(422);
    }
    // pending cap per conversation
    let refused = 0;
    for (let i = 0; i < 8; i++) {
      const r = await p.post(`/conversations/${id}/offers`, { kind: "payment", amount_cents: 500 + i });
      if (r.status() === 422 || r.status() === 429) refused++;
    }
    expect(refused, "too many open offers are refused").toBeGreaterThan(0);
  });

  test("an overdue offer reads as expired and can no longer be accepted", async ({ request }) => {
    const student = await registerUser(request, "PayExpStudent");
    const mentor = await createEligibleMentor(request, "PayExpProv");
    const id = await thread(request, student, mentor);
    const created = ((await (await api(request, mentor.token).post(`/conversations/${id}/offers`, { kind: "payment", amount_cents: 700 })).json()).data) as Json;
    phpEval(`App\\Models\\ChatOffer::whereKey($args['id'])->update(['expires_at' => now()->subMinute()]); echo json_encode(true);`, { id: created.id });
    const list = await expectJson(await api(request, student.token).get(`/conversations/${id}/offers`), 200);
    expect((list.data as Json[]).find((o) => o.id === created.id)?.status).toBe("expired");
    expect((await api(request, student.token).post(`/offers/${created.id}/accept`, {})).status()).toBeGreaterThanOrEqual(400);
  });
});

test.describe("booking offers (API)", () => {
  test("only real slots can be offered; accepting books one session; a taken slot cannot be double-booked", async ({ request }) => {
    const student = await registerUser(request, "BkStudent");
    const other = await registerUser(request, "BkStudent2");
    const mentor = await createEligibleMentor(request, "BkProv");
    const id = await thread(request, student, mentor);
    const id2 = await thread(request, other, mentor);
    const p = api(request, mentor.token);
    const s = api(request, student.token);

    const [slotA, slotB] = await providerSlots(request, mentor, id);

    // invented / malformed / past slots are refused
    const base = { kind: "booking", type: "chat", duration_minutes: 60 };
    for (const slots of [["2099-01-01 03:00"], ["not-a-slot"], ["2020-01-01 10:00"]]) {
      expect((await p.post(`/conversations/${id}/offers`, { ...base, slots })).status(), JSON.stringify(slots)).toBe(422);
    }
    // a student cannot send one
    expect((await s.post(`/conversations/${id}/offers`, { ...base, slots: [slotA] })).status()).toBe(403);

    const offer1 = ((await (await p.post(`/conversations/${id}/offers`, { ...base, slots: [slotA, slotB] })).json()).data) as Json;
    const offer2 = ((await (await p.post(`/conversations/${id2}/offers`, { ...base, slots: [slotA] })).json()).data) as Json;
    expect(offer1.status).toBe("pending");

    // must pick one of the offered slots
    expect((await s.post(`/offers/${offer1.id}/accept`, {})).status()).toBe(422);
    expect((await s.post(`/offers/${offer1.id}/accept`, { slot: "2099-01-01 03:00" })).status()).toBe(422);

    const ok = await s.post(`/offers/${offer1.id}/accept`, { slot: slotA });
    expect(ok.status(), await ok.text()).toBe(200);
    const accepted = (await ok.json()).data as Json;
    expect(accepted.status).toBe("accepted");
    expect(accepted.selected_slot).toBe(slotA);
    expect(accepted.session_id, "booked through the normal booking system").toBeGreaterThan(0);
    const session = await expectJson(await s.get(`/sessions/${accepted.session_id}`), 200);
    expect(JSON.stringify(session)).toContain(slotA.slice(0, 10));
    const sessions = phpEval<number>(`echo json_encode(App\\Models\\MentorSession::where('id', $args['id'])->count());`, { id: accepted.session_id });
    expect(sessions).toBe(1);

    // the same slot is now taken for the other student's offer: no double booking
    const clash = await api(request, other.token).post(`/offers/${offer2.id}/accept`, { slot: slotA });
    expect(clash.status(), await clash.text()).toBeGreaterThanOrEqual(400); // any 4xx
    expect(clash.status()).toBeLessThan(500);
    const after = phpEval<number>(
      `echo json_encode(App\\Models\\MentorSession::where('mentor_id', $args['m'])->whereNotIn('status', ['cancelled','declined'])->count());`,
      { m: mentor.id },
    );
    expect(after, "exactly one active session for the provider").toBe(1);
  });

  test("two students accepting the same slot at the same time: exactly one session", async ({ request }) => {
    const a = await registerUser(request, "BkRaceA");
    const b = await registerUser(request, "BkRaceB");
    const mentor = await createEligibleMentor(request, "BkRaceProv");
    const ca = await thread(request, a, mentor);
    const cb = await thread(request, b, mentor);
    const [slot] = await providerSlots(request, mentor, ca, 1);
    const p = api(request, mentor.token);
    const base = { kind: "booking", type: "chat", duration_minutes: 60, slots: [slot] };
    const oa = ((await (await p.post(`/conversations/${ca}/offers`, base)).json()).data) as Json;
    const ob = ((await (await p.post(`/conversations/${cb}/offers`, base)).json()).data) as Json;
    const [ra, rb] = await Promise.all([
      api(request, a.token).post(`/offers/${oa.id}/accept`, { slot }),
      api(request, b.token).post(`/offers/${ob.id}/accept`, { slot }),
    ]);
    const codes = [ra.status(), rb.status()].sort();
    expect(codes[0], `statuses ${codes}`).toBe(200);
    expect(codes[1]).toBeGreaterThanOrEqual(400);
    expect(codes[1]).toBeLessThan(500);
    const active = phpEval<number>(
      `echo json_encode(App\\Models\\MentorSession::where('mentor_id', $args['m'])->whereNotIn('status', ['cancelled','declined'])->count());`,
      { m: mentor.id },
    );
    expect(active).toBe(1);
  });
});

for (const lang of LANGS) {
  test(`${lang.code}: provider sends payment + booking cards, student sees and answers them (desktop + phone)`, async ({ page, request, browser }) => {
    test.setTimeout(240_000);
    const student = await registerUser(request, `OfferUi${lang.code}`);
    const mentor = await createEligibleMentor(request, `OfferUiProv${lang.code}`);
    await setAccountLocale(request, student.token, lang.code);
    const id = await thread(request, student, mentor);

    // provider: opens the thread and uses the two buttons
    const pctx = await browser.newContext({ baseURL: BASE_URL, viewport: VIEWPORTS.desktop });
    const ppage = await pctx.newPage();
    await signInWithToken(ppage, mentor.token);
    await ppage.goto("/mentor/messages");
    await waitForHydration(ppage);
    await ppage.getByText(student.name).first().click();
    await expect(ppage.getByTestId("request-booking")).toBeVisible({ timeout: 20_000 });
    await expect(ppage.getByTestId("request-payment")).toBeVisible();
    await ppage.getByTestId("request-payment").click();
    await ppage.getByTestId("offer-amount").fill("30");
    await ppage.getByTestId("offer-send-payment").click();
    await expect(ppage.locator("[data-testid^='offer-card-']").first()).toBeVisible({ timeout: 20_000 });
    await ppage.getByTestId("request-booking").click();
    await ppage.locator("[data-testid^='pick-slot-']").nth(2).click();
    await ppage.getByTestId("offer-send-booking").click();
    await expect(ppage.locator("[data-testid^='offer-card-']")).toHaveCount(2, { timeout: 20_000 });
    await ppage.goto("about:blank");
    await pctx.close();

    const offers = await expectJson(await api(request, student.token).get(`/conversations/${id}/offers`), 200);
    const list = offers.data as Json[];
    expect(list.map((o) => o.kind).sort()).toEqual(["booking", "payment"]);
    const sent = list.find((o) => o.kind === "payment") as Json;
    expect(sent.amount_cents).toBe(3000);
    const booking = list.find((o) => o.kind === "booking") as Json;
    expect(booking.slots.length).toBeGreaterThan(0);
    expect(booking.status).toBe("pending");

    // student: sees the card with accept/decline, nothing says "paid"
    await signInWithToken(page, student.token);
    for (const vp of [VIEWPORTS.desktop, VIEWPORTS.mobile]) {
      await page.setViewportSize(vp);
      await page.goto("/messages");
      await waitForHydration(page);
      await page.getByText(mentor.name).first().click();
      const card = page.getByTestId(`offer-card-${sent.id}`);
      await expect(card).toBeVisible({ timeout: 20_000 });
      await expect(page.getByTestId(`offer-accept-${sent.id}`)).toBeVisible();
      await expect(page.getByTestId(`offer-decline-${sent.id}`)).toBeVisible();
      expect((await card.innerText()).toLowerCase()).not.toMatch(/\bpaid\b|مدفوع|שולם/);
      expect(await horizontalOverflow(page), `${lang.code} ${vp.width}`).toBeLessThanOrEqual(0);
    }
    await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
    await page.getByTestId(`offer-accept-${sent.id}`).click();
    await expect
      .poll(
        async () =>
          ((await (await api(request, student.token).get(`/conversations/${id}/offers`)).json()).data as Json[]).find((o) => o.id === sent.id)?.status,
        { timeout: 20_000 },
      )
      .toBe("accepted");
    await expect(page.getByTestId(`offer-accept-${sent.id}`)).toHaveCount(0);
    const final = await expectJson(await api(request, student.token).get(`/conversations/${id}/offers`), 200);
    expect((final.data as Json[])[0].payment_processed).toBe(false);
    await page.goto("about:blank");
  });
}
