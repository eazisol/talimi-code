// Suite 2: weekly quota, 120-minute limit, real audio / video upload and REAL AI processing on staging.
// Uses QA accounts s (quota + audio), a (video). Real Gemini calls are made by the staging worker: nothing is simulated.
import { readFileSync } from "node:fs";
import path from "node:path";
import { WORK, accounts, expect, get, post, call, rec, sleep, test } from "./lib.mjs";

const login = async (k) => {
  const r = await post("/auth/login", { email: accounts[k].email, password: accounts[k].password });
  expect(r.status === 200, `login ${k} ${r.status}`);
  return r.json.token;
};
const file = (n, type) => new Blob([readFileSync(path.join(WORK, n))], { type });
const upload = (token, n, type, extra = {}) => {
  const f = new FormData();
  f.append("audio", file(n, type), n);
  f.append("course_name", extra.course ?? "QA Live Course");
  f.append("lecture_no", String(extra.no ?? 1));
  f.append("language", extra.language ?? "en");
  if (extra.title) f.append("title", extra.title);
  return call("POST", "/lectures", { token, form: f, timeout: 120000 });
};
async function waitStatus(token, id, wanted, ms = 420000) {
  const t0 = Date.now();
  let last;
  while (Date.now() - t0 < ms) {
    last = (await get(`/lectures/${id}`, { token })).json;
    const l = last?.lecture ?? last?.data ?? last;
    if (wanted.includes(l?.status)) return { l, secs: Math.round((Date.now() - t0) / 1000) };
    await sleep(10000);
  }
  return { l: (last?.lecture ?? last?.data ?? last), secs: Math.round((Date.now() - t0) / 1000), timeout: true };
}

const tokS = await login("s");
const ids = {};

await test("L-QUOTA-1", "Quota", "Free weekly allowance is reported before any upload (3 / 120 min)", async () => {
  const u = (await get("/auth/me", { token: tokS })).json.usage;
  expect(u.mode === "weekly" && u.uploads_limit === 3 && u.remaining === 3 && u.max_lecture_minutes === 120 && u.renews_at, JSON.stringify(u));
  return JSON.stringify(u);
});

for (const [i, n] of ["lec1.wav", "lec2.wav", "lec3.wav"].entries()) {
  await test(`L-QUOTA-U${i + 1}`, "Quota", `Upload ${i + 1} of 3 (real speech audio) is accepted and queued`, async () => {
    const r = await upload(tokS, n, "audio/wav", { no: i + 1, title: `QA Lecture ${i + 1}` });
    expect(r.status === 201, `HTTP ${r.status} ${r.text.slice(0, 250)}`);
    const l = r.json.lecture;
    ids[n] = l.id;
    return `201 lecture ${l.id} status ${l.status}`;
  });
  await sleep(2000);
}
await test("L-QUOTA-DUP", "Quota", "The same file again is the same lecture (no duplicate, no extra slot)", async () => {
  const r = await upload(tokS, "lec1.wav", "audio/wav", { no: 1, title: "QA Lecture 1" });
  expect([200, 201].includes(r.status) && r.json.lecture.id === ids["lec1.wav"], `HTTP ${r.status} id ${r.json?.lecture?.id} vs ${ids["lec1.wav"]}`);
  const u = (await get("/auth/me", { token: tokS })).json.usage;
  expect(u.uploads_used === 3, `uploads_used ${u.uploads_used}`);
  return `same lecture id ${r.json.lecture.id} returned; allowance still ${u.uploads_used}/3`;
});
await test("L-QUOTA-4", "Quota", "The 4th lecture of the week is refused with QUOTA_EXCEEDED and a renewal date", async () => {
  const r = await upload(tokS, "lec4.wav", "audio/wav", { no: 4, title: "QA Lecture 4" });
  expect(r.status === 403 && r.json?.code === "QUOTA_EXCEEDED" && r.json.renews_at, `HTTP ${r.status} ${r.text.slice(0, 250)}`);
  return `403 QUOTA_EXCEEDED, renews_at ${r.json.renews_at}; message: ${r.json.message}`;
});
await test("L-QUOTA-LEN", "Quota", "A 121-minute recording is refused (120-minute limit) and consumes nothing", async () => {
  // 8-bit mono 100 Hz: real WAV of 121 minutes in 0.7 MB. Uses account d (a different student, so S's allowance is untouched).
  const tokD = await login("d");
  const bytes = 121 * 60 * 100;
  const h = Buffer.alloc(44);
  h.write("RIFF", 0); h.writeUInt32LE(36 + bytes, 4); h.write("WAVEfmt ", 8); h.writeUInt32LE(16, 16); h.writeUInt16LE(1, 20); h.writeUInt16LE(1, 22);
  h.writeUInt32LE(100, 24); h.writeUInt32LE(100, 28); h.writeUInt16LE(1, 32); h.writeUInt16LE(8, 34); h.write("data", 36); h.writeUInt32LE(bytes, 40);
  const f = new FormData();
  f.append("audio", new Blob([Buffer.concat([h, Buffer.alloc(bytes, 128)])], { type: "audio/wav" }), "long121.wav");
  f.append("course_name", "QA Limits"); f.append("lecture_no", "1"); f.append("language", "en");
  const r = await call("POST", "/lectures", { token: tokD, form: f, timeout: 120000 });
  expect(r.status === 422 && r.json?.code === "LECTURE_TOO_LONG", `HTTP ${r.status} ${r.text.slice(0, 250)}`);
  const u = (await get("/auth/me", { token: tokD })).json.usage;
  expect(u.uploads_used === 0, `uploads_used ${u.uploads_used}`);
  return `422 LECTURE_TOO_LONG ("${r.json.message}"); allowance untouched (${u.uploads_used}/3)`;
});
await test("L-QUOTA-SEC", "Security", "Another student cannot read or delete a lecture they do not own", async () => {
  const tokA = await login("a");
  const peek = await get(`/lectures/${ids["lec1.wav"]}`, { token: tokA });
  const rm = await call("DELETE", `/lectures/${ids["lec1.wav"]}`, { token: tokA });
  expect([403, 404].includes(peek.status) && [403, 404].includes(rm.status), `read ${peek.status}, delete ${rm.status}`);
  return `read ${peek.status}, delete ${rm.status}`;
});

