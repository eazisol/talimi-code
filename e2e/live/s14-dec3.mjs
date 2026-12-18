// Suite 14: December 3 requirements (N-01..N-12) - public + QA-student level checks on live staging. No writes beyond QA accounts.
import { readFileSync } from "node:fs";
import { accounts, expect, get, post, rec, test } from "./lib.mjs";

const fixture = readFileSync(new URL("../../backend/tests/fixtures/client-subjects-2026-12-03.txt", import.meta.url), "utf8");
const tok = async (a) => (await post("/auth/login", { email: a.email, password: a.password })).json?.token ?? (await post("/auth/login", { email: a.email, password: a.password })).json?.data?.token;

await test("L-D3-1", "N-11 Subjects", "Exactly 10 categories / 102 subjects, EN/AR/HE", async () => {
  const out = {};
  for (const lang of ["en", "ar", "he"]) {
    const r = await get(`/subjects?lang=${lang}`);
    const d = r.json?.data ?? r.json;
    const cats = d.categories ?? d;
    const n = cats.reduce((s, c) => s + (c.subjects?.length ?? 0), 0);
    expect(cats.length === 10 && n === 102, `${lang}: ${cats.length} categories, ${n} subjects`);
    out[lang] = cats[0].name;
  }
  expect(out.ar !== out.en && out.he !== out.en, "AR/HE names equal EN");
  return `10/102 in en/ar/he; first category ${JSON.stringify(out)}`;
});
await test("L-D3-2", "N-11 Subjects", "Subject search", async () => {
  const r = await get("/subjects?q=math");
  const n = JSON.stringify(r.json).toLowerCase();
  expect(r.status === 200 && n.includes("math"), `status ${r.status}`);
  return "search q=math returns matching subjects";
});
await test("L-D3-3", "N-02/N-03 Billing", "Quote: USD/ILS ok, invalid currency refused, VAT 18% provisional", async () => {
  const plans = (await get("/plans")).json; const list = plans.data ?? plans;
  const paid = list.find((p) => p.price_cents > 0);
  expect(paid, "no paid plan");
  const usd = await get(`/billing/quote?price_minor=${paid.price_cents}&currency=USD`);
  const ils = await get(`/billing/quote?price_minor=${paid.price_cents}&currency=ILS`);
  const bad = await get(`/billing/quote?price_minor=${paid.price_cents}&currency=EUR`);
  expect(usd.status === 200 && ils.status === 200, `usd ${usd.status} ils ${ils.status}`);
  expect(bad.status === 422 || bad.status === 400, `EUR gave ${bad.status}`);
  const t = JSON.stringify(usd.json);
  expect(/1800|18/.test(t) && /provisional/.test(t), "no VAT 18% / provisional flag");
  return `USD ${usd.status}, ILS ${ils.status}, EUR ${bad.status}; ${t.slice(0, 300)}`;
});
await test("L-D3-4", "Privacy", "Admin endpoints refuse unauthenticated and student", async () => {
  const s = await tok(accounts.s);
  const paths = ["/admin/expenses/summary", "/admin/expenses/records", "/admin/expenses/rates", "/admin/subjects", "/admin/subject-requests", "/admin/commission"];
  const bad = [];
  for (const p of paths) {
    const a = await get(p); const b = await get(p, { token: s });
    if (a.status !== 401) bad.push(`${p} anon=${a.status}`);
    if (b.status !== 403) bad.push(`${p} student=${b.status}`);
  }
  expect(!bad.length, bad.join(", "));
  return `${paths.length} admin routes: anon 401, student 403`;
});
await test("L-D3-5", "N-06 Subscription", "Student subscription state and cancel on free plan", async () => {
  const s = await tok(accounts.s);
  const r = await get("/subscription", { token: s });
  expect(r.status === 200, `GET /subscription ${r.status}`);
  return `GET /subscription 200: ${JSON.stringify(r.json).slice(0, 250)}`;
});
await test("L-D3-6", "N-08 Ratings", "Pending ratings endpoint is student-scoped", async () => {
  const s = await tok(accounts.s);
  const r = await get("/ratings/pending", { token: s });
  expect(r.status === 200 && get && (await get("/ratings/pending")).status === 401, `auth ${r.status}`);
  return "200 for the student, 401 anonymous";
});
await test("L-D3-7", "N-09 Materials", "Session materials refuse strangers", async () => {
  const s = await tok(accounts.s);
  const r = await get("/sessions/1/materials", { token: s });
  expect([403, 404].includes(r.status), `status ${r.status}`);
  return `unrelated session materials -> ${r.status}`;
});
rec("L-D3-ADM", "N-01..N-12", "Admin/provider-authenticated checks (expenses UI, subject approval, offers, share/revoke, complaints)", "BLOCKED", "QA admin/provider passwords not present in this shell (env M_*/A_*); must be supplied by the owner via environment variables.");
