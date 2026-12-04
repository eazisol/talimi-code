// Suite 10: real-browser checks on https://staging.talimi.co (Chromium): pages render, no horizontal overflow, correct dir, brand
// assets load, no console/5xx errors, translations (Arabic/Hebrew scripts), mobile layout, Beautify, deactivation UI.
// Screenshots go to audit/remediation/live-acceptance-2026-11-27/screens/. QA accounts only.
import { mkdirSync, readFileSync } from "node:fs";
import { createRequire } from "node:module";
import path from "node:path";
import { OUT, WEB, accounts, expect, post, put, rec, test, WORK, get } from "./lib.mjs";

const { chromium } = createRequire(import.meta.url)(process.env.E2E_PLAYWRIGHT_DIR ?? "C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright");
const SHOTS = path.join(OUT, "screens");
mkdirSync(SHOTS, { recursive: true });
const ids = JSON.parse(readFileSync(path.join(WORK, "ids.json"), "utf8"));
const LANGS = [["en", "ltr"], ["ar", "rtl"], ["he", "rtl"]];
const SCRIPT = { en: /[A-Za-z]/g, ar: /[\u0600-\u06FF]/g, he: /[\u0590-\u05FF]/g };
const login = async (k) => (await post("/auth/login", { email: accounts[k].email, password: accounts[k].password })).json.token;

const browser = await chromium.launch({ headless: true });

