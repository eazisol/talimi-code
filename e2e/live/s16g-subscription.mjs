// Suite 16g: subscription cancellation without any real payment (plan granted by the admin on QA student a).
import { accounts, expect, get, post, test } from "./lib.mjs";
const login = async (a) => { const r = await post("/auth/login", { email: a.email, password: a.password }); return r.json?.token ?? r.json?.data?.token; };
const A = { token: await login(accounts.a) }, S = { token: await login(accounts.s) };
await test("L-P16-14", "N-05 Subscription", "Cancel stops future renewal; no refund; persists; idempotent; other student unaffected", async () => {
  const before = await get("/subscription", A); expect(before.status === 200 && before.json?.data, `no active subscription for QA student a: ${JSON.stringify(before.json).slice(0, 200)}`);
  expect(before.json.data.renews === true, `should renew before cancel: ${JSON.stringify(before.json.data)}`);
  const c = await post("/subscription/cancel", {}, A); expect(c.status === 200, `cancel ${c.status} ${c.text.slice(0, 200)}`);
  const d = c.json.data; expect(d.renews === false, `still renews after cancel: ${JSON.stringify(d)}`);
  const re = await get("/subscription", A); expect(re.json.data?.renews === false, `not persisted: ${JSON.stringify(re.json).slice(0, 200)}`);
  const again = await post("/subscription/cancel", {}, A); expect(again.status === 200, `second cancel ${again.status}`);
  const stranger = await post("/subscription/cancel", {}, S); expect(stranger.status === 404, `student without subscription ${stranger.status}`);
  const t = JSON.stringify(d); expect(!/refund/i.test(t) || /no refund|"refund":false/i.test(t), `refund mentioned: ${t}`);
  return `before: renews=true; cancel 200 -> renews=false, persisted on re-read, second cancel 200 (idempotent); other student 404; response ${t.slice(0, 240)}`;
});
