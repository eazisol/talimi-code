// Suite 3: documents (PDF / text / manual), summary editor persistence, images, PDF export, sharing, courses/folders,
// study tools and contextual Ask AI (real Gemini). Accounts: h (documents, editor), s (summaries from suite 2).
import { existsSync, readFileSync } from "node:fs";
import path from "node:path";
import { WORK, accounts, call, del, expect, get, post, put, rec, sleep, test } from "./lib.mjs";

const login = async (k) => (await post("/auth/login", { email: accounts[k].email, password: accounts[k].password })).json.token;
const tokH = await login("h");
const tokS = await login("s");
const ids = existsSync(path.join(WORK, "ids.json")) ? JSON.parse(readFileSync(path.join(WORK, "ids.json"), "utf8")) : {};
const blob = (n, type) => new Blob([readFileSync(path.join(WORK, n))], { type });

async function docUpload(token, source_type, n, type, extra = {}) {
  const f = new FormData();
  f.append("source_type", source_type);
  if (n) f.append("file", blob(n, type), n);
  if (extra.body) f.append("body", extra.body);
  f.append("title", extra.title ?? n ?? "Manual notes");
  f.append("course_name", "QA Documents");
  f.append("language", "en");
  return call("POST", "/documents", { token, form: f, timeout: 120000 });
}
async function waitReady(token, id, ms = 360000) {
  const t0 = Date.now();
  let l;
  while (Date.now() - t0 < ms) {
    const r = (await get(`/lectures/${id}`, { token })).json;
    l = r?.lecture ?? r?.data ?? r;
    if (["ready", "failed"].includes(l?.status)) return { l, secs: Math.round((Date.now() - t0) / 1000) };
    await sleep(8000);
  }
  return { l, secs: Math.round((Date.now() - t0) / 1000), timeout: true };
}
const summaryOf = async (token, l) => {
  const sid = l.summary?.id ?? l.summary_id;
  const r = (await get(`/summaries/${sid}`, { token })).json;
  return { sid, s: r.summary ?? r.data ?? r };
};

// ------------------------------------------------------------------ documents -> AI summaries
const doc = {};
for (const [tag, type, n, mime, kw, extra] of [
  ["pdf", "pdf", "notes.pdf", "application/pdf", /mitochond|ATP|Krebs/i, {}],
  ["txt", "text", "notes.txt", "text/plain", /demand|supply|equilibrium/i, {}],
  ["md", "text", "notes.md", "text/markdown", /alkane|alkene|functional group|isomer/i, {}],
  ["manual", "manual", null, null, /photosynthesis|energy|plant/i, { body: "Plants convert light energy into chemical energy during photosynthesis. Chlorophyll in chloroplasts absorbs light, and the plant produces glucose and releases oxygen." }],
]) {
  await test(`L-DOC-${tag.toUpperCase()}`, "Documents", `${tag.toUpperCase()} upload becomes a real AI summary`, async () => {
    const r = await docUpload(tokH, type, n, mime, extra);
    expect([200, 201, 202].includes(r.status), `HTTP ${r.status} ${r.text.slice(0, 250)}`);
    const lec = r.json.lecture ?? r.json.data ?? r.json;
    const { l, secs, timeout } = await waitReady(tokH, lec.id);
    expect(!timeout, `still ${l?.status} after ${secs}s`);
    expect(l.status === "ready", `status ${l.status}: ${l.failure_reason ?? ""}`);
    const { sid, s } = await summaryOf(tokH, l);
    const txt = String(s.content_markdown ?? s.content_html ?? "");
    expect(txt.length > 150 && kw.test(txt), `summary ${sid} ${txt.length} chars; topic missing`);
    doc[tag] = { lecture: lec.id, summary: sid };
    return `ready in ${secs}s; summary ${sid} (${txt.length} chars) reflects the document`;
  });
}
await test("L-DOC-NEG", "Documents", "Wrong file types and disguised files are refused cleanly", async () => {
  const f = new FormData();
  f.append("source_type", "pdf");
  f.append("file", new Blob(["this is not a pdf"], { type: "application/pdf" }), "fake.pdf");
  const fake = await call("POST", "/documents", { token: tokH, form: f });
  const g = new FormData();
  g.append("source_type", "text");
  g.append("file", new Blob([Buffer.from([0x4d, 0x5a, 0x90, 0, 3, 0, 0, 0])], { type: "application/x-msdownload" }), "tool.exe");
  const exe = await call("POST", "/documents", { token: tokH, form: g });
  expect(fake.status >= 400 && fake.status < 500 && exe.status >= 400 && exe.status < 500, `fake pdf ${fake.status}, exe ${exe.status}`);
  return `disguised PDF -> ${fake.status}, executable as text -> ${exe.status} (no 5xx)`;
});

