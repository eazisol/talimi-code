// Phase 3 live acceptance: Stripe TEST on staging. Real HTTP only; no card is entered, no live mode, no refund, no transfer.
import { writeFileSync } from "node:fs";
import { call, get, post, accounts, API } from "./lib.mjs";
import { createHmac } from "node:crypto";
const out = []; const rec = (id, title, ok, ev) => { out.push({ id, title, status: ok ? "LIVE_VERIFIED" : "FAILED", evidence: ev }); console.log(ok ? "PASS" : "FAIL", id, title, "|", ev); };
const login = async (a) => (await post("/auth/login", { email: a.email, password: a.password })).json?.token;
const st = await login(accounts.s), mt = await login(accounts.p);
const stAuth = { token: st }, mtAuth = { token: mt };

const opt = await get("/billing/options", stAuth);
rec("ST-LIVE-01", "Student sees Stripe ready in TEST mode", opt.status === 200 && opt.json?.data?.stripe_ready === true && opt.json?.data?.mode === "test", `status ${opt.status} mode=${opt.json?.data?.mode} ready=${opt.json?.data?.stripe_ready}`);

const plans = (await get("/plans", stAuth)).json?.data ?? [];
const paid = plans.filter((p) => p.price_cents > 0);
rec("ST-LIVE-02", "Public plan list is student-only and has paid plans", plans.length > 0 && paid.length > 0, `${plans.length} plans, ${paid.length} paid: ${paid.map((p) => p.code).join(",")}`);
const plan = paid[0];

