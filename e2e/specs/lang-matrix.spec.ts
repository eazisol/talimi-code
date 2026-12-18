import path from "node:path";
import type { Page } from "@playwright/test";
import { FIXTURES_DIR, API_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  note,
  registerUser,
  shot,
  signInWithToken,
  test,
  uniqueSuffix,
} from "../support/fixtures";
import {
  LANGS,
  VIEWPORTS,
  bodyText,
  expectHealthyPage,
  horizontalOverflow,
  langData,
  probeErrors,
  rawLeaks,
  scriptShare,
  setAccountLocale,
  setGuestLang,
  type LangCode,
  type ViewportName,
} from "../support/lang";

/**
 * Language x viewport regression matrix. Assertions are structural (html lang/dir, overflow,
 * raw keys, console errors, roles, URLs) so they survive copy edits and translation fixes.
 * Authenticated pages use the language saved on the account (LocaleSync); guest pages use the
 * guest localStorage language. The globe switcher itself is covered in matrix-language.spec.ts.
 */

const PDF_PATH = path.join(FIXTURES_DIR, "sample-book.pdf");

/**
 * Routes whose copy is English-only today (checked by the "localised" tests below):
 * /checkout has no t.* copy at all; /pricing renders plan names, descriptions and feature
 * lists straight from GET /plans (English only), so about half the page stays English.
 */

/** The phone bottom navigation: a labelled <nav> outside the sidebar (label text is translated). */
function bottomNav(page: Page) {
  return page
    .locator("nav[aria-label]:not(aside nav)")
    .filter({ has: page.locator('a[href="/study"]') })
    .first();
}

async function startAuthed(page: Page, lang: LangCode, route: string, viewport = "any") {
  const data = await langData(page.request, lang, viewport);
  const probe = probeErrors(page);
  await signInWithToken(page, data.user.token);
  await gotoApp(page, route);
  await expect(page.locator("main")).toBeVisible();
  await expect(page.locator("main [aria-busy='true']")).toHaveCount(0);
  return { data, probe };
}

/** A throwaway account whose own rate-limit budget is untouched (used by the checkout flow). */
async function freshUser(request: Page["request"], lang: LangCode) {
  const user = await registerUser(request, `MatrixFresh-${lang}`);
  await setAccountLocale(request, user.token, lang);
  return user;
}

async function startGuest(page: Page, lang: LangCode, route: string) {
  const probe = probeErrors(page);
  await setGuestLang(page, lang);
  await gotoApp(page, route);
  return { probe };
}

