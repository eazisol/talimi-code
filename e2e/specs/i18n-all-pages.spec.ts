// e2e-phase: base
import { execFileSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import type { Page } from "@playwright/test";
import { authHeaders, expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import { LANGS, setAccountLocale, setGuestLang } from "../support/lang";
import { API_URL } from "../support/env";
import { createStudent, phpEval } from "../support/roles";
import { createEligibleMentor } from "../support/sessions-b4-helpers";

/**
 * Translation audit for every student page and every public page in Arabic and Hebrew, including
 * the tabs and the add-dialogs behind them. Collects visible text nodes and text-bearing
 * attributes that still contain Latin words and are not brand names or seeded content.
 * (Admin and mentor screens are covered by b5-admin-mentor-i18n.spec.ts.)
 */
const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, "..", "..");
const backendDir = process.env.E2E_BACKEND_DIR ?? path.join(root, "backend");

const STUDENT_ROUTES = [
  "/dashboard", "/record", "/summaries", "/whatsapp-summaries", "/books", "/courses", "/study",
  "/planner", "/community", "/mentors", "/sessions", "/calendar", "/drive", "/messages",
  "/notifications", "/profile", "/profile/edit", "/profile/settings", "/folders", "/pricing",
];
const PUBLIC_ROUTES = [
  "/", "/features", "/how-it-works", "/pricing", "/about", "/blog", "/faq", "/contact", "/terms",
  "/privacy", "/login", "/signup", "/forgot-password", "/support",
];

async function latinStrings(page: Page) {
  return page.evaluate(() => {
    const out = new Set<string>();
    const ok = (s: string) => {
      const t = s.replace(
        /https?:\/\/\S+|\S+@\S+|\bE2E\b[^\n]*|Google Calendar|Google Drive|Talimi|Zoom|Google|WhatsApp|Gemini|OpenAI|API|PDF|JPG|PNG|ID|AI|MB|GB|USD|ILS|CV|OTP|MP3|MP4|MPEG|MPGA|WAV|M4A|WEBM|MOV|EPUB|WebP|JSON|SVG|HTML|URL|Stanford|Oxford|Harvard|ETH Zürich|MIT|Big-O|Anki|MCAT|O\([^)]*\)|[A-Z][a-z]+ [A-Z]\.|Energy|Respiration|Student|Sara \/ \S+ \/ \S+|Cohen \/ \S+ \/ \S+|[a-z0-9]{10,}|alt\+T|[a-z]{2,}\d[a-z0-9]{6,}|^English$|^UTC$|GMT[+-]?\d*|[A-Z][a-z]+\/[A-Za-z_]+/g,
        "",
      );
      return !/[A-Za-z]{3,}/.test(t);
    };
    const hidden = (el: Element | null) => {
      for (let e = el; e; e = e.parentElement) {
        const cs = getComputedStyle(e);
        if (cs.display === "none" || cs.visibility === "hidden") return true;
      }
      return false;
    };
    const DATA = /^(Artificial Intelligence|Biology|Business Administration|Chemistry|Communications|Computer Science|Data Science|Economics|Engineering|Law|Mathematics|Medicine|Physics|Psychology|Software Engineering|Canada|Israel|USA|MIT|[A-Za-z .-]*University[A-Za-z .-]*|Technion - .*|Cell biology|Mitochondria|AI E2E course|E2E .*|Testing|E2E Tutor|Tutor|Staging.*)$/;
    const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (let n = w.nextNode(); n; n = w.nextNode()) {
      const el = n.parentElement;
      if (!el || ["SCRIPT", "STYLE", "NOSCRIPT"].includes(el.tagName) || hidden(el)) continue;
      if (el.closest("input,textarea,select,option,[contenteditable]")) continue;
      const s = (n.textContent ?? "").trim();
      if (s && !DATA.test(s) && !ok(s)) out.add(`text: ${s.slice(0, 90)}`);
    }
    for (const el of Array.from(document.querySelectorAll("[placeholder],[title],[aria-label],[alt]"))) {
      if (hidden(el)) continue;
      for (const a of ["placeholder", "title", "aria-label", "alt"]) {
        const s = el.getAttribute(a)?.trim();
        if (s && !/Cell biology/.test(s) && !ok(s)) out.add(`${a}: ${s.slice(0, 90)}`);
      }
    }
    return [...out];
  });
}

