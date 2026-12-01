// Suite 4: planner/reminders/exams/goals/progress, notifications, community, mentors directory, direct messaging, booking,
// provider/admin permissions, WhatsApp / Drive / Google / payments honesty. QA accounts + the staging "Client Test Provider"
// (read, message, one booking that is cancelled again). Nothing of the client's is edited or deleted.
import { accounts, call, del, expect, get, post, put, rec, sleep, test } from "./lib.mjs";

const login = async (k) => (await post("/auth/login", { email: accounts[k].email, password: accounts[k].password })).json.token;
const tokS = await login("s"), tokA = await login("a"), tokH = await login("h"), tokP = await login("p");
const list = (j) => j?.data ?? j?.items ?? j?.threads ?? (Array.isArray(j) ? j : []);

// ------------------------------------------------------------------ the unauthenticated-route check, corrected
await test("L-INFRA-4", "Security", "Unauthenticated access to protected API routes is refused (401), never 500", async () => {
  const paths = ["/auth/me", "/lectures", "/summaries", "/conversations", "/sessions", "/profile/export", "/drive/status", "/student/whatsapp/groups", "/admin/stats", "/admin/integrations", "/admin/whatsapp/status", "/mentor/profile", "/assistant/reminders"];
  const bad = [];
  for (const p of paths) {
    const r = await get(p);
    if (r.status !== 401) bad.push(`${p}=${r.status}`);
  }
  const off = await post("/offers/1/accept", {});
  if (off.status !== 401) bad.push(`/offers/1/accept=${off.status}`);
  expect(bad.length === 0, bad.join(", "));
  return `${paths.length + 1} protected routes answered 401`;
});

