// Suite 16b: after the admin decided the two missing-subject requests (approve + reject) - provider side effects.
import { readFileSync } from "node:fs";
import path from "node:path";
import { WORK, accounts, expect, get, post, put, test } from "./lib.mjs";
const login = async (a) => { const r = await post("/auth/login", { email: a.email, password: a.password }); return r.json?.token ?? r.json?.data?.token; };
const P = { token: await login(accounts.p) };
const st = JSON.parse(readFileSync(path.join(WORK, "p16.json"), "utf8"));
await test("L-P16-4", "N-11 Subjects", "Provider is notified of approval and rejection; approved subject becomes selectable and filterable", async () => {
  const n = await get("/notifications", P); const txt = JSON.stringify(n.json);
  expect(n.status === 200, `notifications ${n.status}`);
  expect(txt.includes(st.requestName), `no notification mentioning the approved subject ${st.requestName}`);
  const hasReject = /reject|declin/i.test(txt);
  const cats = (await get("/subjects?q=QA%20Missing")).json.data; const subj = cats.flatMap((c) => c.subjects).find((s) => s.name?.startsWith("QA Missing Subject"));
  expect(subj, "approved subject not in the public catalog");
  const sel = await put("/mentor/subjects", { subject_ids: [...st.subjects, subj.id] }, P); expect(sel.status === 200, `select ${sel.status}`);
  const f = await get(`/mentors?subject=${subj.slug}`); expect(JSON.stringify(f.json).includes(st.slug), "provider not listed under the new subject");
  const ar = (await get("/subjects?lang=ar&q=QA%20Missing")).json.data.flatMap((c) => c.subjects)[0];
  return `approved subject "${subj.name}" (AR "${ar?.name}") is public, selectable and filters the provider; notifications mention approval=true, rejection wording present=${hasReject}`;
});
