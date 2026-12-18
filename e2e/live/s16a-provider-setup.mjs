// Suite 16a: QA provider (own account p, approved by the admin session) - availability, subjects, missing-subject request. Live staging.
import { writeFileSync, readFileSync, existsSync } from "node:fs";
import path from "node:path";
import { WORK, accounts, expect, get, post, put, rec, test } from "./lib.mjs";
const login = async (a) => { const r = await post("/auth/login", { email: a.email, password: a.password }); return r.json?.token ?? r.json?.data?.token; };
const P = { token: await login(accounts.p) }, S = { token: await login(accounts.s) };
const stateFile = path.join(WORK, "p16.json"); const st = existsSync(stateFile) ? JSON.parse(readFileSync(stateFile, "utf8")) : {};
const save = () => writeFileSync(stateFile, JSON.stringify(st, null, 2));

await test("L-P16-1", "Provider", "Provider sets prices and a 24h weekly availability (persisted)", async () => {
  const pr = await put("/mentor/profile", { profession: "QA Tutor", field: "Testing", bio: "QA live acceptance provider", timezone: "Asia/Jerusalem", chat_price_cents: 500, zoom_price_cents: 1000 }, P);
  expect([200, 204].includes(pr.status), `profile ${pr.status} ${pr.text.slice(0, 160)}`);
  const rules = [0, 1, 2, 3, 4, 5, 6].map((weekday) => ({ weekday, start_time: "00:00", end_time: "23:45", slot_minutes: 15 }));
  const a = await put("/mentor/availability", { rules }, P); expect(a.status === 200, `availability ${a.status} ${a.text.slice(0, 200)}`);
  const g = await get("/mentor/availability", P); expect((g.json.data ?? []).length === 7, "availability not persisted");
  const bad = await put("/mentor/availability", { rules: [{ weekday: 9, start_time: "10:00", end_time: "09:00" }] }, P); expect(bad.status === 422, `bad rules ${bad.status}`);
  return "prices saved; 7 availability rules persisted on re-read; invalid rule 422";
});
await test("L-P16-2", "N-11 Subjects", "Provider selects subjects; persisted; marketplace filter finds the provider; student cannot", async () => {
  const cats = (await get("/subjects")).json.data; const subs = cats.flatMap((c) => c.subjects);
  const pick = [subs[0], subs.find((s) => /mathematics/i.test(s.name)) ?? subs[5]];
  const slugP = (await get("/mentor/profile", P)).json.data.id;
  const r = await put("/mentor/subjects", { subject_ids: pick.map((s) => s.id) }, P); expect(r.status === 200, `sync ${r.status} ${r.text.slice(0, 160)}`);
  const m = await get("/mentor/subjects", P); expect(JSON.stringify(m.json).includes(String(pick[0].id)), "selection not persisted");
  const f = await get(`/mentors?subject=${pick[0].slug}`); expect(JSON.stringify(f.json).includes(slugP), `provider ${slugP} missing from filter ${pick[0].slug}`);
  const other = await get(`/mentors?subject=${subs[subs.length - 1].slug}`); expect(!JSON.stringify(other.json).includes(slugP), "provider appears under an unselected subject");
  const cat = await get(`/mentors?subject_category=${cats[0].slug ?? cats[0].id}`); expect(cat.status === 200, `category filter ${cat.status}`);
  const stu = await put("/mentor/subjects", { subject_ids: [1] }, S); expect(stu.status === 403, `student sync ${stu.status}`);
  const bad = await put("/mentor/subjects", { subject_ids: "x" }, P); expect(bad.status === 422, `bad ${bad.status}`);
  st.slug = slugP; st.subjects = pick.map((s) => s.id); save();
  return `selected ${pick.map((s) => s.name).join(", ")}; persisted; filter by ${pick[0].slug} lists ${slugP}, an unselected subject does not; student 403; bad input 422`;
});
await test("L-P16-3", "N-11 Subjects", "Missing-subject request: created, duplicate of an existing subject refused", async () => {
  const name = `QA Missing Subject ${Date.now().toString(36)}`;
  const r = await post("/mentor/subject-requests", { name, note: "QA live acceptance" }, P); expect([200, 201].includes(r.status), `request ${r.status} ${r.text.slice(0, 200)}`);
  const dup = await post("/mentor/subject-requests", { name: "Mathematics" }, P); expect([409, 422].includes(dup.status), `duplicate ${dup.status}`);
  const stu = await post("/mentor/subject-requests", { name: "x y z" }, S); expect(stu.status === 403, `student ${stu.status}`);
  st.requestName = name; save();
  return `request "${name}" created (${r.status}); existing subject name refused (${dup.status}); student 403`;
});
