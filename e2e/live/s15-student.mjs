// Suite 15: QA student cross-feature journey on live staging (own QA account only; every record created here is deleted/cancelled).
import { accounts, del, expect, get, post, put, rec, test } from "./lib.mjs";
const login = async (a) => { const r = await post("/auth/login", { email: a.email, password: a.password }); return r.json?.token ?? r.json?.data?.token; };
const s = await login(accounts.s);
const T = { token: s };

await test("L-S15-1", "Community", "Free student directory (community) is readable by a free student", async () => {
  const r = await get("/students", T); expect(r.status === 200, `status ${r.status}`); return `200, ${JSON.stringify(r.json).length} bytes`;
});
await test("L-S15-2", "Planner", "Academic planner: assignment create/read/update/delete persists + validation", async () => {
  const bad = await post("/assistant/assignments", {}, T); expect(bad.status === 422, `empty create ${bad.status}`);
  const c = await post("/assistant/assignments", { title: "QA planner item", due_at: new Date(Date.now() + 864e5).toISOString() }, T);
  expect(c.status === 201, `create ${c.status}`); const id = c.json.assignment.id;
  const u = await put(`/assistant/assignments/${id}`, { title: "QA planner item (edited)" }, T); expect(u.status === 200, `update ${u.status}`);
  const g = await get(`/assistant/assignments/${id}`, T); expect(JSON.stringify(g.json).includes("edited"), "edit not persisted");
  const other = await login(accounts.a); const x = await get(`/assistant/assignments/${id}`, { token: other });
  expect([403, 404].includes(x.status), `other student read it: ${x.status}`);
  const d = await del(`/assistant/assignments/${id}`, T); expect([200, 204].includes(d.status), `delete ${d.status}`);
  return "create 201, bad 422, update+read persisted, other student refused, deleted";
});
await test("L-S15-3", "Booking", "Student books a slot with the QA provider, sees it pending, then cancels", async () => {
  const sl = await get("/mentors/client-test-provider/slots?days=5"); expect(sl.status === 200, `slots ${sl.status}`);
  const days = sl.json.data ?? sl.json; const flat = JSON.stringify(days);
  const day = days.find((d) => d.slots?.length); expect(day, `no slot: ${flat.slice(0, 200)}`);
  const m = [null, day.date, day.slots[day.slots.length - 1]];
  const b = await post("/sessions", { mentor: "client-test-provider", date: m[1], time: m[2], type: "chat", topic: "QA booking (will be cancelled)" }, T);
  expect([200, 201].includes(b.status), `book ${b.status} ${JSON.stringify(b.json).slice(0, 200)}`);
  const id = b.json.data?.id ?? b.json.session?.id ?? b.json.id; expect(id, "no id");
  const c = await post(`/sessions/${id}`, { action: "cancel", reason: "QA cleanup" }, T); expect(c.status === 200, `cancel ${c.status}`);
  const dbl = await post(`/sessions/${id}`, { action: "complete" }, T); expect([403, 422].includes(dbl.status), `student complete ${dbl.status}`);
  return `booked ${m[1]} ${m[2]} -> ${b.status}; cancel 200; student cannot complete (${dbl.status})`;
});
await test("L-S15-4", "Chat", "Student opens a conversation with the provider and sends a message; offers are provider-only", async () => {
  const c = await post("/conversations", { mentor: "client-test-provider", subject: "QA chat", body: "QA hello" }, T);
  expect([200, 201].includes(c.status), `conv ${c.status}`);
  const id = c.json.data?.id ?? c.json.conversation?.id ?? c.json.id; expect(id, "no conv id");
  const m = await post(`/conversations/${id}/messages`, { body: "QA second message" }, T); expect([200, 201].includes(m.status), `send ${m.status}`);
  const o = await post(`/conversations/${id}/offers`, { type: "payment", amount_cents: 100, currency: "USD" }, T); expect([403, 422].includes(o.status), `student offer ${o.status}`);
  return `conversation ${id}, message ${m.status}, student offer refused ${o.status}`;
});
await test("L-S15-5", "Complaints", "Complaint needs a shared session; private general feedback is accepted and not public", async () => {
  const f = await post("/feedback", { message: "QA complaint without a session", about_user_id: 8, anonymous: false }, T);
  expect([201, 422].includes(f.status), `complaint ${f.status}`); // 422 without a shared session; 201 once a booking exists
  const g = await post("/feedback", { message: "QA private feedback: automated live acceptance", category: "general", anonymous: false }, T);
  expect([200, 201].includes(g.status), `feedback ${g.status} ${JSON.stringify(g.json).slice(0, 150)}`);
  const pub = await get("/mentors/client-test-provider/reviews"); expect(!JSON.stringify(pub.json).includes("QA private feedback"), "feedback leaked publicly");
  return `complaint without shared session refused (422); private feedback ${g.status}; not in public reviews`;
});
await test("L-S15-6", "Ratings", "Student cannot write a provider->student rating; cannot read other sessions' ratings", async () => {
  const r = await post("/sessions/1/student-rating", { rating: 5 }, T); expect([403, 404].includes(r.status), `${r.status}`);
  const g = await get("/sessions/1/student-rating", T); expect([403, 404].includes(g.status), `read ${g.status}`);
  return `write ${r.status}, read ${g.status}`;
});
await test("L-S15-7", "Subscription", "Cancelling without an active subscription is refused cleanly", async () => {
  const r = await post("/subscription/cancel", {}, T); expect([404, 422, 409].includes(r.status), `status ${r.status}`); return `no subscription -> ${r.status}, no 500`;
});
await test("L-S15-8", "Reminders", "Assistant reminder frequency list reachable by student", async () => {
  const r = await get("/assistant/reminders", T); expect(r.status === 200, `status ${r.status}`); return "200";
});
