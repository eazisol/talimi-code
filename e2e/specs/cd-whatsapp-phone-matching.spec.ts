// e2e-phase: fake
import { API_URL } from "../support/env";
import { authHeaders, expect, gotoApp, signInWithToken, test, uniqueSuffix } from "../support/fixtures";
import { LANGS, VIEWPORTS, horizontalOverflow, setAccountLocale } from "../support/lang";
import { createAdmin, createStudent, freshToken, phpEval } from "../support/roles";

/**
 * Client decision 2026-11-27 (#63): students are matched to APPROVED WhatsApp groups automatically from their
 * VERIFIED phone number. No Green API call is made here: group participants are seeded straight into the disposable
 * database exactly as a sync would store them, and verification is done by an administrator (the WhatsApp code
 * delivery needs the real Green API and stays NEEDS LIVE TEST).
 */
type Req = import("@playwright/test").APIRequestContext;
const get = (r: Req, token: string, p: string) => r.get(`${API_URL}${p}`, { headers: authHeaders(token) });
const post = (r: Req, token: string, p: string, data?: unknown) => r.post(`${API_URL}${p}`, { headers: authHeaders(token), data });
const del = (r: Req, token: string, p: string) => r.delete(`${API_URL}${p}`, { headers: authHeaders(token) });

function number() {
  // a unique, valid-looking Israeli mobile number: +9725xxxxxxxx
  return `+97250${String(Math.floor(1_000_000 + Math.random() * 8_999_999))}`;
}
function setPhone(userId: number, phone: string) {
  phpEval(`$u = App\\Models\\User::find($args['id']); $u->phone = $args['p']; $u->save(); echo json_encode(true);`, { id: userId, p: phone });
}
function seedGroup(approved: boolean, phones: string[]) {
  const chat = `e2e${uniqueSuffix()}@g.us`;
  return phpEval<number>(
    `$g = App\\Models\\WhatsAppGroup::create(['chat_id' => $args['chat'], 'name' => 'E2E Match Group', 'member_count' => count($args['phones']), 'admin_approved' => $args['approved'], 'active' => $args['approved']]);
     foreach ($args['phones'] as $p) { $digits = ltrim($p, '+'); App\\Models\\WhatsAppGroupParticipant::create(['whatsapp_group_id' => $g->id, 'jid' => $digits . '@c.us', 'phone' => $digits, 'is_admin' => false, 'last_seen_at' => now()]); }
     echo json_encode($g->id);`,
    { chat, approved, phones },
  );
}
const groupsOf = async (r: Req, token: string) => ((await (await get(r, token, "/student/whatsapp/groups")).json()).data as Array<{ id: number }>).map((g) => g.id);

