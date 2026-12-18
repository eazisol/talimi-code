// e2e-phase: base
import type { Page } from "@playwright/test";
import { expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import { LANGS, setAccountLocale } from "../support/lang";
import { createAdmin, createMentor } from "../support/roles";

/**
 * Feature #52: no hard-coded English left on admin and mentor screens when the UI language is
 * Arabic or Hebrew. Collects visible text nodes and text-bearing attributes that contain Latin
 * words and are not brand names / seeded test data. Does not judge translation quality
 * (that needs a native speaker).
 */
const ADMIN_ROUTES = [
  "/admin", "/admin/users", "/admin/list", "/admin/mentors", "/admin/orders", "/admin/colleges",
  "/admin/majors", "/admin/reviews", "/admin/feedbacks", "/admin/processing", "/admin/chatbot",
  "/admin/community", "/admin/blog", "/admin/summaries",
];
const MENTOR_ROUTES = [
  "/mentor", "/mentor/sessions", "/mentor/messages", "/mentor/earnings", "/mentor/reviews",
  "/mentor/students", "/mentor/profile", "/mentor/settings",
];

async function latinStrings(page: Page) {
  return page.evaluate(() => {
    const out = new Set<string>();
    const ok = (s: string) => {
      const t = s.replace(/https?:\/\/\S+|\S+@\S+|\bE2E\b[^\n]*|B5 Major \S+|php artisan queue:work|Google Calendar|Talimi|Zoom|Google|WhatsApp|Gemini|OpenAI|API|PDF|JPG|PNG|ID|AI|MB|GB|USD|CV|OTP|alt\+T|^English$|^UTC$|[A-Z][a-z]+\/[A-Za-z_]+/g, "");
      return !/[A-Za-z]{3,}/.test(t);
    };
    const hidden = (el: Element | null) => {
      for (let e = el; e; e = e.parentElement) {
        const cs = getComputedStyle(e);
        if (cs.display === "none" || cs.visibility === "hidden") return true;
      }
      return false;
    };
    // Rows of admin-managed reference data (colleges, majors, countries) and seeded/profile text are
    // content, not UI strings.
    const DATA = /^(Artificial Intelligence|Biology|Business Administration|Chemistry|Communications|Computer Science|Data Science|Economics|Engineering|Law|Mathematics|Medicine|Physics|Psychology|Software Engineering|Canada|Israel|USA|MIT|[A-Za-z .-]*University[A-Za-z .-]*|Technion - .*|Dr\. Layla Haddad|Demo Student|Audit Other|Talimi Admin|Disposable e2e mentor|Tutor|Cell biology)$/;
    const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (let n = w.nextNode(); n; n = w.nextNode()) {
      const el = n.parentElement;
      if (!el || ["SCRIPT", "STYLE", "NOSCRIPT"].includes(el.tagName) || hidden(el)) continue;
      if (el.closest("input,textarea,select,option")) continue;
      const s = (n.textContent ?? "").trim();
      if (s && !DATA.test(s) && !ok(s)) out.add(`text: ${s.slice(0, 90)}`);
    }
    for (const el of Array.from(document.querySelectorAll("[placeholder],[title],[aria-label],[alt]"))) {
      if (hidden(el)) continue;
      for (const a of ["placeholder", "title", "aria-label", "alt"]) {
        const s = el.getAttribute(a)?.trim();
        if (s && !ok(s)) out.add(`${a}: ${s.slice(0, 90)}`);
      }
    }
    return [...out];
  });
}

for (const lang of LANGS.filter((l) => l.code !== "en")) {
  for (const [role, routes] of [["admin", ADMIN_ROUTES], ["mentor", MENTOR_ROUTES]] as const) {
    test(`${role} screens in ${lang.code}: no hard-coded English`, async ({ browser, request }) => {
      test.setTimeout(300_000);
      const user =
        role === "admin"
          ? await createAdmin(request, `I18n-${lang.code}`)
          : await createMentor(request, { label: `I18n-${lang.code}` });
      await setAccountLocale(request, user.token, lang.code);
      const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
      const page = await context.newPage();
      await signInWithToken(page, user.token);
      const found: string[] = [];
      for (const route of routes) {
        await gotoApp(page, route);
        await page.waitForTimeout(500);
        for (const s of await latinStrings(page)) found.push(`${route}  ${s}`);
      }
      await context.close();
      expect(found, `English left on ${role} screens (${lang.code})`).toEqual([]);
    });
  }
}
