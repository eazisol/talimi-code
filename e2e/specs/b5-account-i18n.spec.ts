import type { Page } from "@playwright/test";
import { expect, gotoApp, registerUser, signInWithToken, test } from "../support/fixtures";
import {
  LANGS,
  VIEWPORTS,
  expectHealthyPage,
  horizontalOverflow,
  probeErrors,
  setAccountLocale,
  setGuestLang,
  type LangCode,
  type ViewportName,
} from "../support/lang";

/**
 * Batch 5 (E): DOM scan of the account / auth / shell pages in Arabic and Hebrew. Any visible
 * text node, placeholder, aria-label or title that still contains an English word is reported.
 * Allowed Latin text: the brand, e-mail addresses, the generated account name, numbers/units.
 */

const ALLOWED_WORDS = new Set([
  "png",
  "jpg",
  "webp",
  "mb",
  "eb",
  "sara",
  "cohen",
  "english",
  "alt",
  "notifications",
  "calendar",
  "talimi",
  "json",
  "google",
  "ai",
  "pdf",
  "id",
  "e2e",
  "whatsapp",
  "gmb",
]);

async function latinLeaks(page: Page, accountName: string | null) {
  const raw: string[] = await page.evaluate(() => {
    const out: string[] = [];
    const seen = new Set<string>();
    const push = (text: string | null | undefined) => {
      const t = (text ?? "").replace(/\s+/g, " ").trim();
      if (t && !seen.has(t)) {
        seen.add(t);
        out.push(t);
      }
    };
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    let node = walker.nextNode();
    while (node) {
      const el = node.parentElement;
      if (el && !["SCRIPT", "STYLE", "NOSCRIPT"].includes(el.tagName)) {
        const style = getComputedStyle(el);
        if (style.display !== "none" && style.visibility !== "hidden") push(node.textContent);
      }
      node = walker.nextNode();
    }
    document.querySelectorAll("[placeholder],[aria-label],[title]").forEach((el) => {
      push(el.getAttribute("placeholder"));
      push(el.getAttribute("aria-label"));
      push(el.getAttribute("title"));
    });
    return out;
  });
  const leaks: string[] = [];
  for (const text of raw) {
    let t = text.replace(/[\w.+-]+@[\w.-]+/g, " ");
    if (accountName) t = t.split(accountName).join(" ");
    t = t.replace(/E2E [\w-]+ [a-z0-9]+/gi, " ");
    const words = t.match(/[A-Za-z]{2,}/g) ?? [];
    const bad = words.filter((w) => !ALLOWED_WORDS.has(w.toLowerCase()));
    if (bad.length) leaks.push(text);
  }
  return leaks;
}

const GUEST_ROUTES = [
  "/login",
  "/signup",
  "/forgot-password",
  "/pricing",
  "/this-page-does-not-exist",
];
const AUTH_ROUTES = [
  "/profile",
  "/profile/edit",
  "/profile/settings",
  "/notifications",
  "/support",
  "/checkout",
];

for (const viewport of Object.keys(VIEWPORTS) as ViewportName[]) {
  const isMobile = viewport === "mobile";
  for (const { code: lang } of LANGS.filter((l) => l.code !== "en")) {
    test.describe(`b5 account i18n scan ${lang} / ${viewport}`, () => {
      test.use({
        viewport: VIEWPORTS[viewport],
        isMobile,
        hasTouch: isMobile,
        locale: lang === "ar" ? "ar" : "he-IL",
      });

      test("guest pages", async ({ page }) => {
        const failures: string[] = [];
        for (const route of GUEST_ROUTES) {
          await setGuestLang(page, lang as LangCode);
          await gotoApp(page, route);
          const leaks = await latinLeaks(page, null);
          if (leaks.length) failures.push(`${route}: ${JSON.stringify(leaks)}`);
          const overflow = await horizontalOverflow(page);
          if (overflow > 0) failures.push(`${route}: overflow ${overflow}px`);
        }
        expect(failures, failures.join("\n")).toEqual([]);
      });

      test("signed-in pages, assistant, search, notifications menu", async ({ page }) => {
        const user = await registerUser(page.request, `B5I18n-${lang}-${viewport}`);
        await setAccountLocale(page.request, user.token, lang as LangCode);
        const probe = probeErrors(page);
        await signInWithToken(page, user.token);
        const failures: string[] = [];
        for (const route of AUTH_ROUTES) {
          await gotoApp(page, route);
          await expect(page.locator("main, h1").first()).toBeVisible();
          await page.waitForTimeout(400);
          const leaks = await latinLeaks(page, user.name);
          if (leaks.length) failures.push(`${route}: ${JSON.stringify(leaks)}`);
          const overflow = await horizontalOverflow(page);
          if (overflow > 0) failures.push(`${route}: overflow ${overflow}px`);
          if (route === "/profile/settings") {
            await expectHealthyPage(
              page,
              lang as LangCode,
              `settings ${lang}/${viewport}`,
              probe.errors,
            );
          }
        }
        expect(failures, failures.join("\n")).toEqual([]);
      });
    });
  }
}
