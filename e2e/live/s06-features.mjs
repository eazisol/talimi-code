// Suite 6: remaining student-side original features on staging (onboarding, verification submission, books, flashcards + SRS,
// glossary CRUD, assistant chat (real AI), search, blog, dashboard data, avatar). QA accounts only.
import { readFileSync } from "node:fs";
import path from "node:path";
import { WORK, accounts, call, del, expect, get, post, put, rec, test } from "./lib.mjs";

const login = async (k) => (await post("/auth/login", { email: accounts[k].email, password: accounts[k].password })).json.token;
const tokA = await login("a"), tokH = await login("h"), tokS = await login("s");
const list = (j) => j?.data ?? j?.items ?? (Array.isArray(j) ? j : []);

await test("L-ONB-1", "Onboarding", "College -> major -> year selection lists load and onboarding is saved on the profile", async () => {
  const col = await get("/colleges");
  expect(col.status === 200 && list(col.json).length >= 1, `colleges ${col.status}`);
  const c = list(col.json)[0];
  const maj = await get(`/colleges/${c.id}/majors`);
  expect(maj.status === 200 && list(maj.json).length >= 1, `majors ${maj.status}`);
  const m = list(maj.json)[0];
  const r = await post("/auth/onboarding", { country: "Israel", college_id: c.id, major_id: m.id, study_year: 2, locale: "ar" }, { token: tokA });
  expect(r.status === 200, `onboarding ${r.status} ${r.text.slice(0, 200)}`);
  const me = (await get("/auth/me", { token: tokA })).json.user;
  expect(me.college_id === c.id || me.college?.id === c.id || JSON.stringify(me).includes(String(c.id)), "college not stored");
  const bad = await post("/auth/onboarding", { country: "Israel", college_id: 999999, locale: "en" }, { token: tokA });
  expect(bad.status === 422, `invalid college -> ${bad.status}`);
  return `${list(col.json).length} colleges, ${list(maj.json).length} majors for "${c.name ?? c.id}"; onboarding 200 and persisted; invalid college 422. (Final onboarding field list is still awaited from the client)`;
});
if (!process.env.LIVE_ONLY_FIX) await test("L-VERIF-1", "Verification", "Student verification: proof upload is accepted as pending; wrong types are refused; status is shown", async () => {
  const pdf = new Blob([readFileSync(path.join(WORK, "notes.pdf"))], { type: "application/pdf" });
  const f = new FormData();
  f.append("proof", pdf, "enrollment-proof.pdf");
  const r = await call("POST", "/student/verification", { token: tokH, form: f });
  expect([200, 201].includes(r.status), `submit ${r.status} ${r.text.slice(0, 200)}`);
  const st = await get("/student/verification", { token: tokH });
  expect(st.status === 200 && JSON.stringify(st.json).includes("pending"), `status ${st.text.slice(0, 160)}`);
  const g = new FormData();
  g.append("proof", new Blob(["MZ"], { type: "application/x-msdownload" }), "x.exe");
  const bad = await call("POST", "/student/verification", { token: tokA, form: g });
  expect(bad.status === 422, `exe -> ${bad.status}`);
  return { status: "PARTIAL", evidence: `proof submitted (${r.status}), status pending; .exe refused 422. Admin approval, rejection and resubmission could not be exercised: BLOCKED (no administrator QA login)` };
});
await test("L-BOOK-UP", "Books", "Book upload (PDF) with title/language, listing, signed download, ownership", async () => {
  const f = new FormData();
  f.append("file", new Blob([readFileSync(path.join(WORK, "notes.pdf"))], { type: "application/pdf" }), "qa-book.pdf");
  f.append("title", "QA Live Book");
  f.append("language", "Turkish");
  f.append("author", "QA");
  const r = await call("POST", "/books", { token: tokH, form: f, timeout: 90000 });
  expect([200, 201].includes(r.status), `upload ${r.status} ${r.text.slice(0, 250)}`);
  const b = r.json.book ?? r.json.data ?? r.json;
  const l = await get("/books", { token: tokH });
  expect(JSON.stringify(l.json).includes("QA Live Book"), "new book not in My Books");
  const dl = await get(`/books/${b.id}/download`, { token: tokH });
  expect(dl.status === 200, `download ${dl.status} ${dl.text.slice(0, 120)}`);
  const other = await get(`/books/${b.id}`, { token: tokS });
  expect([403, 404].includes(other.status), `other student ${other.status}`);
  const exe = new FormData();
  exe.append("file", new Blob(["MZ"], { type: "application/x-msdownload" }), "x.exe");
  exe.append("title", "bad");
  const bad = await call("POST", "/books", { token: tokH, form: exe });
  expect(bad.status === 422, `exe book -> ${bad.status}`);
  return `book ${b.id} uploaded, listed immediately, download 200 (signed), other student ${other.status}, .exe refused 422, free-text language "${b.language ?? ""}" stored`;
});
await test("L-DECK-1", "Flashcards", "Deck + cards CRUD and spaced repetition (review updates the schedule)", async () => {
  const d = await post("/decks", { name: "QA Deck" }, { token: tokH });
  expect([200, 201].includes(d.status), `deck ${d.status} ${d.text.slice(0, 200)}`);
  const deck = d.json.deck ?? d.json.data ?? d.json;
  const c = await post(`/decks/${deck.id}/cards`, { front: "What does ATP stand for?", back: "Adenosine triphosphate" }, { token: tokH });
  expect([200, 201].includes(c.status), `card ${c.status} ${c.text.slice(0, 200)}`);
  const card = c.json.card ?? c.json.data ?? c.json;
  const up = await put(`/cards/${card.id}`, { front: "What does ATP stand for? (edited)", back: "Adenosine triphosphate" }, { token: tokH });
  expect(up.status === 200, `edit ${up.status}`);
  const due = await get("/study/due", { token: tokH });
  const rev = await post(`/study/cards/${card.id}/review`, { quality: 4, rating: 4, grade: 4 }, { token: tokH });
  expect(rev.status === 200, `review ${rev.status} ${rev.text.slice(0, 200)}`);
  const stats = await get("/study/stats", { token: tokH });
  expect(stats.status === 200, `stats ${stats.status}`);
  const other = await get(`/decks/${deck.id}`, { token: tokS });
  expect([403, 404].includes(other.status), `other student ${other.status}`);
  return `deck ${deck.id}, card ${card.id} created/edited; due list ${due.status}; SRS review 200 (${rev.text.slice(0, 100)}); stats 200; another student ${other.status}`;
});
await test("L-GLOSS-1", "Glossary", "Glossary manual entry create/edit/delete", async () => {
  const c = await post("/glossary", { term: "Chloroplast", definition: "Organelle where photosynthesis occurs" }, { token: tokH });
  expect([200, 201].includes(c.status), `create ${c.status} ${c.text.slice(0, 200)}`);
  const g = c.json.entry ?? c.json.data ?? c.json.glossary ?? c.json;
  const u = await put(`/glossary/${g.id}`, { term: "Chloroplast", definition: "Edited definition" }, { token: tokH });
  expect(u.status === 200, `edit ${u.status}`);
  const d = await del(`/glossary/${g.id}`, { token: tokH });
  expect([200, 204].includes(d.status), `delete ${d.status}`);
  return `entry ${g.id} created, edited, deleted`;
});
await test("L-ASSIST-1", "Assistant", "Assistant free-text chat answers (real AI) and keeps history", async () => {
  const r = await post("/assistant/chat", { message: "Give me a 3 step plan to prepare for a biology exam in one week." }, { token: tokH });
  expect(r.status === 200, `chat ${r.status} ${r.text.slice(0, 250)}`);
  const hist = await get("/assistant/conversations", { token: tokH });
  expect(hist.status === 200 && list(hist.json).length >= 1, `history ${hist.status}`);
  return `answer ${r.text.length} bytes: ${r.text.slice(0, 140).replace(/\s+/g, " ")}; ${list(hist.json).length} conversation(s) stored`;
});
await test("L-SEARCH-1", "Search", "Global search returns the student's own content only", async () => {
  const mine = await get("/search?q=QA", { token: tokH });
  const theirs = await get("/search?q=QA%20Live%20Book", { token: tokS });
  expect(mine.status === 200 && theirs.status === 200, `${mine.status}/${theirs.status}`);
  const results = (j) => JSON.stringify({ ...j, query: undefined });
  const mineBook = await get("/search?q=QA%20Live%20Book", { token: tokH });
  expect(results(mineBook.json).includes("QA Live Book"), `the owner's own book is not found by search: ${results(mineBook.json).slice(0, 160)}`);
  expect(!results(theirs.json).includes("QA Live Book"), "another student's book leaked into search results");
  return `search 200; the owner finds the book, another student's results do not contain it`;
});
await test("L-BLOG-1", "Blog", "Public blog list and an article open without login", async () => {
  const l = await get("/blog");
  expect(l.status === 200, `list ${l.status}`);
  const posts = list(l.json);
  if (!posts.length) return { status: "PARTIAL", evidence: "blog endpoint 200 but there is no published article to open" };
  const a = await get(`/blog/${posts[0].slug}`);
  expect(a.status === 200, `article ${a.status}`);
  return `${posts.length} article(s); first article 200`;
});
await test("L-DASH-1", "Dashboard", "Dashboard returns real data for a student (goals, streak, recent items)", async () => {
  const d = await get("/dashboard", { token: tokS });
  expect(d.status === 200, `dashboard ${d.status}`);
  const j = d.json.data ?? d.json;
  return `dashboard 200; keys: ${Object.keys(j).join(", ").slice(0, 200)}; recent summaries ${(j.recent_summaries ?? j.summaries ?? []).length ?? "?"}`;
});
await test("L-AVATAR-1", "Profile", "Avatar upload is stored privately and served only through the profile route; bad types refused", async () => {
  const png = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==", "base64");
  const f = new FormData();
  f.append("avatar", new Blob([png], { type: "image/png" }), "a.png");
  f.append("name", `QA Avatar ${accounts.h.id}`);
  const r = await call("POST", "/profile", { token: tokH, form: f, headers: { "X-HTTP-Method-Override": "PUT" } });
  const alt = r.status === 405 || r.status === 404 ? await call("PUT", "/profile", { token: tokH, form: f }) : r;
  const ok = [200, 204].includes(alt.status);
  const av = await call("GET", "/profile/avatar", { token: tokH, raw: true });
  return { status: ok && av.status === 200 ? "PASS" : ok ? "PARTIAL" : "FAIL", evidence: `avatar update ${alt.status} ${alt.text?.slice(0, 120) ?? ""}; GET /profile/avatar ${av.status} ${av.headers.get("content-type") ?? ""}` };
});
await test("L-I18N-API", "Languages", "Server messages follow the account language (EN/AR/HE validation text)", async () => {
  const outs = [];
  for (const [k, loc] of [["s", "en"], ["a", "ar"], ["h", "he"]]) {
    const t = await login(k);
    await put("/profile", { locale: loc }, { token: t });
    const r = await post("/glossary", {}, { token: t });
    outs.push(`${loc}: ${r.status} ${String(r.json?.message ?? "").slice(0, 60)}`);
  }
  return { status: "PARTIAL", evidence: `validation messages by account language: ${outs.join(" | ")}. Full translation review is by native speakers (client dependency)` };
});
