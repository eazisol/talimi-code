import { createRequire } from "node:module";
import { WEB, accounts, post, get, sleep } from "../lib.mjs";
const { chromium } = createRequire(import.meta.url)("C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright");
const tok = (await post("/auth/login", { email: accounts.s.email, password: accounts.s.password })).json.token;
const b = await chromium.launch(); const ctx = await b.newContext();
await ctx.addInitScript(([k, t]) => { localStorage.setItem(k, t); localStorage.setItem("talimi-lang", "en"); }, ["talimi.auth.token", tok]);
const p = await ctx.newPage();
for (let i = 0; i < 14; i++) await p.goto(`${WEB}/dashboard`, { waitUntil: "networkidle" }).catch(() => {});
const txt = async () => (await p.evaluate(() => document.body.innerText.replace(/\s+/g, " ").slice(0, 80)));
console.log("after burst:", await txt());
for (const s of [20, 40, 70]) { await sleep(s === 20 ? 20000 : 20000 + (s === 70 ? 10000 : 0)); console.log(`+${s}s:`, await txt()); }
await b.close();
