import { createRequire } from "node:module";
import { WEB, accounts, post, get } from "../lib.mjs";
const { chromium } = createRequire(import.meta.url)("C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright");
const tok = (await post("/auth/login", { email: accounts.s.email, password: accounts.s.password })).json.token;
const rows = ((await get("/summaries?per_page=100", { token: tok })).json); const list = rows.data ?? rows;
let id = null; for (const r of list) { const d = (await get(`/summaries/${r.id}`, { token: tok })).json; if (/<table/i.test(JSON.stringify(d))) { id = r.id; break; } }
const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 1280, height: 800 } });
await ctx.addInitScript(([k, t]) => { localStorage.setItem(k, t); localStorage.setItem("talimi-lang", "en"); }, ["talimi.auth.token", tok]);
const p = await ctx.newPage();
let statuses = [];
p.on("response", (r) => { if (r.url().includes("api-staging")) statuses.push(r.status() + " " + new URL(r.url()).pathname.replace("/api/v1", "")); });
await p.goto(`${WEB}/summaries/${id}`, { waitUntil: "networkidle" });
for (let i = 1; i <= 12; i++) {
  statuses = [];
  await p.reload({ waitUntil: "networkidle" }); await p.waitForTimeout(700);
  const m = await p.evaluate(() => ({ tables: document.querySelectorAll("table").length, text: document.body.innerText.replace(/\s+/g, " ").slice(0, 140) }));
  console.log(i, m.tables, JSON.stringify(statuses.filter((s) => !s.startsWith("200")).slice(0, 4)), m.tables ? "" : m.text);
}
await b.close();
