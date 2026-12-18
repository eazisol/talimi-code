import { writeFileSync } from "node:fs";
import { accounts, call, post } from "./lib.mjs";
const tok = (await post("/auth/login", { email: accounts.h.email, password: accounts.h.password })).json.token;
const doc = JSON.parse((await import("node:fs")).readFileSync(".work/doc-ids.json", "utf8"));
for (let i = 1; i <= 4; i++) {
  const t0 = Date.now();
  const r = await call("POST", "/ask", { token: tok, body: { summary_id: doc.pdf.summary, question: `Give one exam tip from my notes (try ${i}).` }, timeout: 175000 });
  const secs = Math.round((Date.now() - t0) / 1000);
  const m = r.text.match(/HTTP Error [0-9.]+[^<]*|<h2>[^<]*<\/h2>|<h3>[^<]*<\/h3>|Module[^<]*|Error Code[^<]*|Notification[^<]*|Handler[^<]*/g);
  console.log(`try ${i}: HTTP ${r.status} in ${secs}s ${r.status === 200 ? "ok" : (m ?? []).slice(0, 6).join(" | ")}`);
  if (r.status !== 200) writeFileSync(`.work/ask-500-${i}.html`, r.text);
}
