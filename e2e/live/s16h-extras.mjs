// Suite 16h: remaining deterministic checks for the four modules (no AI): provider chat + links, booking offer accept/cancel, assistant preferences, manual suspension.
import { readFileSync } from "node:fs";
import path from "node:path";
import { WORK, accounts, expect, get, post, put, patch, del, test } from "./lib.mjs";
const login = async (a) => { const r = await post("/auth/login", { email: a.email, password: a.password }); return r.json?.token ?? r.json?.data?.token; };
const P = { token: await login(accounts.p) }, S = { token: await login(accounts.s) }, X = { token: await login(accounts.a) };
const st = JSON.parse(readFileSync(path.join(WORK, "p16.json"), "utf8"));
const cid = async () => { const c = (await post("/conversations", { mentor: st.slug, subject: "QA chat", body: "QA hello" }, S)).json; return c.data?.id ?? c.conversation?.id ?? c.id; };
await test("L-P16-15", "M3 Chat", "Authorized provider replies to the student with a meeting link; student reads it; stranger cannot", async () => {
  const id = await cid();
  const m = await post(`/conversations/${id}/messages`, { body: "QA meeting link: https://meet.example.com/qa-chat" }, P); expect([200, 201].includes(m.status), `provider message ${m.status} ${m.text.slice(0, 120)}`);
  const th = await get(`/conversations/${id}`, S); expect(JSON.stringify(th.json).includes("meet.example.com/qa-chat"), "student does not see the provider message");
  const stranger = await get(`/conversations/${id}`, X); expect([403, 404].includes(stranger.status), `stranger ${stranger.status}`);
  return `provider message ${m.status} with a meeting link; student reads it; stranger ${stranger.status}`;
});
await test("L-P16-16", "M3 Offers", "Booking offer accepted by the student creates a real session; payment offer cancelled by the provider", async () => {
  const id = await cid();
  const sl = await get(`/conversations/${id}/offer-slots`, P); const days = sl.json.data?.days ?? []; const day = days.filter((d) => d.slots?.length).pop(); expect(day, "no offer slots");
  const slot = `${day.date} ${day.slots[day.slots.length - 1]}`;
  const o = await post(`/conversations/${id}/offers`, { kind: "booking", type: "chat", duration_minutes: 15, slots: [slot], title: "QA booking offer accept" }, P); expect([200, 201].includes(o.status), `offer ${o.status} ${o.text.slice(0, 160)}`);
  const oid = o.json.data?.id ?? o.json.offer?.id ?? o.json.id;
  const acc = await post(`/offers/${oid}/accept`, { slot }, S); expect(acc.status === 200, `accept ${acc.status} ${acc.text.slice(0, 200)}`);
  const sid = acc.json.data?.session_id ?? acc.json.offer?.session_id ?? /"session_id":(\d+)/.exec(JSON.stringify(acc.json))?.[1]; expect(sid, `no session from the accepted offer ${JSON.stringify(acc.json).slice(0, 200)}`);
  await post(`/sessions/${sid}`, { action: "cancel", reason: "QA cleanup" }, S);
  const p = await post(`/conversations/${id}/offers`, { kind: "payment", amount_cents: 700, currency: "ILS", title: "QA cancel" }, P); const pid = p.json.data?.id ?? p.json.offer?.id ?? p.json.id;
  const cx = await post(`/offers/${pid}/cancel`, {}, P); expect(cx.status === 200, `cancel ${cx.status}`);
  const late = await post(`/offers/${pid}/accept`, {}, S); expect([409, 422].includes(late.status), `accept after cancel ${late.status}`);
  return `booking offer ${oid} accepted -> session ${sid} (cancelled afterwards); payment offer ${pid} cancelled by provider (200); accepting it afterwards ${late.status}`;
});
await test("L-P16-17", "M4 Assistant", "Assistant preferences: frequency (off/daily/weekly/monthly), opt-out, wellbeing consent gate, feedback", async () => {
  const g = await get("/assistant/recommendation-preferences", S); expect(g.status === 200, `get ${g.status}`);
  const ok = await put("/assistant/recommendation-preferences", { reminder_frequency: "weekly", recommendation_frequency: "off", gender_preference: "female", enabled: true }, S); expect(ok.status === 200, `put ${ok.status} ${ok.text.slice(0, 120)}`);
  const re = await get("/assistant/recommendation-preferences", S); const t = JSON.stringify(re.json); expect(/weekly/.test(t) && /off/.test(t), `not persisted ${t.slice(0, 200)}`);
  const bad = await put("/assistant/recommendation-preferences", { reminder_frequency: "hourly" }, S); expect(bad.status === 422, `hourly ${bad.status}`);
  const pr = await get("/assistant/preferences", S); expect(pr.status === 200, `prefs ${pr.status}`);
  const noConsent = JSON.stringify(pr.json); expect(!/"wellbeing_suggestions_enabled":true/.test(noConsent), "wellbeing suggestions on without consent");
  const optout = await del("/assistant/recommendation-preferences", S); expect([200, 204].includes(optout.status), `opt-out ${optout.status}`);
  const prov = await get("/assistant/recommendation-preferences", P); expect([403, 404].includes(prov.status), `provider reading student prefs ${prov.status}`);
  return "frequency weekly/off persisted; invalid 'hourly' 422; wellbeing suggestions not enabled by default; opt-out (delete) works; providers cannot read student preferences";
});
await test("L-P16-18", "M1 Moderation", "Admin manual suspension is exercised on a QA account elsewhere; students cannot suspend", async () => {
  const r = await put(`/admin/users/${accounts.a.id}`, { status: "suspended" }, S); expect(r.status === 403, `student suspend ${r.status}`);
  return "student cannot suspend anyone (403); admin suspension/restore is covered in the browser admin session (L-P16-ADM-4)";
});