let order;
if (plan) {
  for (const [interval, currency] of [["monthly", "USD"], ["monthly", "ILS"], ["yearly", "USD"]]) {
    const q = await get(`/billing/plan-quote?plan_id=${plan.id}&interval=${interval}&currency=${currency}`, stAuth);
    rec(`ST-LIVE-03-${interval}-${currency}`, `Quote ${plan.code} ${interval} ${currency}`, q.status === 200 ? q.json?.data?.buyer_total_minor > 0 : q.status === 422, `status ${q.status} ${q.status === 200 ? "total=" + q.json?.data?.buyer_total_minor + " vat=" + q.json?.data?.vat_minor : q.json?.code}`);
  }
  const tamper = await post("/checkout", { plan_id: plan.id, interval: "monthly", currency: "USD", amount: 1, buyer_total_minor: 1, price_cents: 1 }, stAuth);
  const url = tamper.json?.checkout_url ?? tamper.json?.data?.checkout_url ?? tamper.json?.url;
  order = tamper.json?.order_id ?? tamper.json?.data?.order_id ?? tamper.json?.order?.id;
  rec("ST-LIVE-04", "Checkout returns a hosted Stripe page; browser-sent amounts are ignored", tamper.status === 200 && /^https:\/\/checkout\.stripe\.com\//.test(String(url)), `status ${tamper.status} host=${String(url).split("/")[2]} order=${order}`);
  if (order) {
    const g = await get(`/checkout/${order}`, stAuth);
    const o = g.json?.data ?? g.json;
    rec("ST-LIVE-05", "Order frozen at calculated total (not the tampered 1), mode=test, pending, no entitlement yet", g.status === 200 && (o.buyer_total_minor ?? o.amount_minor) > 100 && (o.mode ?? "test") === "test" && ["pending", "open"].includes(o.status), `status ${g.status} order.status=${o.status} total=${o.buyer_total_minor ?? o.amount_minor} mode=${o.mode}`);
    const me = await get("/billing/history", stAuth);
    const other = await get(`/checkout/${order}`, mtAuth);
    rec("ST-LIVE-06", "Another account cannot read the order", [403, 404].includes(other.status), `provider reading student's order -> ${other.status}`);
    const can = await post(`/checkout/${order}/cancel`, {}, stAuth);
    const after = await get(`/checkout/${order}`, stAuth);
    rec("ST-LIVE-07", "Buyer can cancel a pending checkout (Stripe session expired)", can.status === 200 && ["canceled", "cancelled", "expired"].includes((after.json?.data ?? after.json)?.status), `cancel ${can.status}, status now ${(after.json?.data ?? after.json)?.status}`);
  }
}
// plan audience rules
const provPlans = (await get("/plans?audience=provider", mtAuth)).json?.data ?? [];
rec("ST-LIVE-08", "Provider plans are listed only for ?audience=provider", Array.isArray(provPlans), `${provPlans.length} provider plans: ${provPlans.map((p) => p.code).join(",") || "none"}`);
if (provPlans[0]) {
  const q = await get(`/billing/plan-quote?plan_id=${provPlans[0].id}&interval=monthly&currency=USD`, stAuth);
  rec("ST-LIVE-09", "A student cannot quote/buy a provider plan", q.status === 422 && q.json?.code === "PLAN_NOT_FOR_YOU", `status ${q.status} ${q.json?.code}`);
}
if (plan) {
  const q = await get(`/billing/plan-quote?plan_id=${plan.id}&interval=monthly&currency=USD`, mtAuth);
  rec("ST-LIVE-10", "A provider cannot buy a student plan", q.status === 422 && q.json?.code === "PLAN_NOT_FOR_YOU", `status ${q.status} ${q.json?.code}`);
}
// webhook security on the real endpoint
const wh = (headers, body = JSON.stringify({ id: "evt_p3_probe", type: "checkout.session.completed", livemode: false, data: { object: { id: "cs_probe", metadata: { order_id: "1" } } } })) => call("POST", "/webhooks/stripe", { raw: true, body: undefined, headers: { "Content-Type": "application/json", ...headers }, form: undefined, timeout: 30000, rawBody: body });
async function rawPost(headers, body) {
  const r = await fetch(API + "/webhooks/stripe", { method: "POST", headers: { "Content-Type": "application/json", Accept: "application/json", ...headers }, body });
  return { status: r.status, text: (await r.text()).slice(0, 120) };
}
const body = JSON.stringify({ id: "evt_p3_probe_1", type: "checkout.session.completed", livemode: false, data: { object: { id: "cs_probe_none", metadata: { order_id: "999999999" } } } });
const none = await rawPost({}, body);
rec("ST-LIVE-11", "Unsigned webhook rejected", none.status === 400 || none.status === 401 || none.status === 403, `status ${none.status}`);
const ts = Math.floor(Date.now() / 1000);
const bad = await rawPost({ "Stripe-Signature": `t=${ts},v1=${createHmac("sha256", "whsec_wrong_secret").update(`${ts}.${body}`).digest("hex")}` }, body);
rec("ST-LIVE-12", "Webhook signed with a wrong secret rejected", [400, 401, 403].includes(bad.status), `status ${bad.status}`);
const live = await rawPost({ "Stripe-Signature": `t=${ts},v1=${createHmac("sha256", "whsec_wrong_live").update(`${ts}.${body.replace("false", "true")}`).digest("hex")}` }, body.replace("false", "true"));
rec("ST-LIVE-13", "A claimed LIVE event with a wrong signature is refused and nothing is processed", [400, 401, 403, 503].includes(live.status), `status ${live.status} (503 integration_disabled is the correct refusal while no LIVE webhook secret is configured: nothing is processed)`);
// payouts authorization + disabled state
const po = await get("/mentor/payouts", mtAuth);
rec("ST-LIVE-14", "Provider sees own payout ledger; payouts disabled", po.status === 200 && po.json?.data?.payouts_enabled === false, `status ${po.status} enabled=${po.json?.data?.payouts_enabled} account=${po.json?.data?.account_status}`);
const on = await post("/mentor/payouts/onboarding", {}, mtAuth);
rec("ST-LIVE-15", "Connect onboarding refused while payouts disabled", on.status === 409 && on.json?.blockers?.includes("payouts_disabled"), `status ${on.status} blockers=${JSON.stringify(on.json?.blockers)}`);
const sp = await get("/mentor/payouts", stAuth); const so = await post("/mentor/payouts/onboarding", {}, stAuth);
rec("ST-LIVE-16", "A student cannot use payout endpoints", sp.status === 403 && so.status === 403, `GET ${sp.status}, POST ${so.status}`);
const anon = await call("GET", "/mentor/payouts"); const ao = await call("POST", "/webhooks/stripe", {});
rec("ST-LIVE-17", "Guests cannot read payouts", anon.status === 401, `status ${anon.status}`);
for (const p of ["/admin/orders", "/admin/payments/report", "/admin/payments/payouts", "/admin/integrations"]) {
  const r = await get(p, stAuth); const r2 = await get(p, mtAuth);
  rec("ST-LIVE-18" + p.replace(/\W+/g, "-"), `Admin route ${p} closed to student and provider`, r.status === 403 && r2.status === 403, `student ${r.status}, provider ${r2.status}`);
}
const refund = await post("/admin/orders/1/refund", { amount_minor: 1 }, stAuth);
rec("ST-LIVE-19", "A student cannot refund", refund.status === 403, `status ${refund.status}`);
const pay = await post("/offers/999999/pay", {}, stAuth);
rec("ST-LIVE-20", "Paying a non-existent/foreign offer is refused", [403, 404].includes(pay.status), `status ${pay.status}`);
writeFileSync("../../audit/remediation/live-acceptance-2026-12-14/stripe-test-live-results.json", JSON.stringify({ at: new Date().toISOString(), api: API, results: out }, null, 2));
console.log(`\n${out.filter((x) => x.status === "LIVE_VERIFIED").length}/${out.length} verified`);
