import { accounts, expect, get, post, test } from "./lib.mjs";
const tok = (await post("/auth/login", { email: accounts.s.email, password: accounts.s.password })).json.token;
await test("L-AI-3", "AI summary", "Real AI summary is produced for audio lecture 3", async () => {
  const r = (await get("/lectures/7", { token: tok })).json;
  const l = r.lecture ?? r.data ?? r;
  expect(l.status === "ready", `status ${l.status} ${l.failure_reason ?? ""}`);
  const sid = l.summary?.id ?? l.summary_id;
  const s = (await get(`/summaries/${sid}`, { token: tok })).json;
  const txt = String((s.summary ?? s.data ?? s).content_markdown ?? "");
  expect(txt.length > 200 && /binary search|logarithm|sorted/i.test(txt), `${txt.length} chars; topic missing`);
  return `lecture ready; summary ${sid} (${txt.length} chars) mentions the topic (earlier check lost to a client-side 'fetch failed')`;
});
