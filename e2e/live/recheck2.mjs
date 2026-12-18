import { accounts, call, expect, post, test } from "./lib.mjs";
const tok = (await post("/auth/login", { email: accounts.h.email, password: accounts.h.password })).json.token;
const doc = JSON.parse((await import("node:fs")).readFileSync(".work/doc-ids.json", "utf8"));
for (let i = 1; i <= 3; i++) {
  const t0 = Date.now();
  const r = await call("POST", "/ask", { token: tok, body: { summary_id: doc.pdf.summary, question: `Which organelle produces most of the ATP according to my notes? (attempt ${i})` }, timeout: 170000 });
  console.log(`attempt ${i}: HTTP ${r.status} in ${Math.round((Date.now() - t0) / 1000)}s; mentions mitochondri: ${/mitochond/i.test(r.text)}; ${r.text.slice(0, 120).replace(/\s+/g, " ")}`);
}