for (const viewport of Object.keys(VIEWPORTS) as ViewportName[]) {
  const isMobile = viewport === "mobile";
  for (const { code: lang } of LANGS) {
    test.describe(`matrix ${lang} / ${viewport}`, () => {
      test.use({
        viewport: VIEWPORTS[viewport],
        isMobile,
        hasTouch: isMobile,
        locale: lang === "en" ? "en-US" : lang === "ar" ? "ar" : "he-IL",
      });
      const label = (page: string) => `${lang}/${viewport} ${page}`;

      test("login", async ({ page }) => {
        const { probe } = await startGuest(page, lang, "/login");
        await expect(page.locator("#email")).toBeVisible();
        await expect(page.locator("#password")).toBeVisible();
        await expect(page.locator("form").getByRole("button")).toBeVisible();
        await expectHealthyPage(page, lang, label("login"), probe.errors);
        // Keyboard basics: the email field is reachable and Tab moves on to the password field.
        await page.locator("#email").focus();
        await page.keyboard.press("Tab");
        const moved = await page.evaluate(() => {
          const el = document.activeElement;
          return !!el && el.id !== "email" && el !== document.body && !!el.closest("form");
        });
        expect.soft(moved, "Tab moves focus from email to the next control in the form").toBe(true);
        await shot(page, `matrix-${lang}-${viewport}-login`);
      });

      test("forgot-password", async ({ page }) => {
        const { probe } = await startGuest(page, lang, "/forgot-password");
        await expect(page.locator("#email")).toBeVisible();
        await expectHealthyPage(page, lang, label("forgot-password"), probe.errors);
      });

      test("reset-password (emailed link)", async ({ page }) => {
        const data = await langData(page.request, lang, viewport);
        const { probe } = await startGuest(page, lang, data.resetUrl);
        await expect(page.locator("#password")).toBeVisible();
        await expect(page.locator("#confirmation")).toBeVisible();
        await expect(page.locator("form").getByRole("button")).toBeVisible();
        await expectHealthyPage(page, lang, label("reset-password"), probe.errors);
      });

      test("pricing", async ({ page }) => {
        const { probe } = await startGuest(page, lang, "/pricing");
        await expect(page.locator("main, body").first()).toBeVisible();
        await expect(page.getByRole("heading").first()).toBeVisible();
        await expectHealthyPage(page, lang, label("pricing"), probe.errors);
      });

      test("404", async ({ page }) => {
        const { probe } = await startGuest(page, lang, "/no-such-route-matrix");
        await expect(page.getByRole("heading", { name: "404" })).toBeVisible();
        await expect(page.getByRole("link").first()).toBeVisible();
        await expectHealthyPage(page, lang, label("404"), probe.errors);
      });

      test("dashboard + primary navigation", async ({ page }) => {
        const { probe } = await startAuthed(page, lang, "/dashboard", viewport);
        await expectHealthyPage(page, lang, label("dashboard"), probe.errors);

        if (!isMobile) {
          // Desktop: sidebar is visible, bottom nav hidden; sidebar links navigate.
          const sidebar = page.locator("aside").first();
          await expect(sidebar).toBeVisible();
          await expect(bottomNav(page)).toBeHidden();
          await sidebar.locator('a[href="/courses"]').click();
          await expect(page).toHaveURL(/\/courses$/);
          await sidebar.locator('a[href="/study"]').click(); // Study replaced the separate Summaries entry (CM-B2-06)
          await expect(page).toHaveURL(/\/study/);
        } else {
          // Mobile: bottom nav visible, sidebar hidden; hamburger opens the sheet.
          const bottom = bottomNav(page);
          await expect(bottom).toBeVisible();
          await expect(page.locator("aside").first()).toBeHidden();
          await bottom.locator('a[href="/study"]').click();
          await expect(page).toHaveURL(/\/study/);
          await page.locator('header button[class*="lg:hidden"]').last().click();
          const sheet = page.getByRole("dialog");
          await expect(sheet).toBeVisible();
          await sheet.locator('a[href="/courses"]').click();
          await expect(page).toHaveURL(/\/courses$/);
          await expect(sheet).toBeHidden();
          // Escape closes the sheet again (keyboard basics).
          await page.locator('header button[class*="lg:hidden"]').last().click();
          await expect(sheet).toBeVisible();
          await page.keyboard.press("Escape");
          await expect(sheet).toBeHidden();
        }
        expect.soft(probe.errors, label("navigation errors")).toEqual([]);
        await shot(page, `matrix-${lang}-${viewport}-dashboard`);
      });

      test("courses", async ({ page }) => {
        const { data, probe } = await startAuthed(page, lang, "/courses", viewport);
        await expect(page.getByText(data.course.name).first()).toBeVisible();
        await expectHealthyPage(page, lang, label("courses"), probe.errors);
        if (!isMobile) {
          // Create a course through the UI. The dialog has one text input and a footer button.
          const name = `MX UI Course ${uniqueSuffix()}`;
          await page.locator('header span[class*="sm:inline-flex"] button').click();
          const dialog = page.getByRole("dialog");
          await expect(dialog).toBeVisible();
          await dialog.locator("input").first().fill(name);
          await dialog.locator('div[class*="sm:justify-end"] button').click();
          await expect(dialog).toBeHidden();
          await expect(page.getByText(name).first()).toBeVisible();
          expect.soft(probe.errors, label("courses create errors")).toEqual([]);
        }
      });

      test("books (upload sample PDF)", async ({ page }) => {
        const { data, probe } = await startAuthed(page, lang, "/books", viewport);
        await expectHealthyPage(page, lang, label("books"), probe.errors);
        const title = `MX Book ${lang}-${viewport}`;
        if (!isMobile) {
          await page.locator('header span[class*="sm:inline-flex"] button').click();
          const dialog = page.getByRole("dialog");
          await expect(dialog).toBeVisible();
          await dialog.locator('input[type="file"]').setInputFiles(PDF_PATH);
          await dialog.locator("#book-title").fill(title);
          await dialog.locator('button[type="submit"]').click();
          await expect(dialog).toBeHidden();
          await expect(page.getByText(title).first()).toBeVisible();
          const list = await page.request.get(`${API_URL}/books`, {
            headers: authHeaders(data.user.token),
          });
          const books = (await list.json()).data as Array<{ title: string }>;
          expect(books.map((b) => b.title)).toContain(title);
          expect.soft(probe.errors, label("books upload errors")).toEqual([]);
          await shot(page, `matrix-${lang}-${viewport}-books`);
        }
      });

      test("summaries (course + folder filter)", async ({ page }) => {
        const { data, probe } = await startAuthed(page, lang, "/summaries", viewport);
        const filter = page.locator("main aside");
        // The filter sits inside <main>; on phones it may be stacked above the list.
        await expect(filter.getByRole("button", { name: data.course.name })).toBeVisible();
        await expect(filter.getByRole("button", { name: data.folder.name })).toBeVisible();
        await expectHealthyPage(page, lang, label("summaries"), probe.errors);
        await filter.getByRole("button", { name: data.course.name }).click();
        await expect(page).toHaveURL(/\/summaries/);
        await expect.soft(probe.errors, label("summaries filter click errors")).toEqual([]);
      });

      test("folders", async ({ page }) => {
        const { data, probe } = await startAuthed(page, lang, "/folders", viewport);
        // Shared matrix account is chatty (60 req/min); honour Retry-After instead of failing the list load.
        await expect(async () => {
          const folder = page.getByText(data.folder.name).first();
          if (!(await folder.isVisible().catch(() => false))) {
            await page.waitForTimeout(12_000);
            await gotoApp(page, "/folders");
          }
          await expect(folder).toBeVisible({ timeout: 5_000 });
        }).toPass({ timeout: 90_000, intervals: [2_000, 5_000, 12_000] });
        await expectHealthyPage(page, lang, label("folders"), probe.errors);
      });

      test("checkout (503 unavailable state)", async ({ page }) => {
        const data = await freshUser(page.request, lang);
        const probe = probeErrors(page);
        await signInWithToken(page, data.token);
        await gotoApp(page, "/checkout?plan=student");
        await expect(page.locator("main")).toBeVisible();
        const planButton = page.locator("main .grid button").first();
        await expect(planButton).toBeVisible();
        await planButton.click();
        // The confirm button is the last button in <main> (inside the card below the plans).
        const response = page.waitForResponse(
          (r) => r.url() === `${API_URL}/checkout` && r.request().method() === "POST",
        );
        await page.locator("main button").last().click();
        const status = (await response).status();
        test.skip(status !== 503, `API has payments enabled (${status})`);
        const alert = page.getByRole("alert").filter({ hasText: /\S/ });
        await expect(alert.first()).toBeVisible();
        await expectHealthyPage(page, lang, label("checkout"), probe.errors);
        await expect(page.locator("main button").last()).toBeEnabled();
      });
    });
  }
}

