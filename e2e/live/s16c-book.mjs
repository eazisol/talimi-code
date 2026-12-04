// Suite 16c: student books the QA provider's earliest slot; provider accepts. Completion happens in 16d once the slot has started.
import { readFileSync, writeFileSync } from "node:fs";
import path from "node:path";
import { WORK, accounts, expect, get, post, test } from "./lib.mjs";
const login = async (a) => { const r = await post("/auth/login", { email: a.email, password: a.password }); return r.json?.token ?? r.json?.data?.token; };
const P = { token: await login(accounts.p) }, S = { token: await login(accounts.s) };
const f = path.join(WORK, "p16.json"); const st = JSON.parse(readFileSync(f, "utf8"));
await test("L-P16-5", "Booking", "Student books the earliest slot; provider sees it pending and accepts; student sees upcoming", async () => {
  const sl = (await get(`/mentors/${st.slug}/slots?days=2`)).json; const days = sl.data ?? sl; const day = days.find((d) => d.slots?.length); expect(day, `no slots ${JSON.stringify(sl).slice(0, 200)}`);
  const time = day.slots[0];
  const b = await post("/sessions", { mentor: st.slug, date: day.date, time, type: "zoom", duration_minutes: 15, topic: "QA lifecycle session" }, S);
  expect([200, 201].includes(b.status), `book ${b.status} ${b.text.slice(0, 200)}`);
  const id = b.json.data?.id ?? b.json.session?.id ?? b.json.id; expect(id, "no id");
  const pend = await get("/sessions", P); expect(JSON.stringify(pend.json).includes(`"id":${id}`), "provider does not see the booking");
  const dup = await post("/sessions", { mentor: st.slug, date: day.date, time, type: "zoom", topic: "dup" }, { token: await login(accounts.a) }); expect(dup.status === 422, `same slot twice ${dup.status}`);
  const bad = await post(`/sessions/${id}`, { action: "accept", meeting_url: "http://insecure.example" }, P); expect(bad.status === 422, `http link ${bad.status}`);
  const acc = await post(`/sessions/${id}`, { action: "accept", meeting_url: "https://meet.example.com/qa-lifecycle" }, P); expect(acc.status === 200, `accept ${acc.status} ${acc.text.slice(0, 150)}`);
  const view = await get(`/sessions/${id}`, S); expect(JSON.stringify(view.json).includes("upcoming"), "student does not see upcoming");
  st.sessionId = id; st.start = `${day.date} ${time}`; writeFileSync(f, JSON.stringify(st, null, 2));
  return `session ${id} booked for ${day.date} ${time} (Asia/Jerusalem); provider sees it; same slot by another student 422; http link 422; accept 200 with https link; student sees upcoming`;
});
