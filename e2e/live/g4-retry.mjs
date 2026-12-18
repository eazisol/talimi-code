// Retries each previously failed (quota_exhausted) QA lecture ONCE through the real retry endpoint, then waits for the outcome.
import { accounts, get, post, sleep } from "./lib.mjs";
const tags = process.argv.slice(2);
for (const tag of tags) {
  const a = accounts[tag];
  const t = (await post("/auth/login", { email: a.email, password: a.password })).json.token;
  const list = (await get("/lectures", { token: t })).json.data.filter((l) => l.status === "failed" && l.can_retry);
  for (const l of list) {
    const r = await post(`/lectures/${l.id}/retry`, {}, { token: t });
    console.log(tag, l.id, "retry ->", r.status, r.text.slice(0, 120));
    for (let i = 0; i < 60; i++) {
      await sleep(10000);
      const s = (await get(`/lectures/${l.id}`, { token: t })).json;
      const x = s.lecture ?? s.data ?? s;
      if (["ready", "failed"].includes(x.status)) { console.log(tag, l.id, "final", x.status, x.failure_code ?? ""); break; }
    }
  }
}
