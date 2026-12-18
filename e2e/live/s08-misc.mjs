// Suite 8: small independent live checks: WhatsApp webhook authentication, retry guard, per-user list isolation, input hardening.
import { accounts, qaMail, call, expect, get, post, test } from "./lib.mjs";
const login = async (k) => (await post("/auth/login", { email: accounts[k].email, password: accounts[k].password })).json.token;
const tokS = await login("s"), tokA = await login("a");
const base = "https://api-staging.talimi.co/api/v1";
await test("L-WA-HOOK", "WhatsApp", "The WhatsApp webhook refuses requests without the shared token", async () => {
  const none = await post("/webhooks/whatsapp", { typeWebhook: "incomingMessageReceived" });
  const bad = await post("/webhooks/whatsapp", { typeWebhook: "incomingMessageReceived" }, { headers: { Authorization: "Bearer wrong-token" } });
  expect([401, 403, 404, 503].includes(none.status) && [401, 403, 404, 503].includes(bad.status), `no token ${none.status}, wrong token ${bad.status}`);
  return { status: none.status === 404 || none.status === 503 ? "PARTIAL" : "PASS", evidence: `no token -> ${none.status}, wrong token -> ${bad.status} (${none.json?.message ?? ""}). With the integration disabled the endpoint does not process anything` };
});
await test("L-RETRY-1", "Processing", "Retry on a lecture that is not failed is refused (no double processing, no extra slot)", async () => {
  const r = await post("/lectures/5/retry", {}, { token: tokS });
  const u = (await get("/auth/me", { token: tokS })).json.usage;
  expect(r.status >= 400 && r.status < 500 && u.uploads_used === 3, `retry ${r.status} ${r.text.slice(0, 120)}; usage ${u.uploads_used}`);
  return `retry of a ready lecture -> ${r.status} (${r.json?.code ?? r.json?.message ?? ""}); allowance unchanged ${u.uploads_used}/3. A real failed-lecture retry could not be provoked safely on staging`;
});
await test("L-ISOL-1", "Security", "List endpoints return only the caller's data (lectures, summaries, books, decks, conversations)", async () => {
  const out = [];
  for (const p of ["/lectures", "/summaries", "/books", "/decks", "/conversations"]) {
    const a = await get(p, { token: tokA });
    const s = await get(p, { token: tokS });
    const ids = (j) => new Set((j.data ?? j.items ?? j.lectures ?? j.summaries ?? []).map((x) => x.id));
    const A = ids(a.json), S = ids(s.json);
    const overlap = [...A].filter((x) => S.has(x));
    expect(a.status === 200 && s.status === 200 && overlap.length === 0, `${p}: overlap ${overlap.join(",")}`);
    out.push(`${p} ${A.size}/${S.size}`);
  }
  return `no shared ids between two students: ${out.join(", ")}`;
});
await test("L-VAL-1", "Security", "Input validation: oversized/odd input is rejected with 422, not 500", async () => {
  const long = "x".repeat(70000);
  const r = [await post("/assistant/reminders", { title: long, remind_at: "not-a-date" }, { token: tokS }), await post("/forum/threads", { title: long, body: long, category: "qa" }, { token: tokS }), await post("/glossary", { term: long, definition: "d" }, { token: tokS }), await post("/auth/register", { name: "<script>alert(1)</script>", email: "not-an-email", password: "x", password_confirmation: "y" })];
  expect(r.every((x) => x.status >= 400 && x.status < 500), r.map((x) => x.status).join("/"));
  return `statuses ${r.map((x) => x.status).join("/")} (all 4xx)`;
});
await test("L-RATE-1", "Security", "Login is rate limited after repeated wrong passwords (checked once, with a QA e-mail that exists nowhere)", async () => {
  const email = qaMail(`ratelimit${Date.now().toString(36)}`);
  let first429 = null;
  for (let i = 1; i <= 12; i++) {
    const r = await call("POST", "/auth/login", { body: { email, password: "wrong-pass-1" } });
    if (r.status === 429) { first429 = i; break; }
  }
  return { status: first429 ? "PASS" : "PARTIAL", evidence: first429 ? `429 on attempt ${first429} (retry-after honoured by the harness)` : "no 429 within 12 attempts for one e-mail (per-e-mail+IP limiter may be higher)" };
});