// ------------------------------------------------------------------ planner / reminders / exams / goals / progress
const inDays = (d) => new Date(Date.now() + d * 86400000).toISOString();
const ids = {};
await test("L-PLAN-REM", "Planner", "Reminder: create, edit, snooze, list and delete (stored per student)", async () => {
  const c = await post("/assistant/reminders", { title: "QA reminder", remind_at: inDays(2), description: "live acceptance" }, { token: tokS });
  expect([200, 201].includes(c.status), `create ${c.status} ${c.text.slice(0, 200)}`);
  const r = c.json.reminder ?? c.json.data ?? c.json;
  ids.rem = r.id;
  const u = await put(`/assistant/reminders/${r.id}`, { title: "QA reminder edited", remind_at: inDays(3), description: "edited" }, { token: tokS });
  expect(u.status === 200, `edit ${u.status} ${u.text.slice(0, 200)}`);
  const l = await get("/assistant/reminders", { token: tokS });
  expect(JSON.stringify(l.json).includes("QA reminder edited"), "edited title not in list");
  const other = await get(`/assistant/reminders/${r.id}`, { token: tokA });
  expect([403, 404].includes(other.status), `other student read ${other.status}`);
  const d = await del(`/assistant/reminders/${r.id}`, { token: tokS });
  expect([200, 204].includes(d.status), `delete ${d.status}`);
  return `created ${r.id}, edited, listed, hidden from another student (${other.status}), deleted`;
});
await test("L-PLAN-EXAM", "Planner", "Exam: create with date, list, update, delete", async () => {
  const c = await post("/assistant/exams", { title: "QA midterm", exam_date: inDays(10).slice(0, 10), subject: "Biology" }, { token: tokS });
  expect([200, 201].includes(c.status), `create ${c.status} ${c.text.slice(0, 220)}`);
  const e = c.json.exam ?? c.json.data ?? c.json;
  const u = await put(`/assistant/exams/${e.id}`, { title: "QA midterm edited", exam_date: inDays(11).slice(0, 10), subject: "Biology" }, { token: tokS });
  expect(u.status === 200, `update ${u.status} ${u.text.slice(0, 200)}`);
  const d = await del(`/assistant/exams/${e.id}`, { token: tokS });
  expect([200, 204].includes(d.status), `delete ${d.status}`);
  return `exam ${e.id} created/updated/deleted`;
});
await test("L-PLAN-GOAL", "Planner", "Weekly goal, assignment and milestone endpoints work", async () => {
  const g = await post("/assistant/goals", { title: "QA goal", target: 3, unit: "lectures", due_date: inDays(5).slice(0, 10) }, { token: tokS });
  const a = await post("/assistant/assignments", { title: "QA assignment", due_at: inDays(4), course: "QA" }, { token: tokS });
  const m = await post("/assistant/milestones", { title: "QA milestone", date: inDays(6).slice(0, 10) }, { token: tokS });
  const bad = [["goal", g], ["assignment", a], ["milestone", m]].filter(([, r]) => ![200, 201].includes(r.status)).map(([n, r]) => `${n} ${r.status} ${r.text.slice(0, 120)}`);
  expect(bad.length === 0, bad.join("; "));
  const prog = await get("/assistant/progress", { token: tokS });
  expect(prog.status === 200, `progress ${prog.status}`);
  return `goal/assignment/milestone created; /assistant/progress 200: ${prog.text.slice(0, 140)}`;
});
await test("L-PLAN-CAL", "Calendar", "Calendar items include planner entries; Google Calendar is honestly 'not connected'", async () => {
  const items = await get("/calendar/items", { token: tokS });
  const st = await get("/calendar/status", { token: tokS });
  expect(items.status === 200 && st.status === 200, `items ${items.status}, status ${st.status}`);
  expect(st.json.connected === false || st.json.data?.connected === false, `status ${st.text.slice(0, 120)}`);
  return `calendar items 200 (${items.text.length} bytes); status: ${st.text.slice(0, 100)}`;
});
await test("L-NOTIF", "Notifications", "Notifications list, unread count and mark-all-read", async () => {
  const l = await get("/notifications", { token: tokS });
  const c = await get("/notifications/unread-count", { token: tokS });
  const r = await post("/notifications/read-all", {}, { token: tokS });
  expect(l.status === 200 && c.status === 200 && r.status === 200, `${l.status}/${c.status}/${r.status}`);
  return `list 200, unread-count ${c.text.slice(0, 40)}, read-all 200`;
});
await test("L-STUDY-STATS", "Study", "Study stats and due cards endpoints respond for a new student", async () => {
  const a = await get("/study/stats", { token: tokS });
  const b = await get("/study/due", { token: tokS });
  expect(a.status === 200, `stats ${a.status}`);
  return { status: b.status === 200 ? "PASS" : "FAIL", evidence: `/study/stats ${a.status}; /study/due ${b.status} (${b.text.slice(0, 120)}) - the release notes list /study/due as an intermittent 500 (known open item)` };
});

// ------------------------------------------------------------------ community
await test("L-COMM-1", "Community", "Forum: post a thread, reply, react, report; another student sees it per moderation rules", async () => {
  const t = await post("/forum/threads", { title: "QA live thread", body: "Live acceptance test thread", category: "qa" }, { token: tokS });
  expect([200, 201].includes(t.status), `thread ${t.status} ${t.text.slice(0, 220)}`);
  const th = t.json.thread ?? t.json.data ?? t.json;
  const rep = await post(`/forum/threads/${th.id}/replies`, { body: "QA reply" }, { token: tokS });
  const rea = await post(`/forum/threads/${th.id}/reactions`, { type: "like" }, { token: tokA });
  const rpt = await post("/forum/reports", { target_type: "thread", target_id: th.id, reason: "spam", details: "QA report" }, { token: tokA });
  const seen = await get(`/forum/threads/${th.id}`, { token: tokA });
  const del403 = await del(`/forum/threads/${th.id}`, { token: tokA });
  expect(del403.status === 403 || del403.status === 404, `foreign delete ${del403.status}`);
  const bad = [["reply", rep], ["reaction", rea], ["report", rpt]].filter(([, r]) => ![200, 201].includes(r.status)).map(([n, r]) => `${n} ${r.status} ${r.text.slice(0, 120)}`);
  expect(bad.length === 0, bad.join("; "));
  ids.thread = th.id;
  return `thread ${th.id}: reply/reaction/report accepted; another student GET ${seen.status} (moderation status ${th.status ?? "?"}); foreign delete refused (${del403.status})`;
});

