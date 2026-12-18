// Suite 16e: provider pages in a real browser: EN/AR/HE x desktop/tablet/phone (LIVE_LANG / LIVE_VP select one cell per process).
import { createRequire } from "node:module";
import { accounts, expect, post, put, test, WEB } from "./lib.mjs";
const { chromium } = createRequire(import.meta.url)(process.env.E2E_PLAYWRIGHT_DIR ?? "C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright");
const tp = (await post("/auth/login", { email: accounts.p.email, password: accounts.p.password })).json; const token = tp.token ?? tp.data?.token;
const PAGES = ["/mentor", "/mentor/sessions", "/mentor/students", "/mentor/messages", "/mentor/reviews", "/mentor/earnings", "/mentor/profile", "/mentor/settings", "/notifications"];
const SCRIPT = { en: /[A-Za-z]/g, ar: /[\u0600-\u06FF]/g, he: /[\u0590-\u05FF]/g };
const browser = await chromium.launch({ headless: true });
for (const [lang, dir] of [["en", "ltr"], ["ar", "rtl"], ["he", "rtl"]]) {
  if (process.env.LIVE_LANG && process.env.LIVE_LANG !== lang) continue;
  for (const [vpn, vp] of [["desktop", { width: 1280, height: 800 }], ["tablet", { width: 768, height: 1024 }], ["phone", { width: 390, height: 844 }]]) {
    if (process.env.LIVE_VP && process.env.LIVE_VP !== vpn) continue;
    await test(`L-P16-UI-${lang}-${vpn}`, "Provider UI", `Provider pages in ${lang.toUpperCase()} on ${vpn}: render, ${dir}, no overflow, no errors`, async () => {
      await put("/profile", { locale: lang }, { token });
      const ctx = await browser.newContext({ viewport: vp, locale: lang === "en" ? "en-US" : lang === "ar" ? "ar" : "he-IL" });
      await ctx.addInitScript(([k, t, l]) => { try { localStorage.setItem(k, t); localStorage.setItem("talimi-lang", l); } catch {} }, ["talimi.auth.token", token, lang]);
      const page = await ctx.newPage(); const errors = [];
      page.on("pageerror", (e) => errors.push(`pageerror ${e.message}`.slice(0, 120)));
      page.on("response", (r) => { if (r.status() >= 500 && r.url().includes("api-staging")) errors.push(`5xx ${r.status()} ${new URL(r.url()).pathname}`); });
      const problems = [];
      for (const p of PAGES) {
        await page.waitForTimeout(1100);
        await page.goto(WEB + p, { waitUntil: "domcontentloaded", timeout: 60000 });
        await page.waitForFunction(() => document.documentElement.hasAttribute("dir"), null, { timeout: 30000 }).catch(() => {});
        await page.waitForLoadState("networkidle", { timeout: 25000 }).catch(() => {}); await page.waitForTimeout(600);
        const d = await page.evaluate(() => document.documentElement.getAttribute("dir"));
        const ov = await page.evaluate(() => Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - window.innerWidth);
        if (d !== dir) problems.push(`${p}: dir=${d}`); if (ov > 2) problems.push(`${p}: overflow ${ov}px`);
        if (new URL(page.url()).pathname.startsWith("/login")) problems.push(`${p}: bounced to login`);
        if (lang !== "en") { const text = await page.evaluate(() => document.body.innerText); const L = text.match(/\p{L}/gu) ?? []; const own = text.match(SCRIPT[lang]) ?? []; const share = L.length ? own.length / L.length : 0; if (share < 0.5) problems.push(`${p}: own-script ${share.toFixed(2)}`); }
      }
      await ctx.close();
      expect(!problems.length && !errors.length, `${problems.join("; ")} ${errors.slice(0, 3).join("; ")}`);
      return `${PAGES.length} provider pages OK (dir=${dir}, no overflow, no 5xx/page errors)`;
    });
  }
}
await browser.close();
