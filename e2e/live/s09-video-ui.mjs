// Real browser video upload on /record (client-side conversion to audio, then upload and AI processing). Account s (fresh weekly allowance).
import { mkdirSync } from "node:fs";
import { createRequire } from "node:module";
import path from "node:path";
import { OUT, WEB, WORK, accounts, expect, get, post, put, sleep, test } from "./lib.mjs";
const { chromium } = createRequire(import.meta.url)("C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright");
const SHOTS = path.join(OUT, "screens"); mkdirSync(SHOTS, { recursive: true });
const t = (await post("/auth/login", { email: accounts.s.email, password: accounts.s.password })).json.token;
await put("/profile", { locale: "en" }, { token: t });
const courseName = `QA Course ${Date.now().toString(36)}`;
const cr = await post("/courses", { name: courseName }, { token: t }); expect([200, 201].includes(cr.status), `course ${cr.status} ${cr.text.slice(0, 160)}`);
await test("L-UI-VIDEO", "Recordings", "Video chosen in the browser is converted client-side, uploaded and summarised by real AI", async () => {
  const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1280, height: 800 } });
  await ctx.addInitScript(([k, v]) => { localStorage.setItem(k, v); localStorage.setItem("talimi-lang", "en"); }, ["talimi.auth.token", t]);
  const p = await ctx.newPage();
  const posts = [];
  p.on("request", (r) => { if (r.method() === "POST" && /\/lectures(\/uploads)?/.test(r.url())) posts.push(`${r.method()} ${new URL(r.url()).pathname}`); });
  const errs = []; p.on("pageerror", (e) => errs.push(e.message.slice(0, 120)));
  await p.goto(WEB + "/record", { waitUntil: "domcontentloaded" }); await p.waitForTimeout(6000);
  const before = (await get("/lectures", { token: t })).json; const nBefore = (before.data ?? before.lectures ?? before).length;
  const input = p.locator('input[type="file"]').first();
  await input.setInputFiles(path.join(WORK, "lec4.webm"));
  await p.waitForTimeout(8000);
  await p.screenshot({ path: path.join(SHOTS, "record-video-selected.png") });
  const body = await p.locator("main").innerText();
  await p.getByRole("combobox").first().click().catch(() => {}); await p.getByRole("option", { name: courseName }).first().click().catch(() => {}); await p.waitForTimeout(800);
  const btn = p.getByRole("button", { name: /transcribe & summarize/i }).first();
  if (await btn.isVisible().catch(() => false)) await btn.click().catch(() => {});
  await p.waitForTimeout(15000);
  await p.screenshot({ path: path.join(SHOTS, "record-video-after-submit.png") });
  let created = null;
  for (let i = 0; i < 30 && !created; i++) {
    const l = (await get("/lectures", { token: t })).json; const arr = l.data ?? l.lectures ?? l;
    if (arr.length > nBefore) created = arr[0];
    else await sleep(5000);
  }
  await b.close();
  expect(created, `no new lecture appeared. Page text after choosing the file: "${body.slice(0, 200).replace(/\s+/g, " ")}"; requests: ${posts.join(", ")}; page errors: ${errs.join("; ")}`);
  let st = created.status;
  for (let i = 0; i < 40 && !["ready", "failed"].includes(st); i++) { await sleep(8000); const g = (await get(`/lectures/${created.id}`, { token: t })).json; st = (g.lecture ?? g.data ?? g).status; }
  expect(st === "ready", `lecture ${created.id} ended as ${st}`);
  return `new lecture ${created.id} created from the browser upload (${posts.join(", ")}); status ${st}. The file was a real WebM video with speech`;
});
