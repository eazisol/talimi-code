const url = "wss://api-staging.talimi.co/app/qa-probe-not-a-real-key?protocol=7&client=js&version=8.4.0&flash=false";
const t0 = Date.now();
await new Promise((resolve) => {
  const ws = new WebSocket(url);
  const timer = setTimeout(() => { console.log("timeout, state", ws.readyState); try { ws.close(); } catch {} resolve(); }, 15000);
  ws.onopen = () => console.log("TLS+Upgrade OK in", Date.now() - t0, "ms (HTTP 101 over wss through IIS/ARR)");
  ws.onmessage = (e) => { console.log("server frame:", String(e.data).slice(0, 200)); };
  ws.onerror = (e) => console.log("error", e.message ?? "");
  ws.onclose = (e) => { console.log("closed", e.code, e.reason); clearTimeout(timer); resolve(); };
});
