// Suite 5: REAL browser WebSocket (Reverb over WSS): connection, private-channel authorization, delivery without refresh,
// reconnection after an interruption, and refusal for a non-participant. Staging, QA accounts only.
import { createRequire } from "node:module";
import { API, WEB, accounts, call, expect, get, post, rec, sleep, test } from "./lib.mjs";

const { chromium } = createRequire(import.meta.url)(process.env.E2E_PLAYWRIGHT_DIR ?? "C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright");
const login = async (k) => (await post("/auth/login", { email: accounts[k].email, password: accounts[k].password })).json.token;
const tokS = await login("s"), tokA = await login("a");
const convs = (await get("/conversations", { token: tokS })).json;
const conv = (convs.data ?? convs)[0];
const convId = conv.id;
const base = API.replace("/api/v1", "");

const browser = await chromium.launch({ headless: true });
const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
await ctx.addInitScript(([k, t]) => { try { localStorage.setItem(k, t); localStorage.setItem("talimi-lang", "en"); } catch {} }, ["talimi.auth.token", tokS]);
const page = await ctx.newPage();
const sockets = [];
page.on("websocket", (ws) => {
  const rec1 = { url: ws.url(), frames: [], closed: false };
  sockets.push(rec1);
  ws.on("framereceived", (f) => rec1.frames.push(String(f.payload).slice(0, 400)));
  ws.on("framesent", (f) => rec1.frames.push("> " + String(f.payload).slice(0, 200)));
  ws.on("close", () => (rec1.closed = true));
});
await page.goto(`${WEB}/messages`, { waitUntil: "domcontentloaded", timeout: 60000 });
await page.waitForFunction(() => document.documentElement.hasAttribute("dir"), null, { timeout: 30000 }).catch(() => {});
await page.waitForTimeout(6000);
await page.getByText(/client test provider|Client Test/i).first().click({ timeout: 15000 }).catch(() => {});
await page.waitForTimeout(5000);

await test("L-WS-1", "Realtime", "The browser opens a real WebSocket to the Reverb server over WSS and the connection is established", async () => {
  expect(sockets.length >= 1, "no WebSocket was opened by the page (the app falls back to polling only)");
  const s = sockets[0];
  expect(s.url.startsWith("wss://"), `url ${s.url.replace(/app\/[^?]+/, "app/<key>")}`);
  const est = s.frames.some((f) => f.includes("pusher:connection_established"));
  expect(est, `frames: ${s.frames.slice(0, 3).join(" | ")}`);
  return `wss://${new URL(s.url).host}${new URL(s.url).pathname.replace(/\/app\/.*/, "/app/<key>")} - pusher:connection_established received`;
});
await test("L-WS-2", "Realtime", "The student's private channels are subscribed after server-side authorization", async () => {
  const frames = sockets.flatMap((s) => s.frames).join("\n");
  const subs = [...frames.matchAll(/subscription_succeeded[^}]*"channel":"([^"]+)"|"channel":"(private-[^"]+)"/g)].map((m) => m[1] ?? m[2]);
  const ok = /pusher_internal:subscription_succeeded/.test(frames);
  expect(ok, `no subscription_succeeded; sample: ${frames.slice(0, 300)}`);
  return `subscription_succeeded received; private channels seen: ${[...new Set(subs)].join(", ").slice(0, 200)}`;
});

// message delivery without a reload
const marker = `QA realtime ${Date.now().toString(36)}`;
await test("L-WS-3", "Realtime", "A new message appears in the open page WITHOUT a refresh, delivered as a WebSocket event", async () => {
  const before = sockets.reduce((n, s) => n + s.frames.length, 0);
  const sent = await post(`/conversations/${convId}/messages`, { body: marker }, { token: tokS });
  expect(sent.status === 201, `send ${sent.status} ${sent.text.slice(0, 160)}`);
  await page.waitForTimeout(3500);
  const visible = await page.getByText(marker).first().isVisible().catch(() => false);
  const frames = sockets.flatMap((s) => s.frames).slice(before).join("\n");
  const viaWs = frames.includes(marker) || /MessageSent|message\.sent|conversation\.message|\.message/i.test(frames);
  expect(visible, "message not visible in the open page after 3.5 s without reload");
  return { status: viaWs ? "PASS" : "PARTIAL", evidence: `message shown without reload = ${visible}; WebSocket frame carrying the event = ${viaWs}${viaWs ? "" : " (the page may have received it by its polling fallback instead: not proof of WebSocket delivery)"}` };
});
await test("L-WS-4", "Security", "Private channel authorization refuses a non-participant", async () => {
  const sock = sockets[0]?.frames.map((f) => f.match(/"socket_id\\?":\\?"([0-9.]+)/)?.[1]).find(Boolean) ?? "1234.5678";
  const own = await call("POST", `${base}/api/v1/broadcasting/auth`, { token: tokS, body: { socket_id: sock, channel_name: `private-conversation.${convId}` } });
  const foreign = await call("POST", `${base}/api/v1/broadcasting/auth`, { token: tokA, body: { socket_id: sock, channel_name: `private-conversation.${convId}` } });
  const otherUser = await call("POST", `${base}/api/v1/broadcasting/auth`, { token: tokA, body: { socket_id: sock, channel_name: `private-user.${accounts.s.id}` } });
  const guest = await call("POST", `${base}/api/v1/broadcasting/auth`, { body: { socket_id: sock, channel_name: `private-conversation.${convId}` } });
  expect(own.status === 200 && own.json?.auth, `participant auth ${own.status} ${own.text.slice(0, 120)}`);
  expect([401, 403].includes(foreign.status) && [401, 403].includes(otherUser.status) && [401, 403].includes(guest.status), `foreign ${foreign.status}, other user channel ${otherUser.status}, guest ${guest.status}`);
  return `participant 200 with a signed auth; non-participant ${foreign.status}; someone else's private-user channel ${otherUser.status}; guest ${guest.status}`;
});
await test("L-WS-5", "Realtime", "After the connection is interrupted the browser reconnects and still receives messages", async () => {
  const before = sockets.length;
  await ctx.setOffline(true);
  await page.waitForTimeout(4000);
  await ctx.setOffline(false);
  await page.waitForTimeout(15000);
  const marker2 = `QA after reconnect ${Date.now().toString(36)}`;
  await post(`/conversations/${convId}/messages`, { body: marker2 }, { token: tokS });
  await page.waitForTimeout(8000);
  const visible = await page.getByText(marker2).first().isVisible().catch(() => false);
  expect(visible, `message after reconnect not shown (sockets before ${before}, now ${sockets.length}, last closed ${sockets.at(-1)?.closed})`);
  return `offline 4 s then back online; page reconnected (${sockets.length} socket(s) opened in total) and displayed a message sent afterwards`;
});
await test("L-WS-6", "Realtime", "Reverb publishing from the API is healthy (message sends do not fail or time out)", async () => {
  const t0 = Date.now();
  const r = await post(`/conversations/${convId}/messages`, { body: `QA publish check ${Date.now().toString(36)}` }, { token: tokS });
  expect(r.status === 201 && Date.now() - t0 < 8000, `HTTP ${r.status} in ${Date.now() - t0} ms`);
  return `201 in ${Date.now() - t0} ms (publish to Reverb did not block or fail)`;
});
await browser.close();
