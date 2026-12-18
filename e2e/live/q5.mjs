import { createRequire } from "node:module";
import { WEB, accounts, post } from "./lib.mjs";
const { chromium } = createRequire(import.meta.url)("C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright");
const t = (await post("/auth/login", { email: accounts.s.email, password: accounts.s.password })).json.token;
const b = await chromium.launch(); const ctx = await b.newContext();
await ctx.addInitScript(([k, v]) => { localStorage.setItem(k, v); }, ["talimi.auth.token", t]);
const p = await ctx.newPage();
const js = [];
p.on("response", async (r) => { if (r.url().endsWith(".js") && r.url().includes("staging.talimi.co")) js.push(r); });
p.on("websocket", (w) => console.log("WS opened:", w.url().replace(/app\/[^?]+/, "app/<key>")));
await p.goto(WEB + "/messages", { waitUntil: "networkidle", timeout: 60000 }).catch(() => {});
await p.waitForTimeout(6000);
for (const r of js) {
  const body = await r.text().catch(() => "");
  if (/broadcasting\/auth|forceTLS/.test(body) && !/pusher-js v/.test(body.slice(0, 200)) && body.length < 400000) {
    const m = body.match(/.{0,200}authEndpoint.{0,400}/);
    console.log("chunk", r.url().split("/").pop(), body.length);
    console.log((m ? m[0] : "").replace(/(broadcaster:`?reverb`?,key:)(`[^`]*`|"[^"]*")/g, "$1<key>").slice(0, 600));
  }
}
await b.close();
