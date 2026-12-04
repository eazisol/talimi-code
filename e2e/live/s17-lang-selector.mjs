// Suite 17: language selector in a real browser (guest): switch EN -> AR -> HE -> EN on desktop and phone; dir flips; choice survives a reload.
import { createRequire } from "node:module";
import { WEB, expect, test } from "./lib.mjs";
const { chromium } = createRequire(import.meta.url)(process.env.E2E_PLAYWRIGHT_DIR ?? "C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright");
const b = await chromium.launch({ headless: true });
await test("L-LANG-1", "Language", "Public language selector switches EN/AR/HE, sets dir, persists on reload (desktop and phone)", async () => {
  const out = [];
  for (const [name, vp] of [["desktop", { width: 1280, height: 800 }], ["phone", { width: 390, height: 844 }]]) {
    const ctx = await b.newContext({ viewport: vp, locale: "en-US" }); const p = await ctx.newPage();
    await p.goto(WEB + "/", { waitUntil: "networkidle" }); await p.waitForTimeout(1500);
    const dir = () => p.evaluate(() => document.documentElement.getAttribute("dir"));
    const open = async () => { const btn = p.getByRole("button", { name: /language|שפה|اللغة|english|עברית|العربية/i }).first(); await btn.click({ timeout: 8000 }); };
    for (const [label, want] of [[/العربية|arabic/i, "rtl"], [/עברית|hebrew/i, "rtl"], [/english/i, "ltr"]]) {
      await open(); await p.getByRole("menuitem", { name: label }).first().click({ timeout: 8000 }).catch(async () => { await p.getByText(label).first().click({ timeout: 8000 }); });
      await p.waitForTimeout(800); const d = await dir(); expect(d === want, `${name}: after choosing ${label} dir=${d}, wanted ${want}`);
      if (want === "rtl") { await p.reload({ waitUntil: "networkidle" }); await p.waitForTimeout(800); expect((await dir()) === "rtl", `${name}: RTL lost after reload`); }
    }
    const ov = await p.evaluate(() => Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - window.innerWidth); expect(ov <= 2, `${name}: overflow ${ov}px`);
    out.push(`${name} ok`); await ctx.close();
  }
  return `EN->AR->HE->EN, dir flips (rtl/rtl/ltr), RTL survives reload, no overflow: ${out.join(", ")}`;
});
await b.close();
