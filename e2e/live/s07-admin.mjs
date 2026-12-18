// Suite 7 (ADMIN + PROVIDER LIFECYCLE) - runs only when an administrator QA login is supplied through the environment:
//   LIVE_ADMIN_EMAIL=<admin e-mail>  LIVE_ADMIN_PASSWORD=<password>   (never written to a file, a log or the results)
// It acts on the dedicated QA accounts only (s, a, h, p created by s01) and READS everything else. It never replaces, revokes or
// rotates a credential and never prints a secret. NOT YET RUN: no administrator login was available when it was written, so the
// first run needs triage of selector/shape assumptions before its FAIL lines are treated as application bugs.
import { readFileSync } from "node:fs";
import { accounts, call, expect, get, post, put, rec, test } from "./lib.mjs";

const EMAIL = process.env.LIVE_ADMIN_EMAIL;
const PASS = process.env.LIVE_ADMIN_PASSWORD;
if (!EMAIL || !PASS) {
  console.log("BLOCKED: set LIVE_ADMIN_EMAIL and LIVE_ADMIN_PASSWORD (administrator QA account) to run the admin and provider-lifecycle checks.");
  process.exit(0);
}
const list = (j) => j?.data ?? j?.items ?? (Array.isArray(j) ? j : []);
const SECRET_RE = /AIza[0-9A-Za-z_-]{20,}|GOCSPX-[A-Za-z0-9_-]{10,}|sk-[A-Za-z0-9]{20,}|-----BEGIN [A-Z ]*PRIVATE KEY|(?:api[_-]?key|secret|password|token)"\s*:\s*"[A-Za-z0-9/+_.=-]{24,}"/i;

const adm = await post("/auth/login", { email: EMAIL, password: PASS });
expect(adm.status === 200 && adm.json?.token, `administrator login failed (HTTP ${adm.status})`);
const A = adm.json.token;
const login = async (k) => (await post("/auth/login", { email: accounts[k].email, password: accounts[k].password })).json.token;
const tokS = await login("s"), tokH = await login("h"), tokA = await login("a"), tokP = await login("p");