// ------------------------------------------------------------------ mentors directory, messaging, booking
const slug = "client-test-provider";
await test("L-MENT-1", "Providers", "Public provider directory, filters, profile and reviews endpoints", async () => {
  const d = await get("/mentors");
  const f = await get("/mentors/filters");
  const p = await get(`/mentors/${slug}`);
  const r = await get(`/mentors/${slug}/reviews`);
  expect(d.status === 200 && f.status === 200 && p.status === 200 && r.status === 200, `${d.status}/${f.status}/${p.status}/${r.status}`);
  const n = list(d.json).length;
  return `directory ${n} provider(s); filters, profile and reviews 200`;
});
await test("L-MENT-2", "Providers", "Hidden / unknown providers are not reachable", async () => {
  const r = await get("/mentors/does-not-exist-qa");
  const m = await post("/conversations", { mentor: "does-not-exist-qa", body: "hi" }, { token: tokS });
  expect(r.status === 404 && m.status === 404, `profile ${r.status}, message ${m.status}`);
  return "unknown provider: profile 404 and message 404";
});
let convId;
await test("L-MSG-1", "Messaging", "A student can message an eligible provider directly (no booking needed); message persists", async () => {
  const r = await post("/conversations", { mentor: slug, body: "QA live acceptance: hello from a new student (2026-11-27). Please ignore." }, { token: tokS });
  expect(r.status === 201, `HTTP ${r.status} ${r.text.slice(0, 250)}`);
  convId = (r.json.data ?? r.json).id;
  const g = await get(`/conversations/${convId}`, { token: tokS });
  expect(g.status === 200 && JSON.stringify(g.json).includes("QA live acceptance"), `get ${g.status}`);
  const poll = await get(`/conversations/${convId}/poll?after_id=0&timeout=0`, { token: tokS });
  expect(poll.status === 200, `poll ${poll.status}`);
  return `conversation ${convId} created; thread GET and long-poll 200 (browser WebSocket proxy is a known gap, polling is the fallback)`;
});
await test("L-MSG-2", "Security", "Messaging policy: no student-to-student threads, strangers cannot read or write, providers cannot cold-message", async () => {
  const stu = await post("/conversations", { user_id: accounts.h.id, body: "hi" }, { token: tokS });
  const read = await get(`/conversations/${convId}`, { token: tokA });
  const write = await post(`/conversations/${convId}/messages`, { body: "intruder" }, { token: tokA });
  const cold = await post("/conversations", { user_id: accounts.s.id, body: "cold" }, { token: tokP });
  expect(stu.status >= 400 && [403, 404].includes(read.status) && [403, 404].includes(write.status) && cold.status >= 400, `student->student ${stu.status}, read ${read.status}, write ${write.status}, provider cold ${cold.status}`);
  return `student->student ${stu.status}; stranger read ${read.status}/write ${write.status}; unapproved provider cold-message ${cold.status}`;
});
await test("L-OFFER-1", "Offers", "A student cannot create booking/payment offers; offers list works for participants only", async () => {
  const make = await post(`/conversations/${convId}/offers`, { kind: "payment", amount_cents: 1000 }, { token: tokS });
  const slots = await get(`/conversations/${convId}/offer-slots`, { token: tokS });
  const list1 = await get(`/conversations/${convId}/offers`, { token: tokS });
  const list2 = await get(`/conversations/${convId}/offers`, { token: tokA });
  expect(make.status === 403 && slots.status === 403 && list1.status === 200 && [403, 404].includes(list2.status), `create ${make.status}, slots ${slots.status}, own list ${list1.status}, stranger list ${list2.status}`);
  return "student create 403, offer-slots 403, own list 200, stranger 403/404";
});
rec("L-OFFER-2", "Offers", "Provider sends Request Booking / Request Payment cards; student accepts or declines", "BLOCKED",
  "Needs a PROVIDER login. The staging 'Client Test Provider' credentials were not supplied, and a self-registered provider cannot become eligible without an administrator approval and an active provider plan (payments are disabled). No offer could be created, so accept/decline/expiry and the never-paid rule were not exercised live (they pass in the local suites: ChatOffersTest 11, cd-messaging-offers 10).");

