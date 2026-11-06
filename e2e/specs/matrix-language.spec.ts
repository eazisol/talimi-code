import { API_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  loginViaUi,
  readToken,
  registerUser,
  signInWithToken,
  test,
} from "../support/fixtures";
import {
  LANGS,
  LANG_STORAGE_KEY,
  VIEWPORTS,
  chooseLanguage,
  expectHealthyPage,
  probeErrors,
  readAccountLocale,
  setAccountLocale,
} from "../support/lang";

/**
 * Language persistence: guest language (localStorage) and account language (profile locale),
 * changed through the real globe switcher, then restored after reload / in a fresh browser
 * context after logging in.
 */

for (const { code: lang, dir } of LANGS.filter((l) => l.code !== "en")) {
  test.describe(`language persistence (${lang})`, () => {
    test("account: switcher saves the locale; reload and a fresh context + login restore it", async ({
      page,
      browser,
    }) => {
      const user = await registerUser(page.request, `Persist-${lang}`);
      const probe = probeErrors(page);
      await signInWithToken(page, user.token);
      await gotoApp(page, "/dashboard");
      await expect(page.locator("html")).toHaveAttribute("lang", "en");
      await chooseLanguage(page, lang);
      await expect(page.locator("html")).toHaveAttribute("dir", dir);
      await expect.poll(() => readAccountLocale(page.request, user.token)).toBe(lang);

      // Reload keeps it (guest storage + account locale agree).
      await page.waitForLoadState("networkidle");
      await gotoApp(page, "/dashboard");
      await expectHealthyPage(page, lang, `${lang} after reload`, probe.errors);
      expect(await page.evaluate((k) => localStorage.getItem(k), LANG_STORAGE_KEY)).toBe(lang);

      // Fresh context = empty localStorage: the language must come back from the profile.
      const fresh = await browser.newContext({ locale: "en-US" });
      try {
        const page2 = await fresh.newPage();
        const probe2 = probeErrors(page2);
        await gotoApp(page2, "/login");
        await expect(page2.locator("html")).toHaveAttribute("lang", "en");
        await loginViaUi(page2, user.email, user.password);
        await expect(page2).toHaveURL(/\/dashboard$/);
        await expect(page2.locator("html")).toHaveAttribute("lang", lang);
        await expect(page2.locator("html")).toHaveAttribute("dir", dir);
        await page2.waitForLoadState("networkidle");
        await expectHealthyPage(page2, lang, `${lang} fresh context`, probe2.errors);
      } finally {
        await fresh.close();
      }
    });

    test("account: locale set on the profile (API) is applied on a fresh login", async ({
      browser,
      request,
    }) => {
      const user = await registerUser(request, `ProfileLocale-${lang}`);
      await setAccountLocale(request, user.token, lang);
      const me = await request.get(`${API_URL}/auth/me`, { headers: authHeaders(user.token) });
      expect(me.status()).toBe(200);
      const context = await browser.newContext();
      try {
        const page = await context.newPage();
        await loginViaUi(page, user.email, user.password);
        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(page.locator("html")).toHaveAttribute("lang", lang);
        await expect(page.locator("html")).toHaveAttribute("dir", dir);
      } finally {
        await context.close();
      }
    });

    test("guest: switcher choice persists across reload and routes via localStorage", async ({
      page,
    }) => {
      const probe = probeErrors(page);
      await gotoApp(page, "/login");
      await expect(page.locator("html")).toHaveAttribute("lang", "en");
      await chooseLanguage(page, lang);
      expect(await page.evaluate((k) => localStorage.getItem(k), LANG_STORAGE_KEY)).toBe(lang);
      await page.waitForLoadState("networkidle");
      await gotoApp(page, "/login");
      await expectHealthyPage(page, lang, `${lang} guest reload`, probe.errors);
      await gotoApp(page, "/forgot-password");
      await expectHealthyPage(page, lang, `${lang} guest other route`, probe.errors);
      // Guest choice must not touch any account.
      expect(await readToken(page)).toBeNull();
    });

    test("phone: switcher in the menu sheet switches and saves the account language", async ({
      browser,
      request,
    }) => {
      const user = await registerUser(request, `PhoneLang-${lang}`);
      const context = await browser.newContext({
        viewport: VIEWPORTS.mobile,
        isMobile: true,
        hasTouch: true,
      });
      try {
        const page = await context.newPage();
        await signInWithToken(page, user.token);
        await gotoApp(page, "/dashboard");
        await chooseLanguage(page, lang, true);
        await expect(page.locator("html")).toHaveAttribute("dir", dir);
        await expect.poll(() => readAccountLocale(request, user.token)).toBe(lang);
      } finally {
        await context.close();
      }
    });
  });
}
