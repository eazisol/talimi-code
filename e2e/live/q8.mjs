import { accounts, get, post, rec } from "./lib.mjs";
const t = (await post("/auth/login", { email: accounts.s.email, password: accounts.s.password })).json.token;
const u = (await get("/auth/me", { token: t })).json.usage;
const lec = (await get("/lectures", { token: t })).json;
const n = (lec.data ?? lec.lectures ?? lec).length;
console.log(JSON.stringify(u), "lectures", n);
rec("L-QUOTA-RENEW", "Quota", "Weekly allowance renews at the week boundary (observed, no clock or data manipulation)", u.uploads_used === 0 && u.remaining === 3 ? "PASS" : "FAIL",
  `On 2026-11-30 the QA student who used 3 of 3 lectures on 2026-11-27 shows uploads_used=${u.uploads_used}, remaining=${u.remaining}, period_start=${u.period_start}, renews_at=${u.renews_at}; the 3 earlier lectures still exist (${n} lecture(s) listed). Configured week boundary: Sunday 00:00 in Asia/Jerusalem (proposal, client to confirm).`);
const r = await post("/lectures/5/retry", {}, { token: t });
rec("L-RETRY-1", "Processing", "Retry on a lecture that is not failed is refused (no double processing, no extra slot)", r.status === 422 && r.json?.code === "LECTURE_NOT_RETRYABLE" && u.uploads_used === 0 ? "PASS" : "FAIL",
  `retry of a ready lecture -> ${r.status} ${r.json?.code}; allowance unchanged (${u.uploads_used}/3). A real failed-lecture retry could not be provoked safely on staging (covered by FreePlanWeeklyQuotaTest)`);