let sessionId;
await test("L-BOOK-1", "Booking", "Slots are real; a student books a slot; the same slot cannot be booked twice; cancel works", async () => {
  const sl = await get(`/mentors/${slug}/slots?days=14`);
  expect(sl.status === 200, `slots ${sl.status}`);
  const days = list(sl.json);
  const all = days.flatMap((d) => (d.slots ?? []).map((t) => ({ date: d.date, time: t })));
  expect(all.length >= 2, `no bookable slots (${JSON.stringify(sl.json).slice(0, 160)})`);
  const slot = all[all.length - 1]; // far in the future: least likely to matter to anyone
  const b = await post("/sessions", { mentor: slug, date: slot.date, time: slot.time, type: "chat", topic: "QA live acceptance - cancelled right away" }, { token: tokS });
  expect(b.status === 201, `book ${b.status} ${b.text.slice(0, 250)}`);
  sessionId = (b.json.data ?? b.json.session ?? b.json).id;
  const again = await post("/sessions", { mentor: slug, date: slot.date, time: slot.time, type: "chat", topic: "double" }, { token: tokA });
  expect(again.status >= 400 && again.status < 500, `second booking of the same slot -> ${again.status}`);
  const bad = await post("/sessions", { mentor: slug, date: "2020-01-01", time: "10:00", type: "chat", topic: "past" }, { token: tokS });
  expect(bad.status === 422, `past slot -> ${bad.status}`);
  const c = await post(`/sessions/${sessionId}`, { action: "cancel" }, { token: tokS });
  expect(c.status === 200, `cancel ${c.status} ${c.text.slice(0, 160)}`);
  return `booked ${slot.date} ${slot.time} (session ${sessionId}); second booking of the same slot ${again.status}; past slot 422; cancelled by the student (200)`;
});
await test("L-BOOK-2", "Booking", "A student cannot accept or complete a session (provider-only actions)", async () => {
  const b = await post("/sessions", { mentor: slug, date: (await get(`/mentors/${slug}/slots?days=14`)).json.data.at(-1).date, time: (await get(`/mentors/${slug}/slots?days=14`)).json.data.at(-1).slots.at(-1), type: "chat", topic: "QA permission check" }, { token: tokS });
  const sid = (b.json.data ?? b.json.session ?? b.json).id;
  const acc = await post(`/sessions/${sid}`, { action: "accept" }, { token: tokS });
  const com = await post(`/sessions/${sid}`, { action: "complete" }, { token: tokS });
  await post(`/sessions/${sid}`, { action: "cancel" }, { token: tokS });
  expect(acc.status >= 400 && com.status >= 400, `accept ${acc.status}, complete ${com.status}`);
  return `student accept ${acc.status}, complete ${com.status} (refused); the session was cancelled again`;
});
rec("L-BOOK-3", "Booking", "Booking completion, reviews, ratings, earnings", "BLOCKED",
  "A session can only be accepted and completed by the provider (login not available) and a review needs a completed session. Not exercised live. Local evidence: flow-session-messaging, b5-mentor-sessions, SessionB4Test.");
