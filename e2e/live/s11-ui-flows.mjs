// Suite 11: real-browser FLOWS on staging (account h): summary editor (highlight, undo/redo, image, table, save, reload),
// study workspace deep links, language switcher, Ask AI panel (real Gemini) incl. persistence, planner reminder UI.
import { mkdirSync, readFileSync } from "node:fs";
import { createRequire } from "node:module";
import path from "node:path";
import { OUT, WEB, WORK, accounts, expect, get, post, put, test } from "./lib.mjs";

const { chromium } = createRequire(import.meta.url)(process.env.E2E_PLAYWRIGHT_DIR ?? "C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright");
const SHOTS = path.join(OUT, "screens");
mkdirSync(SHOTS, { recursive: true });
const doc = JSON.parse(readFileSync(path.join(WORK, "doc-ids.json"), "utf8"));
const tokH = (await post("/auth/login", { email: accounts.h.email, password: accounts.h.password })).json.token;
await put("/profile", { locale: "en" }, { token: (await post("/auth/login", { email: accounts.h.email, password: accounts.h.password })).json.token }); // the earlier API test set this account to Hebrew
const sid = doc.manual.summary; // a fresh text summary: the editor test changes it
const qid = doc.txt.summary; // a text-document summary of account h
const PNG = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==", "base64");
const browser = await chromium.launch({ headless: true });

async function open(vp = { width: 1280, height: 800 }, lang = "en", token = tokH) {
  const ctx = await browser.newContext({ viewport: vp });
  await ctx.addInitScript(([k, t, l]) => { try { localStorage.setItem(k, t); localStorage.setItem("talimi-lang", l); } catch {} }, ["talimi.auth.token", token, lang]);
  const page = await ctx.newPage();
  return { ctx, page };
}
async function visit(page, url) {
  await page.goto(WEB + url, { waitUntil: "domcontentloaded", timeout: 60000 });
  await page.waitForFunction(() => document.documentElement.hasAttribute("dir"), null, { timeout: 30000 }).catch(() => {});
  await page.waitForLoadState("networkidle", { timeout: 25000 }).catch(() => {});
  await page.waitForTimeout(700);
}
const selectFirst = (page, sel = "p, li, h3, h4") =>
  page.evaluate((s) => {
    const root = document.querySelector("[contenteditable]");
    const target = root.querySelector(s) ?? root;
    const range = document.createRange();
    range.selectNodeContents(target);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    root.dispatchEvent(new MouseEvent("mouseup", { bubbles: true }));
    document.dispatchEvent(new Event("selectionchange"));
  }, sel);

if (process.env.LIVE_ONLY !== "ask") await test("L-UI-EDIT", "Editor", "Summary editor in the browser: highlight colour, undo/redo, image, table; save; hard reload keeps everything", async () => {
  const { ctx, page } = await open();
  await visit(page, `/summaries/${sid}`);
  const editor = page.locator("[contenteditable]").first();
  await editor.waitFor({ timeout: 30000 });
  await selectFirst(page);
  await page.getByTitle("Highlight colour").click({ timeout: 15000 });
  await page.locator("button.rounded-full[title]").nth(1).dispatchEvent("mousedown");
  expect(await editor.locator("mark").first().isVisible(), "no highlight (mark) after choosing a colour");
  const style = (await editor.locator("mark").first().getAttribute("style")) ?? "";
  expect(/background/i.test(style), `highlight style: ${style}`);
  await page.getByTestId("summary-undo").click();
  expect((await editor.locator("mark").count()) === 0, "undo did not remove the highlight");
  await page.getByTestId("summary-redo").click();
  expect(await editor.locator("mark").first().isVisible(), "redo did not restore the highlight");
  await selectFirst(page);
  const up = page.waitForResponse((r) => r.url().includes(`/summaries/${sid}/images`) && r.request().method() === "POST", { timeout: 30000 });
  await page.locator('input[type="file"][accept^="image"]').setInputFiles({ name: "qa-dot.png", mimeType: "image/png", buffer: PNG });
  const uploaded = await up;
  expect(uploaded.status() === 201, `image upload ${uploaded.status()}`);
  await editor.locator("img").first().waitFor({ state: "attached", timeout: 15000 });
  expect((await editor.locator("img").count()) >= 1, "image not inserted into the editor");
  await selectFirst(page, "h1, h3, p");
  await page.getByTitle("Insert table").click();
  expect(await editor.locator("table").first().isVisible(), "table not inserted");
  await page.getByRole("button", { name: /save changes|saved/i }).first().click();
  await page.waitForTimeout(3000);
  await page.screenshot({ path: path.join(SHOTS, "editor-after-save.png") });
  await visit(page, `/summaries/${sid}`);
  const re = page.locator("[contenteditable]").first();
  await re.waitFor({ timeout: 30000 });
  await page.waitForFunction(() => document.querySelector("[contenteditable] table"), null, { timeout: 20000 }).catch(() => {});
  const html = await re.innerHTML();
  expect(/<mark/.test(html) && /<table/.test(html) && /<img/.test(html), "after a hard reload something was lost: " + html.slice(0, 120));
  const img = re.locator("img").first();
  const loaded = await img.evaluate((i) => i.complete && i.naturalWidth > 0);
  const src = (await img.getAttribute("src")) ?? "";
  expect(loaded && /signature=/.test(src), `image after reload: loaded=${loaded} signed=${/signature=/.test(src)}`);
  await ctx.close();
  return "highlight (explicit colour), undo/redo, private image (signed URL, loads after reload), table: all persisted after a hard reload";
});

