import { API_URL, DEFAULT_PASSWORD } from "../support/env";
import {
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
  expectHealthyPage,
  probeErrors,
  requestResetLink,
  setGuestLang,
  LANG_STORAGE_KEY,
} from "../support/lang";

/**
 * Login / logout / password reset / error handling in every language. Expected text is never
 * hard-coded: assertions use roles, URLs, element presence and "non-empty" checks.
 */

const NEW_PASSWORD = "E2e-N3w-Passw0rd!";
const LOGOUT_BUTTON = "header button:has(svg.lucide-log-out)";

function corsHeaders() {
  return { "access-control-allow-origin": "*" };
}

for (const { code: lang } of LANGS) {
  test.describe(`matrix flows (${lang})`, () => {
    test(`wrong password: visible non-empty alert, still signed out`, async ({ page }) => {
      const user = await registerUser(page.request, `Wrong-${lang}`);
      const probe = probeErrors(page);
      await setGuestLang(page, lang);
      await loginViaUi(page, user.email, "definitely-not-the-password");
      const alert = page.getByRole("alert").filter({ hasText: /\S/ });
      await expect(alert.first()).toBeVisible();
      await expect(page).toHaveURL(/\/login/);
      expect(await readToken(page)).toBeNull();
      await expect(page.locator("form").getByRole("button")).toBeEnabled();
      await expectHealthyPage(page, lang, `${lang} wrong password`, probe.errors);
    });

    test(`login -> dashboard -> logout clears the session and keeps the language`, async ({
      page,
    }) => {
      const user = await registerUser(page.request, `Logout-${lang}`);
      const probe = probeErrors(page);
      await setGuestLang(page, lang);
      await loginViaUi(page, user.email, user.password);
      await expect(page).toHaveURL(/\/dashboard$/);
      await expect(page.locator(LOGOUT_BUTTON)).toBeVisible();
      // Account locale was "en" at registration; once signed in the account language wins.
      expect(await readToken(page)).toBeTruthy();
      await page.waitForLoadState("networkidle");
      await page.locator(LOGOUT_BUTTON).click();
      await expect.poll(() => readToken(page)).toBeNull();
      // Protected pages are gated again, with a way back to /login.
      await gotoApp(page, "/dashboard");
      await expect(page.locator('a[href="/login"]').first()).toBeVisible();
      expect(probe.errors, `${lang} logout errors`).toEqual([]);
      const stored = await page.evaluate((k) => localStorage.getItem(k), LANG_STORAGE_KEY);
      expect(["en", "ar", "he"]).toContain(stored);
    });

    test(`forgot + reset password end to end via the emailed link`, async ({ page }) => {
      const user = await registerUser(page.request, `Reset-${lang}`);
      const probe = probeErrors(page);
      await setGuestLang(page, lang);

      // Forgot-password through the UI; the link is read from the log mailer.
      const { mailLogOffset } = await import("../support/mail-log");
      const offset = mailLogOffset();
      await gotoApp(page, "/forgot-password");
      await page.locator("#email").fill(user.email);
      await page.locator("form").getByRole("button").click();
      await expect(page.locator("#email")).toBeHidden();
      await expect(page.getByRole("alert")).toHaveCount(0);
      const { findResetLink } = await import("../support/mail-log");
      let link: string | null = null;
      await expect
        .poll(() => (link = findResetLink(user.email, offset)), { timeout: 15_000 })
        .not.toBeNull();
      const url = new URL(link!);

      await gotoApp(page, `${url.pathname}${url.search}`);
      await page.locator("#password").fill(NEW_PASSWORD);
      await page.locator("#confirmation").fill(NEW_PASSWORD);
      await page.locator("form").getByRole("button").click();
      await expect(page).toHaveURL(/\/login$/);
      await expectHealthyPage(page, lang, `${lang} after reset`, probe.errors);

      // Old password rejected, new one accepted.
      await loginViaUi(page, user.email, user.password);
      await expect(page.getByRole("alert").filter({ hasText: /\S/ }).first()).toBeVisible();
      await loginViaUi(page, user.email, NEW_PASSWORD);
      await expect(page).toHaveURL(/\/dashboard$/);

      // Single-use link: a second attempt shows an error and stays on the reset page.
      await page.evaluate(() => window.localStorage.removeItem("talimi.auth.token"));
      await gotoApp(page, `${url.pathname}${url.search}`);
      await page.locator("#password").fill("Another-Passw0rd!");
      await page.locator("#confirmation").fill("Another-Passw0rd!");
      await page.locator("form").getByRole("button").click();
      await expect(page.getByRole("alert").filter({ hasText: /\S/ }).first()).toBeVisible();
      await expect(page).toHaveURL(/\/reset-password/);
    });

    test(`reset link with a bad token and an incomplete link show a non-empty error`, async ({
      page,
    }) => {
      const user = await registerUser(page.request, `BadTok-${lang}`);
      const probe = probeErrors(page);
      await setGuestLang(page, lang);
      await gotoApp(
        page,
        `/reset-password?token=${"0".repeat(64)}&email=${encodeURIComponent(user.email)}`,
      );
      await page.locator("#password").fill(NEW_PASSWORD);
      await page.locator("#confirmation").fill(NEW_PASSWORD);
      await page.locator("form").getByRole("button").click();
      await expect(page.getByRole("alert").filter({ hasText: /\S/ }).first()).toBeVisible();
      await expect(page).toHaveURL(/\/reset-password/);
      await gotoApp(page, "/reset-password");
      await page.locator("#password").fill(NEW_PASSWORD);
      await page.locator("#confirmation").fill(NEW_PASSWORD);
      await page.locator("form").getByRole("button").click();
      await expect(page.getByRole("alert").filter({ hasText: /\S/ }).first()).toBeVisible();
      await expectHealthyPage(page, lang, `${lang} bad reset link`, probe.errors);
    });

    test(`unknown route renders a 404 with a way home`, async ({ page }) => {
      const probe = probeErrors(page);
      await setGuestLang(page, lang);
      await gotoApp(page, "/definitely/not/a/route");
      await expect(page.getByRole("heading", { name: "404" })).toBeVisible();
      await expect(page.locator('a[href="/"]').first()).toBeVisible();
      await expectHealthyPage(page, lang, `${lang} 404`, probe.errors);
    });

    test(`API 500 on the dashboard: graceful alert, retry, shell stays usable`, async ({
      page,
    }) => {
      const user = await registerUser(page.request, `Api500-${lang}`);
      await signInWithToken(page, user.token);
      const { setAccountLocale } = await import("../support/lang");
      await setAccountLocale(page.request, user.token, lang);
      const probe = probeErrors(page);
      await page.route(`${API_URL}/dashboard`, (route) =>
        route.fulfill({
          status: 500,
          contentType: "application/json",
          headers: corsHeaders(),
          body: JSON.stringify({ message: "Server Error" }),
        }),
      );
      await gotoApp(page, "/dashboard");
      await expect(page.getByRole("alert").filter({ hasText: /\S/ }).first()).toBeVisible();
      await expect(page.locator("main").getByRole("button").first()).toBeVisible();
      await expect(page.locator(LOGOUT_BUTTON)).toBeVisible();
      // 500s are logged by the browser as "Failed to load resource" (filtered); nothing else.
      await expectHealthyPage(page, lang, `${lang} dashboard 500`, probe.errors);
    });

    test(`network failure on the dashboard and on login: graceful, no hang`, async ({ page }) => {
      const user = await registerUser(page.request, `Net-${lang}`);
      const { setAccountLocale } = await import("../support/lang");
      await setAccountLocale(page.request, user.token, lang);
      const probe = probeErrors(page);
      await signInWithToken(page, user.token);
      await page.route(`${API_URL}/dashboard`, (route) => route.abort("connectionrefused"));
      await gotoApp(page, "/dashboard");
      await expect(page.getByRole("alert").filter({ hasText: /\S/ }).first()).toBeVisible();
      await expect(page.locator("main").getByRole("button").first()).toBeVisible();
      await expectHealthyPage(page, lang, `${lang} dashboard offline`, probe.errors);

      // Login while the API is unreachable (fresh guest page).
      // A genuinely signed-out browser: pages of one context share the signed-in token, and an
      // authenticated visitor is sent away from /login (CM-B6-04).
      const guestContext = await page.context().browser()!.newContext();
      const guest = await guestContext.newPage();
      const guestProbe = probeErrors(guest);
      await setGuestLang(guest, lang);
      await guest.route(`${API_URL}/auth/login`, (route) => route.abort("connectionrefused"));
      await gotoApp(guest, "/login");
      await guest.locator("#email").fill("e2e-offline@example.test");
      await guest.locator("#password").fill(DEFAULT_PASSWORD);
      await guest.locator("form").getByRole("button").click();
      await expect(guest.getByRole("alert").filter({ hasText: /\S/ }).first()).toBeVisible();
      await expect(guest.locator("form").getByRole("button")).toBeEnabled();
      expect(guestProbe.errors, `${lang} login offline errors`).toEqual([]);
      await guestContext.close();
    });
  });
}

// Unused helper import guard (keeps requestResetLink exported API exercised in one place).
test("requestResetLink helper returns a path with token and email", async ({ request }) => {
  const user = await registerUser(request, "HelperCheck");
  const link = await requestResetLink(request, user.email);
  expect(link).toMatch(/^\/reset-password\?/);
  expect(new URLSearchParams(link.split("?")[1]).get("token")).toMatch(/^[0-9a-f]{64}$/i);
});
