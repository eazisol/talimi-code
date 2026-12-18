// Suite 13: the three original requirements that were still NOT TESTED live: #17 (warn before a reload while a transfer or conversion runs),
// #20 (book drag and drop), #48 (assistant Guide option tree). Staging, QA student account; nothing is saved (no lecture submitted, no book
// uploaded), so no weekly slot is consumed.
import { createRequire } from "node:module";
import { readFileSync } from "node:fs";
import path from "node:path";
import { WEB, WORK, accounts, expect, post, test } from "./lib.mjs";

const { chromium } = createRequire(import.meta.url)(process.env.E2E_PLAYWRIGHT_DIR ?? "C:/Users/Ahmad/AppData/Local/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright");
const tok = (await post("/auth/login", { email: accounts.s.email, password: accounts.s.password })).json.token;
const browser = await chromium.launch({ headless: true });
const mk = async () => {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  await ctx.addInitScript(([k, t]) => { try { localStorage.setItem(k, t); localStorage.setItem("talimi-lang", "en"); } catch {} }, ["talimi.auth.token", tok]);
  return { ctx, page: await ctx.newPage() };
};

await test("L-UNLOAD-1", "#17 unload guard", "While a video is being converted in the browser, closing or reloading the tab asks for confirmation; idle page does not", async () => {
  const { ctx, page } = await mk();
  await page.goto(`${WEB}/record`, { waitUntil: "domcontentloaded" });
  await page.waitForTimeout(6000);
  const probe = () => page.evaluate(() => { const e = new Event("beforeunload", { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; });
  const idle = await probe();
  await page.locator('input[type="file"]').first().setInputFiles(path.join(WORK, "lec4.webm"));
  let guarded = false;
  for (let i = 0; i < 40 && !guarded; i++) { guarded = await probe(); if (!guarded) await page.waitForTimeout(250); }
  await ctx.close();
  expect(idle === false, "an idle page must not block leaving");
  expect(guarded, "no beforeunload guard appeared while the file was being converted");
  return "idle /record: beforeunload not prevented; while the chosen video was being converted: beforeunload prevented (browser shows its leave-page confirmation). Nothing was submitted";
});

await test("L-DND-1", "#20 book drag and drop", "A PDF dropped on the book drop zone is accepted and shown; a non-PDF is rejected with a message", async () => {
  const { ctx, page } = await mk();
  await page.goto(`${WEB}/books`, { waitUntil: "domcontentloaded" });
  await page.waitForTimeout(6000);
  await page.getByRole("button", { name: /upload book/i }).first().click({ timeout: 10000 }).catch(() => {});
  await page.waitForTimeout(1500);
  const zone = page.locator('[role="dialog"] [class*="border-dashed"]').first();
  await zone.waitFor({ state: "visible", timeout: 15000 });
  const b64 = readFileSync(path.join(WORK, "notes.pdf")).toString("base64");
  const drop = (name, type, data) => zone.evaluate((el, [n, t, d]) => {
    const bin = Uint8Array.from(atob(d), (c) => c.charCodeAt(0));
    const dt = new DataTransfer();
    dt.items.add(new File([bin], n, { type: t }));
    el.dispatchEvent(new DragEvent("dragover", { bubbles: true, cancelable: true, dataTransfer: dt }));
    el.dispatchEvent(new DragEvent("drop", { bubbles: true, cancelable: true, dataTransfer: dt }));
  }, [name, type, data]);
  await drop("dropped-notes.pdf", "application/pdf", b64);
  await page.waitForTimeout(1000);
  const shown = await page.getByText("dropped-notes.pdf").first().isVisible().catch(() => false);
  await drop("evil.exe", "application/x-msdownload", btoa("MZ-not-a-book"));
  await page.waitForTimeout(1000);
  const exeShown = await page.getByText("evil.exe").first().isVisible().catch(() => false);
  await ctx.close();
  expect(shown, "the dropped PDF was not shown in the drop zone");
  expect(!exeShown, "a dropped .exe was accepted");
  return "dropped PDF shown by name in the zone; dropped .exe not accepted. Nothing was uploaded";
});

await test("L-BOT-1", "#48 assistant guide", "The assistant opens, offers the Guide option tree with role shortcuts and navigates when an option is chosen", async () => {
  const { ctx, page } = await mk();
  await page.goto(`${WEB}/dashboard`, { waitUntil: "domcontentloaded" });
  await page.waitForTimeout(6000);
  const dialog = page.getByRole("dialog", { name: /talimi assistant/i });
  if (!(await dialog.isVisible().catch(() => false))) await page.getByRole("button", { name: /open assistant/i }).first().click({ timeout: 10000 });
  await dialog.waitFor({ state: "visible", timeout: 10000 });
  await page.getByRole("tab", { name: /^guide$/i }).click();
  await page.waitForTimeout(800);
  const text = (await dialog.innerText()).replace(/\s+/g, " ");
  const buttons = await dialog.getByRole("button").count();
  expect(buttons >= 4, `guide shows too few options (${buttons} buttons): ${text.slice(0, 200)}`);
  const before = page.url();
  const opt = dialog.getByRole("button").filter({ hasText: /summar|record|course|planner|book|flash/i }).first();
  const label = (await opt.innerText().catch(() => "")).replace(/\s+/g, " ").slice(0, 40);
  await opt.click({ timeout: 8000 }).catch(() => {});
  await page.waitForTimeout(2500);
  const afterText = (await dialog.innerText().catch(() => "")).replace(/\s+/g, " ");
  await ctx.close();
  expect(page.url() !== before || afterText !== text, `choosing "${label}" changed nothing`);
  return `Guide tab listed ${buttons} controls; choosing "${label}" ${page.url() !== before ? "navigated to " + page.url().replace(WEB, "") : "advanced the option tree"}`;
});

await browser.close();