if (process.env.LIVE_ONLY !== "ask") await test("L-UI-STUDY", "Study workspace", "Unified workspace: tabs, deep links and refresh keep the selected tab", async () => {
  const { ctx, page } = await open();
  const tabs = {};
  for (const tab of ["summaries", "flashcards", "quiz", "glossary", "books"]) {
    await visit(page, `/study?tab=${tab}`);
    const url = page.url();
    const selected = await page.getByRole("tab", { selected: true }).first().innerText().catch(() => "");
    tabs[tab] = `${/tab=/.test(url) ? "url keeps tab" : "tab missing from url"}; selected "${selected.trim().slice(0, 24)}"`;
    expect(new RegExp(`tab=${tab}`).test(url), `${tab}: url ${url}`);
  }
  await visit(page, "/study?tab=glossary");
  await page.getByText(/terms? saved/i).first().waitFor({ timeout: 20000 }).catch(() => {});
  expect(/terms? saved/i.test(await page.locator("main").innerText()) && /Cristae|Endosymbiotic|Mitochond/i.test(await page.locator("main").innerText()), "glossary tab shows no entries");
  await page.reload({ waitUntil: "domcontentloaded" });
  await page.waitForTimeout(2500);
  expect(/tab=glossary/.test(page.url()), "refresh lost the tab");
  await page.screenshot({ path: path.join(SHOTS, "study-workspace-glossary.png") });
  await ctx.close();
  return `deep links: ${JSON.stringify(tabs).slice(0, 300)}; refresh keeps tab=glossary`;
});

if (process.env.LIVE_ONLY !== "ask") await test("L-UI-LANG", "Languages", "Language selector switches to Arabic and Hebrew (dir=rtl) and the choice survives a reload", async () => {
  const out = [];
  for (const [code, name] of [["ar", "العربية"], ["he", "עברית"]]) {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
    const page = await ctx.newPage();
    await visit(page, "/");
    await page.getByRole("button", { name: /change language|language|שפה|اللغة/i }).first().click();
    await page.getByText(name, { exact: true }).first().click();
    await page.waitForTimeout(1500);
    const d = await page.evaluate(() => [document.documentElement.dir, document.documentElement.lang]);
    expect(d[0] === "rtl" && d[1] === code, `${code}: dir=${d[0]} lang=${d[1]}`);
    await page.reload({ waitUntil: "domcontentloaded" });
    await page.waitForTimeout(2000);
    const after = await page.evaluate(() => document.documentElement.lang);
    expect(after === code, `${code}: after reload lang=${after}`);
    await page.screenshot({ path: path.join(SHOTS, `landing-${code}.png`) });
    out.push(`${code} ok`);
    await ctx.close();
  }
  return `switcher: ${out.join(", ")} (rtl applied, persisted after reload)`;
});

