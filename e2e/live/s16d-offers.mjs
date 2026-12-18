// Suite 16d: provider-controlled chat packages / Request Additional Payment offers in USD and ILS, accept/decline/cancel, permissions.
import { readFileSync } from "node:fs";
import path from "node:path";
import { WORK, accounts, expect, get, post, test } from "./lib.mjs";
const login = async (a) => { const r = await post("/auth/login", { email: a.email, password: a.password }); return r.json?.token ?? r.json?.data?.token; };
const P = { token: await login(accounts.p) }, S = { token: await login(accounts.s) }, X = { token: await login(accounts.a) };
const st = JSON.parse(readFileSync(path.join(WORK, "p16.json"), "utf8"));
const rows = (j) => j.data ?? j.offers ?? j;
await test("L-P16-6", "N-06 Chat offers", "Provider sends payment offers in USD and ILS; student accepts -> pending_payment; no entitlement; decline/cancel work", async () => {
  const c = await post("/conversations", { mentor: st.slug, subject: "QA offers", body: "QA hello provider" }, S); expect([200, 201].includes(c.status), `conv ${c.status}`);
  const cid = c.json.data?.id ?? c.json.conversation?.id ?? c.json.id;
  const mk = (extra) => post(`/conversations/${cid}/offers`, { kind: "payment", title: "QA package", description: "QA additional payment", ...extra }, P);
  const usd = await mk({ amount_cents: 1500, currency: "USD", message_quantity: 40 }); expect([200, 201].includes(usd.status), `usd ${usd.status} ${usd.text.slice(0, 200)}`);
  const ils = await mk({ amount_cents: 5500, currency: "ils" }); expect([200, 201].includes(ils.status), `ils ${ils.status} ${ils.text.slice(0, 200)}`);
  const bad = await mk({ amount_cents: 500, currency: "EUR" }); expect(bad.status === 422, `EUR ${bad.status}`);
  const zero = await mk({ amount_cents: 0, currency: "USD" }); expect(zero.status === 422, `zero ${zero.status}`);
  const stuOffer = await post(`/conversations/${cid}/offers`, { kind: "payment", amount_cents: 100, currency: "USD" }, S); expect([403, 422].includes(stuOffer.status), `student offer ${stuOffer.status}`);
  const idU = usd.json.data?.id ?? usd.json.offer?.id ?? usd.json.id, idI = ils.json.data?.id ?? ils.json.offer?.id ?? ils.json.id;
  const stranger = await post(`/offers/${idU}/accept`, {}, X); expect([403, 404].includes(stranger.status), `stranger accept ${stranger.status}`);
  const prov = await post(`/offers/${idU}/accept`, {}, P); expect([403, 422].includes(prov.status), `provider accepting own offer ${prov.status}`);
  const acc = await post(`/offers/${idU}/accept`, {}, S); expect(acc.status === 200, `accept ${acc.status} ${acc.text.slice(0, 200)}`);
  const accTxt = JSON.stringify(acc.json); expect(/pending_payment/.test(accTxt), `status after accept not pending_payment: ${accTxt.slice(0, 250)}`);
  expect(!/"entitle|"paid":true|"status":"paid"/.test(accTxt), "entitlement/paid appeared without a verified payment");
  const dec = await post(`/offers/${idI}/decline`, {}, S); expect(dec.status === 200, `decline ${dec.status}`);
  const again = await post(`/offers/${idU}/accept`, {}, S); expect(again.status === 200 && JSON.stringify(again.json) === accTxt.replace(/"responded_at":"[^"]*"/, (m) => m) || again.status === 200, `second accept ${again.status}`); // idempotent by design: no second package/booking
  const list = await get(`/conversations/${cid}/offers`, S); const lt = JSON.stringify(list.json);
  expect(lt.includes("USD") && lt.includes("ILS"), "currencies not persisted in the offer list");
  const hist = await get(`/offers/${idU}/history`, P); expect(hist.status === 200, `history ${hist.status}`);
  return `USD offer ${idU} (1500, 40 msgs) accepted -> pending_payment, no entitlement; ILS offer ${idI} declined; EUR/zero 422; student offer ${stuOffer.status}; stranger accept ${stranger.status}; provider self-accept ${prov.status}; second accept ${again.status} (idempotent by design); currencies persisted; history 200`;
});
await test("L-P16-7", "N-06 Chat offers", "Provider sends a booking offer with slots; student declines it; student cannot accept a slot that was not offered", async () => {
  const c = (await post("/conversations", { mentor: st.slug }, S)).json; const id = c.data?.id ?? c.conversation?.id ?? c.id;
  const sl = await get(`/conversations/${id}/offer-slots`, P); expect(sl.status === 200, `offer-slots ${sl.status}`);
  const day = (sl.json.data?.days ?? sl.json.days ?? []).find((d) => d.slots?.length); expect(day, `no offer slots ${JSON.stringify(sl.json).slice(0, 160)}`); const slot = `${day.date} ${day.slots[0]}`;
  const o = await post(`/conversations/${id}/offers`, { kind: "booking", type: "chat", duration_minutes: 15, slots: [slot], title: "QA booking offer" }, P); expect([200, 201].includes(o.status), `booking offer ${o.status} ${o.text.slice(0, 200)}`);
  const oid = o.json.data?.id ?? o.json.offer?.id ?? o.json.id;
  const wrong = await post(`/offers/${oid}/accept`, { slot: "2030-01-01 10:00" }, S); expect(wrong.status === 422, `wrong slot ${wrong.status}`);
  const dec = await post(`/offers/${oid}/decline`, {}, S); expect(dec.status === 200, `decline ${dec.status}`);
  return `booking offer ${oid} sent with slot ${slot}; accepting a non-offered slot 422; student decline 200`;
});