await test("L-REV-1", "Reviews", "Review endpoint refuses a student without a completed session", async () => {
  const r = await post(`/sessions/${sessionId}/review`, { rating: 5, comment: "should not be allowed" }, { token: tokS });
  expect(r.status >= 400 && r.status < 500, `HTTP ${r.status} ${r.text.slice(0, 160)}`);
  return `review on a cancelled session -> ${r.status} (${r.json?.code ?? r.json?.message ?? ""})`;
});

// ------------------------------------------------------------------ provider application (account p) and permissions
await test("L-PROV-1", "Provider", "New provider account: application/profile saved but not public until an administrator approves", async () => {
  const me = await get("/mentor/profile", { token: tokP });
  expect(me.status === 200, `GET mentor/profile ${me.status} ${me.text.slice(0, 160)}`);
  const up = await put("/mentor/profile", { profession: "QA Tutor", field: "Testing", bio: "QA live acceptance provider (unapproved)", timezone: "Asia/Jerusalem", chat_price_cents: 1000, zoom_price_cents: 2000 }, { token: tokP });
  const dir = await get("/mentors");
  expect([200, 204].includes(up.status), `update ${up.status} ${up.text.slice(0, 200)}`);
  expect(!JSON.stringify(dir.json).includes("QA Tutor"), "unapproved provider is listed publicly");
  const book = await post("/sessions", { mentor: me.json.data?.slug ?? me.json.slug ?? "qa", date: "2030-01-07", time: "10:00", type: "chat", topic: "x" }, { token: tokS });
  return `profile saved (${up.status}); not listed in the public directory; booking attempt ${book.status}. Approval needs an administrator (not available): BLOCKED beyond this`;
});
await test("L-PERM-1", "Security", "Role isolation: students cannot use provider or admin APIs; providers cannot use student-only APIs", async () => {
  const checks = [
    ["student->/mentor/profile", get("/mentor/profile", { token: tokS })],
    ["student->/mentor/earnings", get("/mentor/earnings", { token: tokS })],
    ["student->/admin/stats", get("/admin/stats", { token: tokS })],
    ["student->/admin/users", get("/admin/users", { token: tokS })],
    ["student->/admin/integrations", get("/admin/integrations", { token: tokS })],
    ["student->/admin/whatsapp/status", get("/admin/whatsapp/status", { token: tokS })],
    ["provider->/admin/stats", get("/admin/stats", { token: tokP })],
    ["provider->/lectures", get("/lectures", { token: tokP })],
  ];
  const out = [];
  for (const [n, p] of checks) out.push([n, (await p).status]);
  const bad = out.filter(([, s]) => s !== 403);
  expect(bad.length === 0, bad.map(([n, s]) => `${n}=${s}`).join(", "));
  return out.map(([n, s]) => `${n}=${s}`).join("; ");
});
rec("L-ADMIN-1", "Admin", "Admin modules (users, moderation, mentors approval, reviews, forum, stats, Integration Management UI and permissions, WhatsApp admin)", "BLOCKED",
  "No administrator QA credentials were available, and none may be created through the public sign-up. Only the negative side was verified live: every /admin/* route answers 401 to guests and 403 to students/providers (L-INFRA-4, L-PERM-1). Local evidence: B11AuthorizationMatrixTest, IntegrationManagementTest, admin-integrations.spec (9), b5-admin-* specs.");