// ------------------------------------------------------------------ editor persistence, images, PDF, sharing (summary of the PDF document)
const sid = doc.pdf?.summary ?? doc.txt?.summary;
if (sid) {
  const html = `<h3>QA edited summary</h3><p><mark style="background:#fde68a">Highlighted</mark> text with <strong>bold</strong> and water $H_2O$.</p><table><thead><tr><th>Stage</th><th>Output</th></tr></thead><tbody><tr><td>Krebs</td><td>ATP</td></tr></tbody></table><p dir="rtl">الميتوكوندريا هي مصنع الطاقة في الخلية</p>`;
  await test("L-EDIT-1", "Editor", "Edited HTML (highlight, table, formula, RTL text) is saved and returned unchanged after reload", async () => {
    const r = await put(`/summaries/${sid}`, { title: "QA edited summary", content_html: html }, { token: tokH });
    expect(r.status === 200, `PUT ${r.status} ${r.text.slice(0, 200)}`);
    const back = (await get(`/summaries/${sid}`, { token: tokH })).json;
    const s = back.summary ?? back.data ?? back;
    const h = String(s.content_html ?? "");
    expect(/<table/.test(h) && /<mark/.test(h) && /H_2O|<sub>/.test(h) && /الميتوكوندريا/.test(h), `reloaded html lost parts: ${h.slice(0, 200)}`);
    expect(s.title === "QA edited summary", `title ${s.title}`);
    return "highlight, table, formula and Arabic text all present after a fresh GET; title saved";
  });
  await test("L-EDIT-2", "Security", "Hostile HTML is sanitised on save (script, event handlers, javascript: links)", async () => {
    const evil = `<p onclick="alert(1)">x<script>alert(2)</script><a href="javascript:alert(3)">l</a><img src=x onerror=alert(4)></p>`;
    const r = await put(`/summaries/${sid}`, { content_html: evil }, { token: tokH });
    const back = (await get(`/summaries/${sid}`, { token: tokH })).json;
    const h = String((back.summary ?? back.data ?? back).content_html ?? "");
    expect(r.status === 200 && !/<script|onclick|onerror|javascript:/i.test(h), `stored: ${h.slice(0, 200)}`);
    await put(`/summaries/${sid}`, { content_html: html }, { token: tokH });
    return `script/onclick/onerror/javascript: removed; stored: ${h.slice(0, 120)}`;
  });
  await test("L-IMG-1", "Images", "Image upload is private: stored behind a signed URL, hostile uploads refused", async () => {
    const png = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==", "base64");
    const f = new FormData();
    f.append("image", new Blob([png], { type: "image/png" }), "dot.png");
    const r = await call("POST", `/summaries/${sid}/images`, { token: tokH, form: f });
    expect(r.status === 201 && r.json.url, `upload ${r.status} ${r.text.slice(0, 200)}`);
    const withSig = await fetch(r.json.url);
    const bare = await fetch(r.json.url.split("?")[0]);
    expect(withSig.status === 200 && /image/.test(withSig.headers.get("content-type") ?? ""), `signed url ${withSig.status}`);
    expect(bare.status === 403 || bare.status === 401 || bare.status === 404, `unsigned url -> ${bare.status} (must not be public)`);
    const svg = new FormData();
    svg.append("image", new Blob(['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'], { type: "image/svg+xml" }), "x.svg");
    const bad = await call("POST", `/summaries/${sid}/images`, { token: tokH, form: svg });
    expect(bad.status >= 400 && bad.status < 500, `svg upload -> ${bad.status}`);
    return `201 signed URL serves the image (200); the unsigned URL is ${bare.status}; SVG refused (${bad.status})`;
  });
  await test("L-PDF-1", "PDF", "PDF export is a real PDF with the environment's own address in the footer", async () => {
    const r = await call("GET", `/summaries/${sid}/pdf`, { token: tokH, raw: true, headers: { Accept: "application/pdf" } });
    expect(r.status === 200 && r.buf.subarray(0, 4).toString() === "%PDF", `status ${r.status}, starts ${r.buf.subarray(0, 8).toString()}`);
    const asText = r.buf.toString("latin1");
    const hasHost = /staging\.talimi\.co/.test(asText);
    const prod = /www\.talimi\.co/.test(asText);
    expect(!prod, "PDF footer carries the PRODUCTION address on staging");
    return { status: hasHost ? "PASS" : "PARTIAL", evidence: `valid PDF (${r.buf.length} bytes); contains staging.talimi.co = ${hasHost} (text streams may be compressed, so absence is not proof); no production address` };
  });
  await test("L-PDF-2", "Security", "PDF export of another student's summary is refused", async () => {
    const r = await call("GET", `/summaries/${sid}/pdf`, { token: tokS, raw: true });
    expect([403, 404].includes(r.status), `HTTP ${r.status}`);
    return `HTTP ${r.status}`;
  });
  await test("L-SHARE-1", "Sharing", "Share link works for anyone, then stops working after unsharing", async () => {
    const r = await post(`/summaries/${sid}/share`, {}, { token: tokH });
    expect(r.status === 200 || r.status === 201, `share ${r.status} ${r.text.slice(0, 200)}`);
    const tokenUrl = r.json.url ?? r.json.share_url ?? r.json.token ?? JSON.stringify(r.json);
    const token = (String(tokenUrl).match(/[A-Za-z0-9_-]{20,}/g) ?? []).pop();
    const open = await get(`/public/shared/${token}`);
    expect(open.status === 200, `public GET ${open.status}`);
    const stop = await del(`/summaries/${sid}/share`, { token: tokH });
    const gone = await get(`/public/shared/${token}`);
    expect(stop.status === 200 && gone.status === 404, `unshare ${stop.status}, afterwards ${gone.status}`);
    return "public GET 200 while shared; unshare 200; afterwards 404";
  });
} else {
  rec("L-EDIT-1", "Editor", "Summary editor persistence", "BLOCKED", "no document summary became ready, so the editor could not be exercised");
}