/**
 * Mobile: the page action button (New course / Upload book / New folder) lives in AppShell's
 * `action` slot, which is hidden below `sm`; AppShell therefore repeats the action at the top of
 * the page on phones, so students can create courses, upload books and add folders there.
 */
test.describe("matrix mobile primary actions", () => {
  test.use({ viewport: VIEWPORTS.mobile, isMobile: true, hasTouch: true });
  for (const route of ["/courses", "/books", "/folders"]) {
    test(`${route}: create/upload action is reachable on a phone`, async ({ page }) => {
      const { data } = await startAuthed(page, "en", route, `actions${route}`);
      expect(data.user.id).toBeGreaterThan(0);
      const action = page
        .locator("main")
        .getByRole("button")
        .or(page.locator("header").getByRole("button").filter({ hasText: /\S/ }));
      const visibleActions = await action.evaluateAll(
        (els) =>
          els.filter((el) => {
            const r = (el as HTMLElement).getBoundingClientRect();
            return (
              r.width > 0 && r.height > 0 && /new|upload|create|add/i.test(el.textContent ?? "")
            );
          }).length,
      );
      expect(visibleActions, "visible create/upload button on phone").toBeGreaterThan(0);
    });
  }
});

/**
 * Localisation coverage (ar / he, desktop): the share of the page text in the language's own
 * script. Pages whose copy is hard-coded English are marked as confirmed gaps.
 */
test.describe("matrix localisation coverage", () => {
  const pages: Array<{ route: string; authed: boolean }> = [
    { route: "/login", authed: false },
    { route: "/forgot-password", authed: false },
    { route: "/pricing", authed: false },
    { route: "/dashboard", authed: true },
    { route: "/courses", authed: true },
    { route: "/books", authed: true },
    { route: "/summaries", authed: true },
    { route: "/folders", authed: true },
    { route: "/checkout", authed: true },
  ];
  for (const lang of ["ar", "he"] as const) {
    for (const { route, authed } of pages) {
      test(`${lang} ${route} is mostly in ${lang}`, async ({ page }) => {
        if (authed) await startAuthed(page, lang, route, `coverage${route}`);
        else await startGuest(page, lang, route);
        await expect(page.getByRole("heading").first()).toBeVisible();
        const share = await scriptShare(page, lang, "main, body");
        note("script-share", `${lang} ${route}: ${(share * 100).toFixed(0)}%`);
        expect(share, `${lang} ${route} share of ${lang}-script letters`).toBeGreaterThan(0.5);
        expect(rawLeaks(await bodyText(page))).toEqual([]);
        expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
      });
    }
  }
});
