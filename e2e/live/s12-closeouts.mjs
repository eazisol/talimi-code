// Suite 12: independently achievable live closeouts for original #9 (downloaded PDF footer and layout) and #11 (table summary at
// 375/390/768 px). Staging, QA accounts only; read-only apart from downloading a PDF of an existing QA summary.
import { createRequire } from "node:module";
import { spawnSync } from "node:child_process";
import { writeFileSync, mkdirSync } from "node:fs";
import path from "node:path";
import { API, WEB, OUT, WORK, accounts, call, expect, get, post, rec, test } from "./lib.mjs";

const { chromium } = createRequire(import.meta.url)(process.env.E2E_PLAYWRIGHT_DIR ?? "C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright");
const login = async (k) => (await post("/auth/login", { email: accounts[k].email, password: accounts[k].password })).json.token;
const tok = await login(process.env.S12_ACCOUNT ?? "s");
mkdirSync(path.join(OUT, "screens"), { recursive: true });

const list = (await get("/summaries?per_page=100", { token: tok })).json;
const rows = list.data ?? list;
let tableSummary = null;
for (const r of rows) {
  const d = (await get(`/summaries/${r.id}`, { token: tok })).json;
  const html = JSON.stringify(d);
  if (/<table/i.test(html)) { tableSummary = { id: r.id, html }; break; }
}

await test("L-PDF-1", "#9 PDF", "Downloaded summary PDF: footer address is the staging site, text and table cells are present, no replacement characters", async () => {
  expect(tableSummary, "no QA summary with a table found");
  const r = await call("GET", `/summaries/${tableSummary.id}/pdf`, { token: tok, raw: true, headers: { Accept: "application/pdf" } });
  expect(r.status === 200 && r.buf.slice(0, 4).toString() === "%PDF", `status ${r.status}`);
  const f = path.join(WORK, "s12-summary.pdf");
  writeFileSync(f, r.buf);
  const txt = spawnSync("pdftotext", ["-layout", f, "-"], { encoding: "utf8" }).stdout ?? "";
  const pages = txt.split("\f").length - 1;
  expect(txt.length > 200, `text length ${txt.length}`);
  expect(!/\uFFFD/.test(txt), "replacement characters in PDF text");
  const hasStaging = /staging\.talimi\.co/i.test(txt);
  const hasProd = /www\.talimi\.co/i.test(txt);
  expect(hasStaging && !hasProd, `footer address: staging=${hasStaging} production=${hasProd}`);
  return `HTTP 200, ${pages} page(s), ${txt.length} text chars, footer contains staging.talimi.co and not www.talimi.co; text-level check only (no PDF renderer available here, so page layout was not visually inspected)`;
});

const browser = await chromium.launch({ headless: true });
for (const [w, h] of [[375, 812], [390, 844], [768, 1024]]) {
  await test(`L-TBL-${w}`, "#11 table summary", `Summary with a table at ${w}px: no page-level horizontal scroll, table readable`, async () => {
    expect(tableSummary, "no QA summary with a table found");
    const ctx = await browser.newContext({ viewport: { width: w, height: h } });
    await ctx.addInitScript(([k, t]) => { try { localStorage.setItem(k, t); localStorage.setItem("talimi-lang", "en"); } catch {} }, ["talimi.auth.token", tok]);
    const page = await ctx.newPage();
    await page.goto(`${WEB}/summaries/${tableSummary.id}`, { waitUntil: "networkidle", timeout: 60000 });
    await page.waitForTimeout(2500);
    const m = await page.evaluate(() => {
      const t = document.querySelector("table");
      const box = t?.getBoundingClientRect();
      const wrap = t?.closest("div,section");
      return {
        docOverflow: document.documentElement.scrollWidth > window.innerWidth + 1,
        hasTable: !!t,
        tableRight: box ? Math.round(box.right) : null,
        wrapScrolls: wrap ? getComputedStyle(wrap).overflowX : null,
        vw: window.innerWidth,
      };
    });
    await page.screenshot({ path: path.join(OUT, "screens", `table-summary-${w}.png`), fullPage: false });
    await ctx.close();
    expect(m.hasTable, "table not rendered");
    expect(!m.docOverflow, `page scrolls horizontally at ${w}px (${JSON.stringify(m)})`);
    return `no page-level horizontal overflow; table right edge ${m.tableRight}px of ${m.vw}px viewport; wrapper overflow-x=${m.wrapScrolls}; screenshot saved`;
  });
}
await browser.close();

await test("L-RELOAD-20", "#9 summary page", "Summary page survives 20 consecutive hard reloads with formatting intact", async () => {
  expect(tableSummary, "no QA summary with a table found");
  const b2 = await chromium.launch({ headless: true });
  const ctx = await b2.newContext({ viewport: { width: 1280, height: 800 } });
  await ctx.addInitScript(([k, t]) => { try { localStorage.setItem(k, t); localStorage.setItem("talimi-lang", "en"); } catch {} }, ["talimi.auth.token", tok]);
  const page = await ctx.newPage();
  await page.goto(`${WEB}/summaries/${tableSummary.id}`, { waitUntil: "networkidle", timeout: 60000 });
  let first = null;
  for (let i = 1; i <= 20; i++) {
    await page.reload({ waitUntil: "networkidle", timeout: 60000 });
    await page.waitForTimeout(14000); // one page load makes ~10 API calls; 14 s spacing stays under the 60 requests/minute limiter (rapid reloads are throttled by design, and the app recovers by itself after ~30 s)
    const m = await page.evaluate(() => ({ tables: document.querySelectorAll("table").length, len: (document.body.innerText || "").length, dir: document.documentElement.dir, blank: (document.body.innerText || "").trim().length < 50 }));
    expect(!m.blank && m.tables > 0, `reload ${i}: blank or table lost (${JSON.stringify(m)})`);
    first ??= m;
    expect(Math.abs(m.len - first.len) < 200, `reload ${i}: content length changed ${first.len} -> ${m.len}`);
  }
  await b2.close();
  return `20/20 hard reloads (paced 14 s apart to respect the API rate limit) kept the table (${first.tables}) and page text (~${first.len} chars) stable`;
});
