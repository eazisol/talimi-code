// Phase 3F: independent Reverb check with two QA accounts. Node WebSocket (pusher protocol), no browser, no polling fallback.
import { readFileSync } from "node:fs";
import { API, accounts, get, post, call } from "./lib.mjs";
const key = process.env.LIVE_REVERB_KEY ?? readFileSync(".work/probe-ws.mjs", "utf8").match(/app\/([0-9a-f]{20,})\?/)[1]; // public client key of the staging Reverb app
const base = API.replace("/api/v1", "");
const L = async (k) => (await post("/auth/login", { email: accounts[k].email, password: accounts[k].password })).json.token;
const ts = await L("s"), tp = await L("p");
const convs = (await get("/conversations", { token: ts })).json; const list = convs.data ?? convs;
// a conversation between student s and provider p
let conv = null;
for (const c of list) { const g = await get(`/conversations/${c.id}`, { token: tp }); if (g.status === 200) { conv = c; break; } }
console.log("conversation shared by s and p:", conv?.id ?? "none");
if (!conv) process.exit(0);
const ws = new WebSocket(`wss://api-staging.talimi.co/app/${key}?protocol=7&client=js&version=8`, { headers: { Origin: "https://staging.talimi.co" } });
const events = []; let socketId = null; ws.onopen = () => console.log("open"); ws.onerror = (e) => console.log("error", e.message ?? e.type); ws.onclose = (e) => console.log("close", e.code, e.reason);
const t0 = Date.now();
ws.onmessage = async (e) => { console.log("raw", String(e.data).slice(0, 120).replace(/"auth":"[^"]+"/, "auth"));
  const m = JSON.parse(e.data);
  if (m.event === "pusher:connection_established") {
    socketId = JSON.parse(m.data).socket_id;
    const a = await call("POST", `${base}/api/v1/broadcasting/auth`, { token: ts, body: { socket_id: socketId, channel_name: `private-conversation.${conv.id}` } });
    console.log("auth", a.status);
    ws.send(JSON.stringify({ event: "pusher:subscribe", data: { auth: a.json.auth, channel: `private-conversation.${conv.id}` } }));
  } else if (m.event === "pusher_internal:subscription_succeeded") {
    console.log("subscribed after", Date.now() - t0, "ms");
    setTimeout(async () => {
      const sent = Date.now(); const marker = "QA ws probe " + sent.toString(36); globalThis.marker = marker; globalThis.sentAt = sent; // set BEFORE the POST: the event can arrive before the response
      const r = await post(`/conversations/${conv.id}/messages`, { body: marker }, { token: tp });
      console.log("provider send", r.status, "in", Date.now() - sent, "ms");
          }, 500);
  } else if (!m.event.startsWith("pusher:")) {
    events.push({ event: m.event, at: Date.now(), hasMarker: String(m.data).includes(globalThis.marker ?? "@@") });
  }
};
await new Promise((r) => setTimeout(r, 15000));
const hit = events.find((e) => e.hasMarker);
console.log("(marker and start time are set before the POST, so the latency is measured from the request start)");
console.log("events:", events.map((e) => e.event).join(","), "| marker event latency ms:", hit ? hit.at - globalThis.sentAt : "NONE");
ws.close();
