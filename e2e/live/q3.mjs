import { readFileSync } from "node:fs";
import { createRequire } from "node:module";
import { WEB, accounts, post } from "./lib.mjs";
const { chromium } = createRequire(import.meta.url)("C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright");
const t = (await post("/auth/login", { email: accounts.h.email, password: accounts.h.password })).json.token;
const doc = JSON.parse(readFileSync(".work/doc-ids.json", "utf8"));
const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1280, height: 800 } });
await ctx.addInitScript(([k, v]) => { localStorage.setItem(k, v); localStorage.setItem("talimi-lang", "en"); }, ["talimi.auth.token", t]);
const p = await ctx.newPage();
for (const url of [`/summaries/${doc.txt.summary}`, "/planner"]) {
  await p.goto(WEB + url, { waitUntil: "domcontentloaded" }); await p.waitForTimeout(7000);
  const names = await p.evaluate(() => [...document.querySelectorAll("button,[role=tab]")].map((e) => (e.getAttribute("aria-label") || e.innerText || "").trim().slice(0, 30)).filter(Boolean));
  console.log(url, p.url().replace(WEB, ""), "| panel:", await p.getByTestId("ask-ai-panel").count(), "| main text:", (await p.locator("main").innerText().catch(() => "")).slice(0, 160).replace(/\s+/g, " "));
  console.log("buttons:", names.slice(0, 40).join(" | "));
}
await b.close();