async function openAs(token, lang, vp) {
  const ctx = await browser.newContext({ viewport: vp, locale: lang === "en" ? "en-US" : lang === "ar" ? "ar" : "he-IL" });
  await ctx.addInitScript(([k, t, l]) => { try { localStorage.setItem(k, t); localStorage.setItem("talimi-lang", l); } catch {} }, ["talimi.auth.token", token, lang]);
  const page = await ctx.newPage();
  const errors = [];
  page.on("pageerror", (e) => errors.push(`pageerror: ${e.message}`.slice(0, 160)));
  page.on("response", (r) => { if (r.status() >= 500 && r.url().includes("api-staging")) errors.push(`5xx ${r.status()} ${r.url().replace(/\?.*/, "")}`); });
  page.on("console", (m) => { if (m.type() === "error" && !/favicon|Failed to load resource.*(401|403|404|429)|WebSocket|ws:|wss:|reverb|\/app\//i.test(m.text())) errors.push(`console: ${m.text()}`.slice(0, 160)); });
  return { ctx, page, errors };
}
async function visit(page, url) {
  await page.goto(WEB + url, { waitUntil: "domcontentloaded", timeout: 60000 });
  await page.waitForFunction(() => document.documentElement.hasAttribute("dir"), null, { timeout: 30000 }).catch(() => {});
  await page.waitForLoadState("networkidle", { timeout: 25000 }).catch(() => {});
  await page.waitForTimeout(600);
}
const overflow = (page) => page.evaluate(() => Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - window.innerWidth);
async function scriptShare(page, lang) {
  const text = await page.evaluate(() => document.body.innerText);
  const letters = text.match(/\p{L}/gu) ?? [];
  const own = text.match(SCRIPT[lang]) ?? [];
  return letters.length ? own.length / letters.length : 0;
}

const tokS = await login("s");
const sumId = ids.sum1;
const STUDENT_PAGES = ["/dashboard", "/record", "/summaries", sumId ? `/summaries/${sumId}` : "/summaries", "/study", "/planner", "/calendar", "/courses", "/books", "/mentors", "/messages", "/sessions", "/notifications", "/community", "/drive", "/whatsapp-summaries", "/profile", "/profile/settings", "/profile/subscription"];
const PUBLIC_PAGES = ["/", "/pricing", "/features", "/login", "/signup", "/app-icons"];

for (const [lang, dir] of LANGS) {
  if (process.env.LIVE_LANG && process.env.LIVE_LANG !== lang) continue;
  for (const [vpName, vp] of [["desktop", { width: 1280, height: 800 }], ["tablet", { width: 768, height: 1024 }], ["phone", { width: 390, height: 844 }]]) {
    if (process.env.LIVE_VP && process.env.LIVE_VP !== vpName) continue;
    const id = `L-UI-${lang}-${vpName}`;
    await test(id, "UI", `Student pages in ${lang.toUpperCase()} on ${vpName}: render, ${dir}, no overflow, no errors, own-language text`, async () => {
      const { ctx, page, errors } = await openAs(tokS, lang, vp);
      await put("/profile", { locale: lang }, { token: tokS }); // the account language drives the app
      const problems = [];
      for (const p of STUDENT_PAGES) {
        await page.waitForTimeout(1100); // stay under the 60 requests/minute per-user limit: this is a browsing test, not a load test
        await visit(page, p);
        const d = await page.evaluate(() => document.documentElement.getAttribute("dir"));
        const ov = await overflow(page);
        const url = new URL(page.url()).pathname;
        if (d !== dir) problems.push(`${p}: dir=${d}`);
        if (ov > 2) problems.push(`${p}: overflow ${ov}px`);
        if (url.startsWith("/login")) problems.push(`${p}: bounced to login`);
        // summaries/messages show the student's own English content (AI summary text, chat messages): not UI strings, so not judged by script share
        if (lang !== "en" && !p.startsWith("/summaries/") && p !== "/messages") { const share = await scriptShare(page, lang); if (share < 0.55) problems.push(`${p}: own-script share ${share.toFixed(2)}`); }
        if (p === "/dashboard" || p === "/record" || p === "/profile/subscription") await page.screenshot({ path: path.join(SHOTS, `${lang}-${vpName}${p.replace(/\//g, "_")}.png`) });
      }
      await ctx.close();
      expect(problems.length === 0 && errors.length === 0, `${problems.slice(0, 8).join("; ")} ${errors.slice(0, 4).join("; ")}`);
      return `${STUDENT_PAGES.length} pages OK (dir=${dir}, no overflow, no console/5xx errors${lang === "en" ? "" : ", mostly " + lang + " script"})`;
    });
  }
}
await put("/profile", { locale: "en" }, { token: tokS });

for (const [lang, dir] of LANGS) {
  await test(`L-UI-PUB-${lang}`, "UI", `Public pages in ${lang.toUpperCase()} (guest) on phone: dir, no overflow, brand logo loads`, async () => {
    const ctx = await browser.newContext({ viewport: { width: 390, height: 844 } });
    await ctx.addInitScript((l) => { try { localStorage.setItem("talimi-lang", l); } catch {} }, lang);
    const page = await ctx.newPage();
    const problems = [];
    for (const p of PUBLIC_PAGES) {
      await visit(page, p);
      const d = await page.evaluate(() => document.documentElement.getAttribute("dir"));
      const ov = await overflow(page);
      const broken = await page.evaluate(() => Array.from(document.images).filter((i) => i.complete && i.naturalWidth === 0).map((i) => i.currentSrc));
      if (d !== dir) problems.push(`${p}: dir=${d}`);
      if (ov > 2) problems.push(`${p}: overflow ${ov}px`);
      if (broken.length) problems.push(`${p}: broken images ${broken.join(",")}`);
      if (p === "/") await page.screenshot({ path: path.join(SHOTS, `public-${lang}-phone-home.png`) });
    }
    await ctx.close();
    expect(problems.length === 0, problems.join("; "));
    return `${PUBLIC_PAGES.length} public pages OK, no broken images`;
  });
}

if (process.env.LIVE_SKIP_TAIL) { await browser.close(); process.exit(0); }
// ------------------------------------------------------------------ Beautify in the real editor
await test("L-UI-BEAUTIFY", "Beautify", "Beautify cleans formatting in the browser without calling AI; saving persists it", async () => {
  const { ctx, page } = await openAs(tokS, "en", { width: 1280, height: 800 });
  const calls = [];
  page.on("request", (r) => { if (r.url().includes("api-staging")) calls.push(`${r.method()} ${r.url().replace(/^.*\/api\/v1/, "").replace(/\?.*/, "")}`); });
  // put messy markdown-style paragraphs into the summary first (own QA data)
  const messy = "<p>## Heading from markdown</p><p>- first point</p><p>- second point</p><p>This is **bold** text.</p>";
  const sid = ids.sum2;
  const up = await put(`/summaries/${sid}`, { content_html: messy }, { token: tokS });
  expect(up.status === 200, `seed ${up.status}`);
  await visit(page, `/summaries/${sid}`);
  const btn = page.getByTestId("summary-beautify");
  await btn.waitFor({ timeout: 30000 });
  calls.length = 0;
  await btn.click();
  await page.waitForTimeout(800);
  const html = await page.locator("[contenteditable]").first().innerHTML();
  expect(/<li/.test(html) && /<strong>/.test(html) && /<h[34]/.test(html), `after Beautify: ${html.slice(0, 200)}`);
  const writes = calls.filter((c) => !c.startsWith("GET"));
  expect(writes.length === 0 && !calls.some((c) => /ask|assistant|ai/i.test(c)), `calls during Beautify: ${calls.join(", ")}`);
  await page.getByRole("button", { name: /save changes/i }).first().click();
  await page.waitForTimeout(2500);
  const stored = (await get(`/summaries/${sid}`, { token: tokS })).json;
  const h = String((stored.summary ?? stored.data ?? stored).content_html ?? "");
  expect(/<li/.test(h) && /<strong>/.test(h), `stored after save: ${h.slice(0, 200)}`);
  await page.screenshot({ path: path.join(SHOTS, "beautify-after-save.png") });
  await ctx.close();
  return "list/bold/heading created locally (no server call during Beautify); after Save the stored HTML has them";
});

// ------------------------------------------------------------------ account deactivation (account d), real UI
await test("L-UI-DEACT", "Account", "Deactivation in the UI: wording, confirmation, wrong password refused, then locked out; data kept", async () => {
  const tokD = await login("d");
  const { ctx, page } = await openAs(tokD, "en", { width: 1280, height: 800 });
  await visit(page, "/profile/settings");
  const open = page.getByRole("button", { name: /deactivate account/i }).first();
  await open.click();
  const dialog = page.getByRole("dialog");
  await dialog.waitFor({ timeout: 15000 });
  const text = (await dialog.innerText()).toLowerCase();
  expect(!/permanently delete|anonymi|erase/.test(text), `wording: ${text.slice(0, 200)}`);
  const submit = page.getByTestId("deactivate-submit");
  expect(await submit.isDisabled(), "submit enabled before the confirmation is ticked");
  await page.getByTestId("deactivate-password").fill("wrong-password-1");
  await page.getByTestId("deactivate-confirm").check();
  await submit.click();
  await page.waitForTimeout(2500);
  expect(await dialog.isVisible(), "dialog closed after a WRONG password");
  const stillIn = (await get("/auth/me", { token: tokD })).status;
  expect(stillIn === 200, `account locked by a wrong password: ${stillIn}`);
  await page.getByTestId("deactivate-password").fill(accounts.d.password);
  await submit.click();
  await page.waitForTimeout(4000);
  const after = (await get("/auth/me", { token: tokD })).status;
  const login2 = await post("/auth/login", { email: accounts.d.email, password: accounts.d.password });
  await page.screenshot({ path: path.join(SHOTS, "deactivated-landing.png") });
  await ctx.close();
  expect([401, 403].includes(after), `old token still works: ${after}`);
  expect(login2.status >= 401 && login2.status < 500, `login after deactivation: ${login2.status} ${login2.text.slice(0, 160)}`);
  return `wrong password kept the account; correct password deactivated it; old token ${after}; new login ${login2.status} (${login2.json?.code ?? login2.json?.message ?? ""})`;
});
await browser.close();