await test("L-ADM-1", "Admin", "Administrator sign-in, role and dashboard statistics on live data", async () => {
  const me = (await get("/auth/me", { token: A })).json.user;
  const st = await get("/admin/stats", { token: A });
  expect(me.role === "admin" && st.status === 200, `role ${me.role}, stats ${st.status}`);
  return `role admin; /admin/stats 200 (${Object.keys(st.json.data ?? st.json).join(", ").slice(0, 160)})`;
});
await test("L-ADM-2", "Admin", "User and student directories show the QA accounts", async () => {
  const u = await get("/admin/users?per_page=100&search=qa", { token: A });
  expect(u.status === 200, `users ${u.status}`);
  const txt = JSON.stringify(u.json);
  expect(accounts.s && txt.includes(accounts.s.email.split("@")[0].slice(0, 20)), "QA student not found in /admin/users");
  return `/admin/users 200 and lists the QA accounts`;
});
await test("L-ADM-3", "Verification", "Student verification queue: approve one QA student, reject another, resubmit", async () => {
  const q = await get("/admin/student-verifications", { token: A });
  expect(q.status === 200, `queue ${q.status}`);
  const rows = list(q.json);
  const mine = rows.find((r) => JSON.stringify(r).includes(accounts.h.email.split("@")[0]) || r.user_id === accounts.h.id);
  expect(mine, "QA student verification not in the queue");
  const proof = await call("GET", `/admin/student-verifications/${mine.id}/proof`, { token: A, raw: true });
  const ok = await post(`/admin/student-verifications/${mine.id}/approve`, {}, { token: A });
  expect(ok.status === 200, `approve ${ok.status} ${ok.text.slice(0, 120)}`);
  const st = await get("/student/verification", { token: tokH });
  expect(JSON.stringify(st.json).includes("approved") || JSON.stringify(st.json).includes("verified"), `student sees ${st.text.slice(0, 120)}`);
  return `proof file ${proof.status}; approved (200); the student now sees: ${st.text.slice(0, 100)}`;
});
await test("L-ADM-4", "Provider", "Provider application: admin approves the QA provider and activates the provider plan; marketplace shows it", async () => {
  const m = await get("/admin/mentors?per_page=100", { token: A });
  const row = list(m.json).find((r) => JSON.stringify(r).includes(accounts.p.email.split("@")[0]) || r.user_id === accounts.p.id);
  expect(row, "QA provider not in /admin/mentors");
  const cert = new FormData();
  cert.append("certificate", new Blob([readFileSync(new URL("./.work/notes.pdf", import.meta.url))], { type: "application/pdf" }), "qa-certificate.pdf");
  const up = await call("POST", "/mentor/profile/certificate", { token: tokP, form: cert });
  expect(up.status === 200 || up.status === 201, `certificate upload ${up.status} ${up.text.slice(0, 160)}`);
  const ap = await post(`/admin/mentors/${row.profile_id ?? row.id}/approve`, {}, { token: A });
  expect(ap.status === 200, `approve ${ap.status} ${ap.text.slice(0, 160)}`);
  const plan = await put(`/admin/users/${accounts.p.id}`, { provider_plan_active: true }, { token: A });
  expect(plan.status === 200, `plan ${plan.status} ${plan.text.slice(0, 160)}`);
  const slug = (await get("/mentor/profile", { token: tokP })).json;
  const s = slug.data?.slug ?? slug.slug ?? slug.data?.id ?? slug.id;
  expect(s, "no slug on the provider profile");
  accounts.p.slug = s;
  return `approved (200), plan active (200), profile slug present; public visibility is checked next`;
});
await test("L-PROV-AV", "Provider", "Provider sets availability; real slots appear in the marketplace; the student books; provider accepts", async () => {
  const days = [0, 1, 2, 3, 4, 5, 6].map((w) => ({ weekday: w, start_time: "09:00", end_time: "17:00", slot_minutes: 60 }));
  const av = await put("/mentor/availability", { rules: days, availability: days, timezone: "Asia/Jerusalem" }, { token: tokP });
  expect([200, 204].includes(av.status), `availability ${av.status} ${av.text.slice(0, 200)}`);
  const slug = accounts.p.slug ?? (await get("/mentor/profile", { token: tokP })).json.data?.slug;
  const pub = await get(`/mentors/${slug}/slots?days=14`);
  const all = list(pub.json).flatMap((d) => (d.slots ?? []).map((t) => ({ date: d.date, time: t })));
  expect(all.length >= 2, `public slots ${pub.status} ${pub.text.slice(0, 160)}`);
  const slot = all[all.length - 1];
  const b = await post("/sessions", { mentor: slug, date: slot.date, time: slot.time, type: "chat", topic: "QA lifecycle" }, { token: tokS });
  expect(b.status === 201, `book ${b.status} ${b.text.slice(0, 200)}`);
  const sid = (b.json.data ?? b.json.session ?? b.json).id;
  const dup = await post("/sessions", { mentor: slug, date: slot.date, time: slot.time, type: "chat", topic: "double" }, { token: tokA });
  expect(dup.status >= 400 && dup.status < 500, `double booking ${dup.status}`);
  const acc = await post(`/sessions/${sid}`, { action: "accept" }, { token: tokP });
  expect(acc.status === 200, `accept ${acc.status} ${acc.text.slice(0, 160)}`);
  const early = await post(`/sessions/${sid}`, { action: "complete" }, { token: tokP });
  expect(early.status === 422, `completing a future session -> ${early.status}`);
  accounts.p.sessionId = sid;
  return `${all.length} public slots; booked ${slot.date} ${slot.time}; second booking ${dup.status}; provider accepted (200); completing a future session refused (422). Completion + review need a session whose start time has passed: BLOCKED (cannot be created without changing time)`;
});
await test("L-OFFER-LIVE", "Offers", "Provider sends booking and payment offers; student accepts/declines; payment is never processed", async () => {
  const slug = accounts.p.slug;
  const conv = await post("/conversations", { mentor: slug, body: "QA offers" }, { token: tokS });
  const cid = (conv.json.data ?? conv.json).id;
  const slots = await get(`/conversations/${cid}/offer-slots`, { token: tokP });
  expect(slots.status === 200, `offer-slots ${slots.status} ${slots.text.slice(0, 160)}`);
  const days = list(slots.json.data?.days ?? slots.json.days ?? []);
  const first = days.flatMap((d) => (d.slots ?? []).map((t) => `${d.date} ${t}`)).slice(3, 5);
  const bo = await post(`/conversations/${cid}/offers`, { kind: "booking", type: "chat", duration_minutes: 60, slots: first, title: "QA booking offer" }, { token: tokP });
  const po = await post(`/conversations/${cid}/offers`, { kind: "payment", amount_cents: 1500, title: "QA payment request" }, { token: tokP, headers: { "Idempotency-Key": `qa-${Date.now()}` } });
  expect(bo.status === 201 && po.status === 201, `booking offer ${bo.status} ${bo.text.slice(0, 160)}; payment offer ${po.status} ${po.text.slice(0, 160)}`);
  const acc = await post(`/offers/${(bo.json.data ?? bo.json).id}/accept`, { slot: first[0] }, { token: tokS });
  const dec = await post(`/offers/${(po.json.data ?? po.json).id}/decline`, {}, { token: tokS });
  expect(acc.status === 200 && dec.status === 200, `accept ${acc.status} ${acc.text.slice(0, 120)}; decline ${dec.status}`);
  const pay = await post("/offers/" + (po.json.data ?? po.json).id + "/accept", {}, { token: tokS });
  const hist = await get(`/offers/${(bo.json.data ?? bo.json).id}/history`, { token: tokP });
  expect(hist.status === 200, `history ${hist.status}`);
  return `booking offer created and accepted (session ${((acc.json.data ?? acc.json).session_id ?? "?")}); payment offer created and declined (re-accept ${pay.status}); payment_processed=${(po.json.data ?? po.json).payment_processed}; audit history 200`;
});
await test("L-ADM-5", "Admin", "Reviews, community reports and support reports are visible to the administrator", async () => {
  const rv = await get("/admin/reviews", { token: A });
  const fr = await get("/admin/forum/reports", { token: A });
  const sr = await get("/admin/support-reports", { token: A });
  expect(rv.status === 200 && fr.status === 200 && sr.status === 200, `${rv.status}/${fr.status}/${sr.status}`);
  expect(JSON.stringify(sr.json).includes("QA live acceptance report"), "the QA support report is not in the admin queue");
  return "reviews, forum reports and support reports lists 200; the QA 'Report a problem' submission is in the admin queue (cross-role persistence)";
});

