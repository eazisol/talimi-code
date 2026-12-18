// Gemini live verification (staging, 2026-12-08): ONE synthetic sample. Authorised paid-test cap USD 5 total (owner, 2026-12-08).
// Usage: node g1-sample.mjs <tag> <wav-file-in-.work> [language]
// Creates a QA student through the public sign-up (kept in .work/qa-accounts.json, gitignored), uploads once (the server dedups the
// same file), polls until ready/failed and prints the lecture + usage that the API exposes. Never loops uploads.
import { readFileSync } from "node:fs";
import crypto from "node:crypto";
import path from "node:path";
import { WORK, accounts, saveAccounts, get, post, call, sleep } from "./lib.mjs";

const [tag, fileName, language = "en"] = process.argv.slice(2);
if (!tag || !fileName) throw new Error("usage: node g1-sample.mjs <tag> <file> [language]");

if (!accounts[tag]) {
  const password = `Qa!${crypto.randomBytes(9).toString("base64url")}9a`;
  const email = `qa+g${tag}${Date.now().toString(36)}@example.invalid`;
  const r = await post("/auth/register", { name: `QA gemini ${tag}`, email, password, password_confirmation: password, age_confirmed: true, role: "student", locale: "en" });
  if (r.status !== 201) throw new Error(`register ${r.status} ${r.text.slice(0, 200)}`);
  accounts[tag] = { email, password, id: r.json.user.id, role: "student", locale: "en" };
  saveAccounts();
}
const login = await post("/auth/login", { email: accounts[tag].email, password: accounts[tag].password });
const token = login.json?.token;
if (!token) throw new Error(`login ${login.status}`);
console.log("usage before:", JSON.stringify((await get("/auth/me", { token })).json.usage));

const f = new FormData();
f.append("audio", new Blob([readFileSync(path.join(WORK, fileName))], { type: fileName.endsWith(".webm") ? "video/webm" : "audio/wav" }), fileName);
f.append("course_name", "QA Gemini cost sample");
f.append("lecture_no", process.env.NO ?? "1");
f.append("language", language);
f.append("title", `QA ${fileName}`);
const up = await call("POST", "/lectures", { token, form: f, timeout: 300000 });
console.log("upload:", up.status, up.text.slice(0, 400));
if (up.status !== 201 && up.status !== 200) process.exit(1);
const id = up.json.lecture.id;

const t0 = Date.now();
let l;
while (Date.now() - t0 < 25 * 60 * 1000) {
  const r = (await get(`/lectures/${id}`, { token })).json;
  l = r?.lecture ?? r?.data ?? r;
  process.stdout.write(`[${Math.round((Date.now() - t0) / 1000)}s] ${l?.status} ${l?.failure_reason ?? ""}\n`);
  if (["ready", "failed"].includes(l?.status)) break;
  await sleep(15000);
}
console.log(JSON.stringify(l, null, 1).slice(0, 3000));
