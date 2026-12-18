// Suite 16f: after the slot started - provider completes; materials share/revoke; two-way ratings; complaints; earnings + 5% commission.
import { readFileSync } from "node:fs";
import path from "node:path";
import { WORK, accounts, expect, get, post, put, test } from "./lib.mjs";
const login = async (a) => { const r = await post("/auth/login", { email: a.email, password: a.password }); return r.json?.token ?? r.json?.data?.token; };
const P = { token: await login(accounts.p) }, S = { token: await login(accounts.s) }, X = { token: await login(accounts.a) };
const st = JSON.parse(readFileSync(path.join(WORK, "p16.json"), "utf8")); const id = st.sessionId;
const M = (k) => `/sessions/${id}/materials/${k}`;
await test("L-P16-8", "Session lifecycle", "Student cannot complete; provider completes once the slot has started; rating prompts appear for both", async () => {
  const stu = await post(`/sessions/${id}`, { action: "complete" }, S); expect(stu.status === 403, `student complete ${stu.status}`);
  const c = await post(`/sessions/${id}`, { action: "complete" }, P); expect(c.status === 200, `complete ${c.status} ${c.text.slice(0, 200)}`);
  const again = await post(`/sessions/${id}`, { action: "complete" }, P); expect([409, 422].includes(again.status), `second complete ${again.status}`);
  const ps = await get("/ratings/pending", S), pp = await get("/ratings/pending", P);
  expect(JSON.stringify(ps.json).includes(`${id}`), `student has no pending rating prompt: ${JSON.stringify(ps.json).slice(0, 200)}`);
  expect(JSON.stringify(pp.json).includes(`${id}`), `provider has no pending rating prompt: ${JSON.stringify(pp.json).slice(0, 200)}`);
  return `student complete 403; provider complete 200; second complete ${again.status}; rating prompts for session ${id} shown to student and provider`;
});
await test("L-P16-9", "N-09 Materials", "Summary: save, share, student sees it, revoke hides it; stranger and other student never see it", async () => {
  const none = await get(M("summary"), S); expect([200, 403, 404, 405].includes(none.status), `probe ${none.status}`);
  const bad = await put(M("summary"), { summary_text: "x" }, P); expect(bad.status === 422, `short summary ${bad.status}`);
  const stuSave = await put(M("summary"), { summary_text: "QA student attempt" }, S); expect(stuSave.status === 403, `student save ${stuSave.status}`);
  const sv = await put(M("summary"), { summary_text: "QA meeting summary: topics covered A, B, C." }, P); expect(sv.status === 200, `save ${sv.status} ${sv.text.slice(0, 150)}`);
  const before = await get(`/sessions/${id}/materials`, S); expect(!JSON.stringify(before.json).includes("topics covered"), "summary visible before sharing");
  const sh = await post(`${M("summary")}/share`, {}, P); expect(sh.status === 200, `share ${sh.status}`);
  const after = await get(`/sessions/${id}/materials`, S); expect(JSON.stringify(after.json).includes("topics covered"), "student cannot see the shared summary");
  const other = await get(`/sessions/${id}/materials`, X); expect([403, 404].includes(other.status), `other student ${other.status}`);
  const notif = await get("/notifications", S); expect(/session\.material_shared/.test(JSON.stringify(notif.json)), "no share notification for the student");
  const rv = await post(`${M("summary")}/revoke`, {}, P); expect(rv.status === 200, `revoke ${rv.status}`);
  const gone = await get(`/sessions/${id}/materials`, S); expect(!JSON.stringify(gone.json).includes("topics covered"), "summary still visible after revoke");
  const re = await post(`${M("summary")}/share`, {}, P); expect(re.status === 200, `re-share ${re.status}`);
  return "short text 422; student save 403; hidden until shared; shared -> visible + notification; other student 403/404; revoked -> hidden; re-share works";
});
await test("L-P16-10", "N-09 Materials", "Recording: needs consent and a public https link; share both-or-neither works; revoke hides", async () => {
  const noConsent = await put(M("recording"), { recording_url: "https://example.com/rec/qa" }, P); expect(noConsent.status === 422, `no consent ${noConsent.status}`);
  const http = await put(M("recording"), { recording_url: "http://example.com/rec", consent_confirmed: true }, P); expect(http.status === 422, `http ${http.status}`);
  const ip = await put(M("recording"), { recording_url: "https://127.0.0.1/rec", consent_confirmed: true }, P); expect(ip.status === 422, `loopback ${ip.status}`);
  const local = await put(M("recording"), { recording_url: "https://printer.local/rec", consent_confirmed: true }, P); expect(local.status === 422, `.local ${local.status}`);
  const shareFirst = await post(`${M("recording")}/share`, {}, P); expect(shareFirst.status === 422, `share before save ${shareFirst.status}`);
  const ok = await put(M("recording"), { recording_url: "https://example.com/rec/qa-lifecycle", consent_confirmed: true }, P); expect(ok.status === 200, `save ${ok.status} ${ok.text.slice(0, 150)}`);
  const hidden = await get(`/sessions/${id}/materials`, S); expect(!JSON.stringify(hidden.json).includes("qa-lifecycle"), "recording visible before share");
  const sh = await post(`${M("recording")}/share`, {}, P); expect(sh.status === 200, `share ${sh.status}`);
  const vis = await get(`/sessions/${id}/materials`, S); const t = JSON.stringify(vis.json); expect(t.includes("qa-lifecycle") && t.includes("topics covered"), "student should see both summary and recording");
  const rv = await post(`${M("recording")}/revoke`, {}, P); expect(rv.status === 200, `revoke ${rv.status}`);
  const fin = JSON.stringify((await get(`/sessions/${id}/materials`, S)).json); expect(!fin.includes("qa-lifecycle") && fin.includes("topics covered"), "revoking the recording must leave the summary shared");
  return "no consent/http/loopback/.local all 422; share before save 422; hidden until shared; both visible; revoking recording leaves summary shared (independent control)";
});
await test("L-P16-11", "N-07 Ratings", "Two-way ratings: student rates provider (public aggregate); provider rates student (private to authorized providers/admin)", async () => {
  const rv = await post(`/sessions/${id}/review`, { rating: 5, recommend: true, comment: "QA review: clear session", tags: ["clear"] }, S); expect([200, 201].includes(rv.status), `review ${rv.status} ${rv.text.slice(0, 200)}`);
  const bad = await post(`/sessions/${id}/review`, { rating: 9 }, S); expect(bad.status === 422, `rating 9 ${bad.status}`);
  const pub = await get(`/mentors/${st.slug}/reviews`); expect(JSON.stringify(pub.json).includes("QA review: clear session"), "student review missing from public provider reviews");
  const stuRates = await post(`/sessions/${id}/student-rating`, { rating: 4, comment: "QA private rating of student" }, S); expect([403, 404].includes(stuRates.status), `student writing provider->student ${stuRates.status}`);
  const pr = await post(`/sessions/${id}/student-rating`, { rating: 4, comment: "QA private rating of student" }, P); expect([200, 201].includes(pr.status), `provider rating ${pr.status} ${pr.text.slice(0, 150)}`);
  const badP = await post(`/sessions/${id}/student-rating`, { rating: 0 }, P); expect(badP.status === 422, `rating 0 ${badP.status}`);
  const seeS = await get(`/sessions/${id}/student-rating`, S); expect(!JSON.stringify(seeS.json).includes("QA private rating"), `student can read the provider's rating: ${seeS.status}`);
  const seeX = await get(`/sessions/${id}/student-rating`, X); expect(!JSON.stringify(seeX.json).includes("QA private rating"), "other student can read it");
  const seeP = await get(`/mentor/students/${accounts.s.id}/ratings`, P); expect(JSON.stringify(seeP.json).includes("QA private rating"), "provider cannot read their own rating");
  const pubAll = JSON.stringify((await get(`/mentors/${st.slug}`)).json) + JSON.stringify(pub.json); expect(!pubAll.includes("QA private rating"), "provider->student rating leaked publicly");
  const ps = await get("/ratings/pending", S), pp = await get("/ratings/pending", P);
  expect(!JSON.stringify(ps.json).includes(`"session_id":${id}`) , "student prompt remains after rating"); expect(!JSON.stringify(pp.json).includes(`"session_id":${id}`), "provider prompt remains after rating");
  return "student review 201 and public; rating 9/0 422; student cannot write/see provider->student; other student cannot see; authorized provider can; not public; prompts cleared after rating";
});
await test("L-P16-12", "N-08 Complaints", "Private complaints after a shared session in both directions; hidden from the other party and public", async () => {
  const a = await post("/feedback", { message: "QA complaint student about provider (private)", about_user_id: accounts.p.id, anonymous: false }, S); expect([200, 201].includes(a.status), `student complaint ${a.status} ${a.text.slice(0, 150)}`);
  const b = await post("/feedback", { message: "QA complaint provider about student (private)", about_user_id: accounts.s.id, anonymous: false }, P); expect([200, 201].includes(b.status), `provider complaint ${b.status} ${b.text.slice(0, 150)}`);
  const c = await post("/feedback", { message: "QA complaint stranger", about_user_id: accounts.p.id }, X); expect(c.status === 422, `no shared session ${c.status}`);
  const pubs = JSON.stringify((await get(`/mentors/${st.slug}/reviews`)).json); expect(!pubs.includes("QA complaint"), "complaint public");
  const notifP = JSON.stringify((await get("/notifications", P)).json); expect(!notifP.includes("QA complaint student about provider"), "provider notified of the complaint text");
  return "student->provider 201; provider->student 201; stranger 422; absent from public reviews; complained-about party's notifications do not carry the text";
});
await test("L-P16-13", "N-03 Earnings", "Provider earnings: effective commission is 5% and figures come from the API", async () => {
  const e = await get("/mentor/earnings/summary", P); expect(e.status === 200, `summary ${e.status}`); const t = JSON.stringify(e.json);
  const rate = e.json.data?.fee_rate ?? e.json.fee_rate ?? /"fee_rate":([0-9.]+)/.exec(t)?.[1]; expect(Number(rate) === 0.05, `fee_rate ${rate}: ${t.slice(0, 300)}`);
  const stu = await get("/mentor/earnings/summary", S); expect(stu.status === 403, `student earnings ${stu.status}`);
  return `fee_rate ${rate} (5%); student 403; summary ${t.slice(0, 220)}`;
});