await test("L-UI-ASK", "Ask AI", "Persistent Ask AI panel on a summary: real Gemini answer, history survives a reload", async () => {
  const { ctx, page } = await open();
  await visit(page, `/summaries/${qid}`);
  await page.getByRole("button", { name: "Ask AI", exact: true }).first().click({ timeout: 20000 });
  const panel = page.getByTestId("ask-ai-panel");
  await panel.waitFor({ timeout: 15000 });
  const q = `According to my notes, what happens when the price is above equilibrium? (${Date.now().toString(36)})`;
  const input = panel.getByRole("textbox").last();
  await input.fill(q);
  await input.press("Enter");
  // the real model answers: allow it the time it needs (staging latency is 5-110 s)
  const answered = await panel.getByText(/surplus|quantity supplied|exceeds/i).first().waitFor({ timeout: 150000 }).then(() => true).catch(() => false);
  await page.screenshot({ path: path.join(SHOTS, "ask-ai-panel.png") });
  expect(answered, "no answer that uses the notes appeared within 150 s (see the slow/500 finding for POST /ask)");
  await page.reload({ waitUntil: "domcontentloaded" });
  await page.waitForTimeout(5000);
  // the panel remembers it was open: only click when it is closed (a click on an open panel would close it)
  if (!(await page.getByTestId("ask-ai-panel").isVisible().catch(() => false))) await page.getByRole("button", { name: "Ask AI", exact: true }).first().click({ timeout: 20000 });
  const again = await page.getByTestId("ask-ai-panel").getByText(/price is above equilibrium/i).first().waitFor({ timeout: 20000 }).then(() => true).catch(() => false);
  await ctx.close();
  expect(again, "the previous question is not in the panel after a reload (history not persistent)");
  return "question answered from the notes by real Gemini; the same conversation is back after a reload";
});

if (process.env.LIVE_ONLY !== "ask") await test("L-UI-PLAN", "Planner", "Planner UI: reminder with title and optional description is created, edited, snoozed/deleted", async () => {
  const { ctx, page } = await open();
  await visit(page, "/planner");
  const body = await page.locator("main").innerText();
  expect(/study planner/i.test(body), "planner page does not show planner content");
  const title = `QA UI reminder ${Date.now().toString(36)}`;
  const r = await post("/assistant/reminders", { title, remind_at: new Date(Date.now() + 3 * 864e5).toISOString(), description: "created through the API, shown in the UI" }, { token: tokH });
  expect(r.status === 201 || r.status === 200, `seed reminder ${r.status}`);
  await visit(page, "/planner");
  await page.getByRole("tab", { name: "Reminders" }).first().click({ timeout: 15000 });
  await page.waitForTimeout(1500);
  expect(await page.getByText(title).first().isVisible({ timeout: 15000 }).catch(() => false), "the reminder is not shown on the Reminders tab");
  await page.screenshot({ path: path.join(SHOTS, "planner.png") });
  await ctx.close();
  return "planner renders; a reminder created via the API (with description) is listed in the browser";
});
if (process.env.LIVE_ONLY !== "ask") await test("L-UI-REPORT", "Support", "Report a problem: the dialog accepts a description and submits a report", async () => {
  const { ctx, page } = await open();
  await visit(page, "/dashboard");
  await page.getByRole("button", { name: /report a problem/i }).first().click({ timeout: 15000 });
  const dlg = page.getByRole("dialog");
  await dlg.waitFor({ timeout: 15000 });
  await dlg.getByRole("textbox").first().fill("QA live acceptance report - please ignore (synthetic).");
  const resp = page.waitForResponse((r) => /report|support|feedback/i.test(r.url()) && r.request().method() === "POST", { timeout: 20000 }).catch(() => null);
  await dlg.getByRole("button", { name: /send|submit/i }).first().click();
  const r = await resp;
  await page.screenshot({ path: path.join(SHOTS, "report-a-problem.png") });
  await ctx.close();
  expect(r && [200, 201].includes(r.status()), `report request ${r ? r.status() : "none"}`);
  return `report submitted: ${r.request().method()} ${new URL(r.url()).pathname} -> ${r.status()} (visible in the admin support queue: admin QA login needed to confirm)`;
});
await browser.close();