// ------------------------------------------------------------------ courses / folders / study tools / Ask AI (account h)
await test("L-ORG-1", "Study workspace", "Courses and folders: create, list, rename, move a summary, delete the empty ones", async () => {
  const c = await post("/courses", { name: "QA Course Live" }, { token: tokH });
  expect(c.status === 201 || c.status === 200, `course ${c.status} ${c.text.slice(0, 150)}`);
  const cid = (c.json.course ?? c.json.data ?? c.json).id;
  const f = await post("/folders", { name: "QA Folder Live" }, { token: tokH });
  expect(f.status === 201 || f.status === 200, `folder ${f.status} ${f.text.slice(0, 150)}`);
  const fid = (f.json.folder ?? f.json.data ?? f.json).id;
  const ren = await put(`/courses/${cid}`, { name: "QA Course Renamed" }, { token: tokH });
  const list = (await get("/courses", { token: tokH })).json;
  expect(ren.status === 200 && JSON.stringify(list).includes("QA Course Renamed"), `rename ${ren.status}`);
  if (sid) {
    const mv = await post(`/summaries/${sid}/move`, { course_id: cid }, { token: tokH });
    expect([200, 204].includes(mv.status), `move ${mv.status} ${mv.text.slice(0, 150)}`);
  }
  const rmF = await del(`/folders/${fid}`, { token: tokH });
  expect([200, 204].includes(rmF.status), `delete folder ${rmF.status}`);
  return `course ${cid} created/renamed${sid ? "/summary moved" : ""}; folder ${fid} created and deleted (own QA data only)`;
});
if (sid) {
  await test("L-STUDY-GLOSS", "Study tools", "Glossary generated by real AI from the summary and saved", async () => {
    const r = await post("/glossary/generate", { summary_id: sid, count: 5 }, { token: tokH });
    expect(r.status === 200 || r.status === 201, `generate ${r.status} ${r.text.slice(0, 250)}`);
    const list = (await get("/glossary", { token: tokH })).json;
    const n = (list.data ?? list.items ?? list).length ?? 0;
    expect(n >= 1, `glossary entries ${n}`);
    return `generated; ${n} glossary entries stored`;
  });
  await test("L-STUDY-QUIZ", "Study tools", "Quiz generated by real AI, taken, scored and stored", async () => {
    const r = await post("/quizzes", { summary_id: sid, count: 3 }, { token: tokH });
    expect([200, 201].includes(r.status), `create ${r.status} ${r.text.slice(0, 250)}`);
    const q = r.json.quiz ?? r.json.data ?? r.json;
    const qid = q.id;
    const detail = (await get(`/quizzes/${qid}`, { token: tokH })).json;
    const questions = (detail.quiz ?? detail.data ?? detail).questions ?? [];
    expect(questions.length >= 1, `questions ${questions.length}`);
    const answers = Object.fromEntries(questions.map((x, i) => [x.id ?? i, 0]));
    const at = await post(`/quizzes/${qid}/attempts`, { answers }, { token: tokH });
    expect([200, 201].includes(at.status), `attempt ${at.status} ${at.text.slice(0, 250)}`);
    return `quiz ${qid}: ${questions.length} questions; attempt stored (${at.text.slice(0, 120)})`;
  });
  await test("L-ASK-1", "Ask AI", "Contextual Ask AI answers from the selected summary (real Gemini)", async () => {
    const r = await post("/ask", { summary_id: sid, question: "Which organelle produces most of the ATP according to my notes?" }, { token: tokH });
    expect(r.status === 200, `ask ${r.status} ${r.text.slice(0, 250)}`);
    const a = JSON.stringify(r.json);
    expect(/mitochond/i.test(a), `answer does not use the summary context: ${a.slice(0, 250)}`);
    return `answered with context: ${a.slice(0, 200)}`;
  });
  await test("L-ASK-2", "Ask AI", "Follow-up thread, rewrite and graph actions respond; history is stored and private", async () => {
    const first = (await post("/ask", { summary_id: sid, question: "Summarise in one sentence." }, { token: tokH })).json;
    const hid = first.history_id ?? first.data?.history_id ?? first.id;
    const fu = await post("/ask", { summary_id: sid, question: "And why is oxygen important?", thread_id: hid }, { token: tokH });
    const rw = await post("/ask", { summary_id: sid, action: "rewrite", selection: "The mitochondrion makes ATP.", instruction: "Make it more formal.", question: "rewrite" }, { token: tokH });
    const gr = await post("/ask", { summary_id: sid, action: "graph" }, { token: tokH });
    const hist = await get(`/summaries/${sid}/ai-history`, { token: tokH });
    const other = await get(`/summaries/${sid}/ai-history`, { token: tokS });
    expect(fu.status === 200 && rw.status === 200 && gr.status === 200, `follow-up ${fu.status}, rewrite ${rw.status}, graph ${gr.status}`);
    expect(hist.status === 200 && [403, 404].includes(other.status), `history own ${hist.status}, other student ${other.status}`);
    return `thread/rewrite/graph 200; own history 200; other student ${other.status}; graph proposal: ${JSON.stringify(gr.json).slice(0, 140)}`;
  });
}
// ------------------------------------------------------------------ Ask AI on an unrelated / foreign summary
if (ids.sum1) {
  await test("L-ASK-SEC", "Security", "Ask AI refuses another student's summary id", async () => {
    const r = await post("/ask", { summary_id: ids.sum1, question: "What is this about?" }, { token: tokH });
    expect([403, 404].includes(r.status), `HTTP ${r.status} ${r.text.slice(0, 160)}`);
    return `HTTP ${r.status} (${r.json?.code ?? ""})`;
  });
}
console.log("doc ids", JSON.stringify(doc));
import("node:fs").then((fs) => fs.writeFileSync(path.join(WORK, "doc-ids.json"), JSON.stringify(doc)));
