// ONE synthetic text lecture whose summary should contain a table (for s12 #9/#11 closeouts). One upload, polled once per 10 s. QA account only.
import crypto from "node:crypto";
import { accounts, saveAccounts, get, post, call, sleep } from "./lib.mjs";
const tag = "g8";
if (!accounts[tag]) {
  const password = `Qa!${crypto.randomBytes(9).toString("base64url")}9a`;
  const email = `qa+g${tag}${Date.now().toString(36)}@example.invalid`;
  const r = await post("/auth/register", { name: "QA gemini table", email, password, password_confirmation: password, age_confirmed: true, role: "student", locale: "en" });
  if (r.status !== 201) throw new Error(`register ${r.status}`);
  accounts[tag] = { email, password, id: r.json.user.id, role: "student", locale: "en" };
  saveAccounts();
}
const token = (await post("/auth/login", { email: accounts[tag].email, password: accounts[tag].password })).json.token;
const text = `Sorting algorithms compared (synthetic QA notes)

Summarise these notes and present the comparison as a table with the columns Algorithm, Best case, Average case, Worst case, Memory.

Bubble sort: best O(n), average O(n squared), worst O(n squared), memory O(1).
Merge sort: best O(n log n), average O(n log n), worst O(n log n), memory O(n).
Quick sort: best O(n log n), average O(n log n), worst O(n squared), memory O(log n).
Heap sort: best O(n log n), average O(n log n), worst O(n log n), memory O(1).
`;
const f = new FormData();
f.append("source_type", "text");
f.append("file", new Blob([text], { type: "text/plain" }), "sorting-table.txt");
f.append("title", "QA sorting table");
const up = await call("POST", "/documents", { token, form: f, timeout: 120000 });
console.log("upload", up.status, up.text.slice(0, 200));
const id = (up.json.lecture ?? up.json.data ?? up.json).id;
for (let i = 0; i < 40; i++) {
  const l = (await get(`/lectures/${id}`, { token })).json; const lec = l.lecture ?? l.data ?? l;
  if (["ready", "failed"].includes(lec.status)) { console.log(lec.status, lec.failure_reason ?? "", "summary", lec.summary?.id ?? lec.summary_id); break; }
  await sleep(10000);
}