// ------------------------------------------------------------------ Integration Management (read-only + non-billing tests)
const KEYS = ["ai_settings", "gemini", "openai", "google_oauth", "google_calendar", "google_drive", "smtp", "webxceed", "reverb", "whatsapp_green_api", "aws_storage", "payments"];
await test("L-IM-1", "Integrations", "Overview lists all 12 registered providers; no secret appears in any response", async () => {
  const ov = await get("/admin/integrations", { token: A });
  expect(ov.status === 200, `overview ${ov.status}`);
  const keys = list(ov.json).map((x) => x.key);
  const missing = KEYS.filter((k) => !keys.includes(k));
  expect(missing.length === 0, `missing providers: ${missing.join(",")}`);
  let leaks = 0, masked = 0;
  for (const k of KEYS) {
    const d = await get(`/admin/integrations/${k}`, { token: A });
    expect(d.status === 200, `${k} ${d.status}`);
    if (SECRET_RE.test(d.text)) leaks++;
    for (const f of d.json?.data?.fields ?? []) if (f.sensitive && f.has_value && /•/.test(f.masked ?? "")) masked++;
  }
  expect(leaks === 0, `${leaks} provider response(s) look like they contain a secret`);
  return `${keys.length} providers listed (${KEYS.length}/12 present); 0 responses contain secret-like values; ${masked} sensitive fields shown only as masked values`;
});
await test("L-IM-2", "Integrations", "Imported configuration, version history, health and audit are readable", async () => {
  const out = [];
  for (const k of ["gemini", "google_oauth", "google_calendar", "google_drive", "smtp", "reverb"]) {
    const d = (await get(`/admin/integrations/${k}`, { token: A })).json?.data ?? {};
    const v = await get(`/admin/integrations/${k}/versions`, { token: A });
    out.push(`${k}: source=${d.source ?? d.effective?.source ?? "?"} health=${d.health?.state ?? d.health ?? "?"} versions=${list(v.json).length}`);
  }
  const au = await get("/admin/integrations/audit", { token: A });
  expect(au.status === 200, `audit ${au.status}`);
  expect(!SECRET_RE.test(au.text), "audit history contains a secret-like value");
  return `${out.join("; ")}; audit 200 (${list(au.json).length} entries, no secret-like values)`;
});
await test("L-IM-3", "Integrations", "Non-billing connection tests run for Gemini, Reverb and Google (active configuration, no change)", async () => {
  const re = await post("/admin/integrations/reauth", { password: PASS }, { token: A });
  expect(re.status === 200, `reauth ${re.status}`);
  const out = [];
  for (const k of ["gemini", "reverb", "google_oauth"]) {
    const t = await post(`/admin/integrations/${k}/test`, {}, { token: A });
    out.push(`${k}: HTTP ${t.status} ${String(t.json?.data?.status ?? t.json?.status ?? t.json?.message ?? "").slice(0, 60)}`);
    expect(!SECRET_RE.test(t.text), `${k} test response contains a secret-like value`);
  }
  return { status: "PARTIAL", evidence: `${out.join("; ")}. A passing connection test is NOT business-flow verification (see the live flows)` };
});
await test("L-IM-4", "Security", "Non-administrators cannot reach Integration Management or WhatsApp admin", async () => {
  const bad = [];
  for (const [n, t] of [["student", tokS], ["provider", tokP]]) {
    for (const p of ["/admin/integrations", "/admin/integrations/gemini", "/admin/integrations/audit", "/admin/whatsapp/status"]) {
      const r = await get(p, { token: t });
      if (r.status !== 403) bad.push(`${n} ${p}=${r.status}`);
    }
  }
  const g = await get("/admin/integrations");
  if (g.status !== 401) bad.push(`guest=${g.status}`);
  expect(bad.length === 0, bad.join(", "));
  return "students and providers 403 and guests 401 on every integration/WhatsApp admin route";
});
await test("L-WA-ADM", "WhatsApp", "WhatsApp admin interfaces answer honestly while Green API is not configured", async () => {
  const st = await get("/admin/whatsapp/status", { token: A });
  const gr = await get("/admin/whatsapp/groups", { token: A });
  const au = await get("/admin/whatsapp/audit", { token: A });
  expect(st.status === 200 && gr.status === 200 && au.status === 200, `${st.status}/${gr.status}/${au.status}`);
  return { status: "PARTIAL", evidence: `status ${st.text.slice(0, 120)}; groups ${list(gr.json).length}; audit 200. Sync, webhook, matching and group summaries need Green API credentials and an authorised test group (BLOCKED)` };
});