// ------------------------------------------------------------------ WhatsApp / Drive / Google / payments honesty
await test("L-WA-1", "WhatsApp", "Student WhatsApp interfaces are honest while Green API is not configured", async () => {
  const g = await get("/student/whatsapp/groups", { token: tokS });
  const p = await get("/student/whatsapp/phone", { token: tokS });
  const v = await post("/student/whatsapp/phone/verify", {}, { token: tokS });
  const c = await post("/student/whatsapp/phone/confirm", { code: "12345" }, { token: tokS });
  expect(g.status === 200 && p.status === 200, `groups ${g.status}, phone ${p.status}`);
  expect(v.status === 422 && v.json?.code === "PHONE_INVALID", `verify without a phone -> ${v.status} ${v.text.slice(0, 160)}`);
  expect(c.status === 422, `malformed code -> ${c.status}`);
  return { status: "PARTIAL", evidence: `groups 200 (${g.text.slice(0, 80)}), phone status 200, verify without a phone 422 PHONE_INVALID, malformed code 422. No real WhatsApp code was sent (no phone was set: Green API credentials are pending), so verification and automatic matching are BLOCKED` };
});
await test("L-DRIVE-1", "Drive", "Drive import refuses cleanly when Google is not connected; consent URL is generated", async () => {
  const st = await get("/drive/status", { token: tokS });
  const fl = await get("/drive/files", { token: tokS });
  const im = await post("/drive/import", { file_id: "qa-file" }, { token: tokS });
  const url = await post("/auth/google/drive-url", {}, { token: tokS });
  expect(st.status === 200 && st.json.connected === false, `status ${st.status} ${st.text.slice(0, 120)}`);
  expect([409, 401, 403].includes(fl.status), `files ${fl.status}`);
  expect(im.status === 409 && im.json?.code === "GOOGLE_DRIVE_NOT_CONNECTED", `import ${im.status} ${im.text.slice(0, 160)}`);
  expect(url.status === 200 && /accounts\.google\.com/.test(url.text) && /drive/.test(url.text), `drive-url ${url.status}`);
  return { status: "PARTIAL", evidence: `not connected: status false, files ${fl.status}, import 409 GOOGLE_DRIVE_NOT_CONNECTED; consent URL points to accounts.google.com with the Drive scope. The consent itself, listing and importing a real Drive file need the account holder of the authorised test account (BLOCKED)` };
});
await test("L-GOOGLE-1", "Google", "Google sign-in / Calendar start URLs are generated; the real consent is not simulated", async () => {
  const r = await fetch(`https://api-staging.talimi.co/api/v1/auth/google/redirect`, { redirect: "manual" });
  const cal = await post("/auth/google/calendar-url", {}, { token: tokS });
  const loc = r.headers.get("location") ?? "";
  expect([200, 302].includes(r.status), `redirect ${r.status}`);
  expect(/accounts\.google\.com/.test(loc + (await r.text().catch(() => ""))), "no Google URL");
  expect(cal.status === 200 && /accounts\.google\.com/.test(cal.text), `calendar-url ${cal.status}`);
  return { status: "PARTIAL", evidence: `/auth/google/redirect ${r.status} -> accounts.google.com; calendar-url 200 (Google consent URL). Completing consent, sign-in with Google, Calendar sync and Drive import require the real account holder: BLOCKED` };
});
await test("L-PAY-1", "Payments", "Real payments are disabled: checkout cannot succeed, webhook without a valid signature is refused", async () => {
  const c = await post("/checkout", { plan: "student", interval: "monthly" }, { token: tokS });
  const w = await post("/public/webhooks/payments", { type: "payment.succeeded", id: "evt_qa" });
  expect(!(c.status === 200 && /paid|succe/i.test(c.text)), `checkout ${c.status} ${c.text.slice(0, 200)}`);
  expect(w.status >= 400 && w.status < 500, `webhook without signature -> ${w.status}`);
  const me = (await get("/auth/me", { token: tokS })).json;
  expect(me.subscription?.status !== "active" || !me.subscription, "subscription became active");
  return `checkout -> ${c.status} ${c.json?.code ?? c.json?.message ?? ""}; unsigned payment webhook -> ${w.status}; the account stayed on the Free plan`;
});

// ------------------------------------------------------------------ cleanup of my own QA data
await del(`/forum/threads/${ids.thread}`, { token: tokS });
console.log("done suite 4");