/** Visits every tab on the page and opens the first "add / new / create" dialog, collecting leaks. */
async function sweep(page: Page, label: string, found: string[]) {
  const collect = async (where: string) => {
    for (const s of await latinStrings(page)) found.push(`${label} ${where}  ${s}`);
  };
  await collect("");
  const tabs = page.getByRole("tab");
  const count = await tabs.count();
  for (let i = 0; i < count; i += 1) {
    await tabs.nth(i).click({ trial: false }).catch(() => undefined);
    await page.waitForTimeout(400);
    await collect(`[tab ${i}]`);
  }
}

async function openDialogs(page: Page, label: string, found: string[]) {
  const buttons = page.locator("main button, header button").filter({ hasText: /\S/ });
  const total = Math.min(await buttons.count(), 14);
  for (let i = 0; i < total; i += 1) {
    const button = buttons.nth(i);
    const name = ((await button.innerText().catch(() => "")) || "").trim();
    if (!name || /delete|حذف|מחק|logout|התנתק|خروج/i.test(name)) continue;
    await button.click({ timeout: 1500 }).catch(() => undefined);
    await page.waitForTimeout(350);
    if (await page.getByRole("dialog").count()) {
      for (const s of await latinStrings(page)) found.push(`${label} [dialog "${name}"]  ${s}`);
      await page.keyboard.press("Escape");
      await page.waitForTimeout(200);
    }
  }
}

function seedSummary(userId: number) {
  const out = execFileSync(
    "php",
    [path.join(root, "e2e/support/ai-seed.php"), backendDir, String(userId), "en", ""],
    { encoding: "utf8" },
  );
  return JSON.parse(out.trim().split("\n").pop() as string) as { summary_id: number };
}

for (const lang of LANGS.filter((l) => l.code !== "en")) {
  // One test per page: each gets its own student, so the 60 requests/minute limit never gets in the way.
  for (const route of [...STUDENT_ROUTES, "/summaries/:seed", "/mentors/:mentor"]) {
    test(`student ${route} in ${lang.code}: no hard-coded English`, async ({ browser, request }) => {
      test.setTimeout(240_000);
      const student = await createStudent(request, `I18nStu-${lang.code}`);
      let target = route;
      if (route === "/summaries/:seed") target = `/summaries/${seedSummary(student.id).summary_id}`;
      if (route === "/mentors/:mentor") {
        const mentor = await createEligibleMentor(request, `I18nMen-${lang.code}`);
        target = `/mentors/${mentor.slug}`;
      }
      await setAccountLocale(request, student.token, lang.code);
      if (route === "/community") {
        // Provider names, professions and fields left by other specs (e.g. "Wizard Mentor", "Physics, Mechanics") are user-written
        // data too, so leftover provider profiles are unlisted in this disposable DB. Forum posts: see below. Scan the page's own
        // text against ONE known "E2E" sample post instead, so the cards, badges and buttons are still checked.
        phpEval(
          `App\\Models\\ForumReport::query()->delete(); App\\Models\\ForumReaction::query()->delete(); App\\Models\\ForumReply::query()->delete(); App\\Models\\ForumThread::query()->delete(); App\\Models\\MentorProfile::query()->update(['is_listed' => false]); echo json_encode(true);`,
        );
        const made = await request.post(`${API_URL}/forum/threads`, {
          headers: authHeaders(student.token),
          data: { title: "E2E sample thread", category: "qa", body: "E2E sample body" },
        });
        expect(made.status(), await made.text()).toBe(201);
      }
      const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
      const page = await context.newPage();
      await signInWithToken(page, student.token);
      const found: string[] = [];
      await gotoApp(page, target);
      await page.waitForTimeout(900);
      await sweep(page, route, found);
      if (["/planner", "/courses", "/books", "/calendar", "/community", "/study", "/folders", "/mentors/:mentor"].includes(route)) {
        await openDialogs(page, route, found);
      }
      await context.close();
      expect([...new Set(found)], `English left on ${route} (${lang.code})`).toEqual([]);
    });
  }

  for (const route of PUBLIC_ROUTES) {
    test(`public ${route} in ${lang.code}: no hard-coded English`, async ({ browser }) => {
      test.setTimeout(120_000);
      const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
      const page = await context.newPage();
      await setGuestLang(page, lang.code);
      await page.goto(route);
      // the language is applied right after hydration: wait for it instead of guessing a delay
      await expect(page.locator("html")).toHaveAttribute("lang", lang.code, { timeout: 15_000 });
      await page.waitForTimeout(600);
      const found: string[] = [];
      await sweep(page, route, found);
      await context.close();
      expect([...new Set(found)], `English left on ${route} (${lang.code})`).toEqual([]);
    });
  }
}