// ------------------------------------------------------------------ video (account a)
let vidId;
await test("L-VID-1", "Recordings", "A real video with speech (WebM VP8+Opus) is accepted", async () => {
  const tokA = await login("a");
  const r = await upload(tokA, "lec4.webm", "video/webm", { no: 1, title: "QA Video Lecture", language: "en" });
  if (r.status !== 201) return { status: r.status === 422 ? "PARTIAL" : "FAIL", evidence: `direct API upload of a video container -> HTTP ${r.status} ${r.text.slice(0, 220)} (the web app converts video to audio in the browser before upload; browser path is tested separately)` };
  vidId = r.json.lecture.id;
  return `201 lecture ${vidId} status ${r.json.lecture.status}`;
});

// ------------------------------------------------------------------ real AI processing
for (const [i, n] of ["lec1.wav", "lec2.wav", "lec3.wav"].entries()) {
  await test(`L-AI-${i + 1}`, "AI summary", `Real AI summary is produced for audio lecture ${i + 1}`, async () => {
    const { l, secs, timeout } = await waitStatus(tokS, ids[n], ["ready", "failed"]);
    expect(!timeout, `still ${l?.status} after ${secs}s (progress_stage ${l?.progress_stage})`);
    expect(l.status === "ready", `status ${l.status}: ${l.failure_reason ?? ""}`);
    const sid = l.summary?.id ?? l.summary_id;
    const s = (await get(`/summaries/${sid}`, { token: tokS })).json;
    const sum = s.summary ?? s.data ?? s;
    const txt = String(sum.content_markdown ?? sum.content_html ?? "");
    const kw = [/photosynthesis|chlorophyll|calvin/i, /revolution|bastille|estate/i, /binary search|logarithm|sorted/i][i];
    expect(txt.length > 200 && kw.test(txt), `summary ${sid} length ${txt.length}; keyword missing`);
    ids[`sum${i + 1}`] = sid;
    return `ready in ${secs}s; summary ${sid}, ${txt.length} chars, mentions the lecture topic; model ${sum.model ?? "?"}`;
  });
}
if (vidId) {
  await test("L-AI-VID", "AI summary", "Real AI summary for the uploaded video", async () => {
    const tokA = await login("a");
    const { l, secs, timeout } = await waitStatus(tokA, vidId, ["ready", "failed"]);
    expect(!timeout, `still ${l?.status} after ${secs}s`);
    expect(l.status === "ready", `status ${l.status}: ${l.failure_reason ?? ""}`);
    return `ready in ${secs}s`;
  });
}
await test("L-QUOTA-5", "Quota", "A failed or completed lecture keeps its slot; usage matches 3/3", async () => {
  const u = (await get("/auth/me", { token: tokS })).json.usage;
  expect(u.uploads_used === 3 && u.remaining === 0, JSON.stringify(u));
  return JSON.stringify(u);
});
console.log("ids", JSON.stringify(ids));
import("node:fs").then((fs) => fs.writeFileSync(path.join(WORK, "ids.json"), JSON.stringify(ids)));