test.describe("phone verification and automatic matching (API)", () => {
  test("a verified number is matched to the approved group, an unverified one is not", async ({ request }) => {
    const admin = await createAdmin(request, "WaMatchAdmin");
    const adminToken = await freshToken(request, admin);
    const a = await createStudent(request, "WaMatchA");
    const b = await createStudent(request, "WaMatchB");
    const phoneA = number();
    const phoneB = number();
    setPhone(a.id, phoneA);
    setPhone(b.id, phoneB);
    const group = seedGroup(true, [phoneA, phoneB]);

    // nothing yet: numbers are not verified, so no access (a typed number is only a claim)
    expect(await groupsOf(request, a.token)).not.toContain(group);
    expect(await groupsOf(request, b.token)).not.toContain(group);

    const verified = await post(request, adminToken, `/admin/whatsapp/students/${a.id}/phone`, { verified: true });
    expect(verified.status(), await verified.text()).toBe(200);
    expect((await verified.json()).groups_joined).toBeGreaterThanOrEqual(1);
    expect(await groupsOf(request, a.token)).toContain(group);
    expect(await groupsOf(request, b.token), "B is in the group but never verified").not.toContain(group);

    // verification state is visible to the student
    const status = await (await get(request, a.token, "/student/whatsapp/phone")).json();
    expect(JSON.stringify(status)).toMatch(/verified/i);

    // the participant list never exposes full numbers to the admin screen
    const participants = await (await get(request, adminToken, `/admin/whatsapp/groups/${group}/participants`)).json();
    expect(JSON.stringify(participants)).not.toContain(phoneA.replace("+", ""));

    // removing the verification revokes the automatic access again
    const off = await post(request, adminToken, `/admin/whatsapp/students/${a.id}/phone`, { verified: false });
    expect(off.status()).toBe(200);
    expect(await groupsOf(request, a.token)).not.toContain(group);
  });

  test("an unapproved group matches nobody; changing the number drops verification and automatic access", async ({ request }) => {
    const admin = await createAdmin(request, "WaMatchAdmin2");
    const adminToken = await freshToken(request, admin);
    const s = await createStudent(request, "WaMatchChange");
    const phone = number();
    setPhone(s.id, phone);
    const pending = seedGroup(false, [phone]);
    const approved = seedGroup(true, [phone]);

    await post(request, adminToken, `/admin/whatsapp/students/${s.id}/phone`, { verified: true });
    const ids = await groupsOf(request, s.token);
    expect(ids).toContain(approved);
    expect(ids, "an unapproved group is never joined").not.toContain(pending);

    setPhone(s.id, number()); // a different number
    expect(await groupsOf(request, s.token), "access came from the old number").not.toContain(approved);
    const verifiedAt = phpEval<string | null>(`echo json_encode(App\\Models\\User::find($args['id'])->phone_verified_at);`, { id: s.id });
    expect(verifiedAt, "a new number must be verified again").toBeNull();
  });

  test("an administrator's removal is final: re-verifying does not silently re-grant the group", async ({ request }) => {
    const admin = await createAdmin(request, "WaMatchAdmin3");
    const adminToken = await freshToken(request, admin);
    const s = await createStudent(request, "WaMatchRevoked");
    const phone = number();
    setPhone(s.id, phone);
    const group = seedGroup(true, [phone]);
    await post(request, adminToken, `/admin/whatsapp/students/${s.id}/phone`, { verified: true });
    expect(await groupsOf(request, s.token)).toContain(group);

    const member = phpEval<number>(`echo json_encode(App\\Models\\WhatsAppGroupMember::where('user_id', $args['u'])->where('whatsapp_group_id', $args['g'])->value('id'));`, { u: s.id, g: group });
    expect((await del(request, adminToken, `/admin/whatsapp/members/${member}`)).status()).toBe(200);
    expect(await groupsOf(request, s.token)).not.toContain(group);

    await post(request, adminToken, `/admin/whatsapp/students/${s.id}/phone`, { verified: false });
    await post(request, adminToken, `/admin/whatsapp/students/${s.id}/phone`, { verified: true });
    expect(await groupsOf(request, s.token), "the administrator's decision stands").not.toContain(group);
  });

  test("a number can be verified on one account only; permissions and audit", async ({ request }) => {
    const admin = await createAdmin(request, "WaMatchAdmin4");
    const adminToken = await freshToken(request, admin);
    const first = await createStudent(request, "WaOwnerA");
    const second = await createStudent(request, "WaOwnerB");
    const phone = number();
    setPhone(first.id, phone);
    await post(request, adminToken, `/admin/whatsapp/students/${first.id}/phone`, { verified: true });
    // the same number cannot be set on a second account at all, or at least cannot be verified there
    phpEval(`$u = App\\Models\\User::find($args['id']); $u->forceFill(['phone' => $args['p'], 'phone_normalized' => $args['n']])->saveQuietly(); echo json_encode(true);`, { id: second.id, p: phone, n: phone.replace("+", "") });
    const clash = await post(request, adminToken, `/admin/whatsapp/students/${second.id}/phone`, { verified: true });
    expect(clash.status(), await clash.text()).toBe(409);

    // students and guests cannot use the admin endpoints
    expect((await post(request, first.token, `/admin/whatsapp/students/${second.id}/phone`, { verified: true })).status()).toBe(403);
    expect((await request.post(`${API_URL}/admin/whatsapp/students/${second.id}/phone`, { headers: { Accept: "application/json" }, data: { verified: true } })).status()).toBe(401);
    expect((await get(request, first.token, "/admin/whatsapp/match-reviews")).status()).toBe(403);

    // the decisions are in the audit log
    const audit = await (await get(request, adminToken, "/admin/whatsapp/audit")).json();
    expect(JSON.stringify(audit)).toMatch(/phone_verified_by_admin/);

    // a profile without a valid number cannot be verified
    const noPhone = await createStudent(request, "WaNoPhone");
    const r = await post(request, adminToken, `/admin/whatsapp/students/${noPhone.id}/phone`, { verified: true });
    expect(r.status()).toBe(422);
  });

  test("students cannot start verification for someone else, and codes are validated", async ({ request }) => {
    const s = await createStudent(request, "WaCodeCheck");
    // malformed codes never reach the verifier
    for (const code of ["", "12345", "1234567", "abcdef"]) {
      const res = await post(request, s.token, "/student/whatsapp/phone/confirm", { code });
      expect(res.status(), `code "${code}"`).toBe(422);
    }
    // a well-formed code with nothing pending is refused, not accepted
    const none = await post(request, s.token, "/student/whatsapp/phone/confirm", { code: "123456" });
    expect(none.status()).toBeGreaterThanOrEqual(400);
    expect(none.status()).toBeLessThan(500);
    // no phone on the profile: a code cannot be sent (and nothing is sent anywhere)
    const send = await post(request, s.token, "/student/whatsapp/phone/verify");
    expect(send.status()).toBe(422);
    expect((await send.json()).code).toBe("PHONE_INVALID");
  });
});

for (const lang of LANGS) {
  test(`${lang.code}: the student sees the phone verification state and the matched group (desktop + phone)`, async ({ page, request }) => {
    test.setTimeout(120_000);
    const admin = await createAdmin(request, `WaUiAdmin${lang.code}`);
    const adminToken = await freshToken(request, admin);
    const s = await createStudent(request, `WaUi${lang.code}`);
    await setAccountLocale(request, s.token, lang.code);
    const phone = number();
    setPhone(s.id, phone);
    seedGroup(true, [phone]);

    await signInWithToken(page, s.token);
    for (const vp of [VIEWPORTS.mobile, VIEWPORTS.desktop]) {
      await page.setViewportSize(vp);
      await gotoApp(page, "/whatsapp-summaries");
      await expect(page.getByTestId("phone-verification")).toBeVisible({ timeout: 30_000 });
      await expect(page.getByTestId("phone-send")).toBeVisible(); // not verified yet: the way forward is offered
      await expect(page.getByTestId("phone-verified")).toHaveCount(0);
      expect(await horizontalOverflow(page), `${lang.code} ${vp.width}`).toBeLessThanOrEqual(0);
    }
    await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);

    await post(request, adminToken, `/admin/whatsapp/students/${s.id}/phone`, { verified: true });
    await gotoApp(page, "/whatsapp-summaries");
    await expect(page.getByTestId("phone-verified")).toBeVisible({ timeout: 30_000 });
    await expect(page.getByText("E2E Match Group").first()).toBeVisible({ timeout: 30_000 });
    // the full number is never printed
    expect(await page.locator("body").innerText()).not.toContain(phone.replace("+", ""));
  });
}
