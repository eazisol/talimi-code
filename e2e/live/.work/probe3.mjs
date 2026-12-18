import { createRequire } from "node:module";
const { chromium } = createRequire(import.meta.url)("C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright");
const b = await chromium.launch({ headless: true });
const p = await (await b.newContext()).newPage();
await p.goto("https://staging.talimi.co/robots.txt").catch(()=>{});
await p.addScriptTag({ path: "c:/Eazisols/Talimi Ai Learning/frontend/node_modules/pusher-js/dist/web/pusher.js" });
for (const t of [["wss"], ["ws", "wss"]]) {
  const r = await p.evaluate((t) => new Promise((res) => {
    const x = new Pusher("46c8c261c4569a68b65ec2131e655f52", { wsHost: "api-staging.talimi.co", wsPort: 443, wssPort: 443, forceTLS: true, enabledTransports: t, cluster: "mt1", disableStats: true });
    x.connection.bind("state_change", (s) => { if (s.current === "connected" || s.current === "failed") res(s.current); });
    setTimeout(() => res("timeout"), 8000);
  }), t);
  console.log(JSON.stringify(t), r);
}
await b.close();
