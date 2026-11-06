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
  expectHealthyPage,
  probeErrors,
  setAccountLocale,
  setGuestLang,
} from "../support/lang";

/** Guest gates, student-vs-admin boundaries and session persistence on deep links. */

const PROTECTED = ["/dashboard", "/courses", "/books", "/summaries", "/folders", "/checkout"];
const LOGOUT_BUTTON = "header button:has(svg.lucide-log-out)";

for (const { code: lang } of LANGS) {
  test.describe(`access (${lang})`, () => {
    test("guests are gated on every protected route (sign-in prompt, no data, no app shell)", async ({
      page,
    }) => {
      const probe = probeErrors(page);
      await setGuestLang(page, lang);
      for (const route of [...PROTECTED, "/admin", "/mentor"]) {
        await gotoApp(page, route);
        const toLogin = page.locator('a[href="/login"]').first();
        const redirected = /\/login/.test(page.url());
        if (!redirected) await expect(toLogin, `${route}: link to /login`).toBeVisible();
        await expect(page.locator(LOGOUT_BUTTON), `${route}: no logout for a guest`).toHaveCount(0);
        await expect(page.locator("html")).toHaveAttribute("lang", lang);
        expect(await readToken(page)).toBeNull();
      }
      await expectHealthyPage(page, lang, `${lang} guest gate`, probe.errors);
    });

    test("student: admin API answers 403 and admin/mentor pages show the no-access state", async ({
      page,
    }) => {
      const user = await registerUser(page.request, `Student-${lang}`);
      await setAccountLocale(page.request, user.token, lang);

      for (const endpoint of [
        "/admin/forum/stats",
        "/admin/forum/threads",
        "/admin/forum/reports",
      ]) {
        const res = await page.request.get(`${API_URL}${endpoint}`, {
          headers: authHeaders(user.token),
        });
        expect(res.status(), `GET ${endpoint} as student`).toBe(403);
      }
      const noToken = await page.request.get(`${API_URL}/admin/forum/stats`, {
        headers: { Accept: "application/json" },
      });
      expect(noToken.status(), "GET admin endpoint as guest").toBe(401);

      const probe = probeErrors(page);
      await signInWithToken(page, user.token);
      for (const route of ["/admin", "/admin/users", "/admin/orders", "/mentor"]) {
        await gotoApp(page, route);
        // The shell must not render the admin/mentor navigation; a way back must exist.
        await expect(page.locator('a[href="/admin/users"]'), `${route}: admin nav`).toHaveCount(0);
        await expect(
          page.locator('a[href="/mentor/sessions"]'),
          `${route}: mentor nav`,
        ).toHaveCount(0);
        await expect(
          page.locator('a[href="/dashboard"]').first(),
          `${route}: back link`,
        ).toBeVisible();
        await expect(page.getByRole("heading").first()).toBeVisible();
        await expect(page.locator("html")).toHaveAttribute("lang", lang);
      }
      await expectHealthyPage(page, lang, `${lang} student on admin routes`, probe.errors);
    });

    test("deep link and reload keep the session", async ({ page }) => {
      const user = await registerUser(page.request, `Deep-${lang}`);
      await setAccountLocale(page.request, user.token, lang);
      const probe = probeErrors(page);
      await setGuestLang(page, lang);
      await loginViaUi(page, user.email, user.password);
      await expect(page).toHaveURL(/\/dashboard$/);
      await page.waitForLoadState("networkidle");
      const token = await readToken(page);
      expect(token).toBeTruthy();

      for (const route of ["/courses", "/summaries", "/books"]) {
        await gotoApp(page, route);
        await expect(page.locator(LOGOUT_BUTTON), `${route}: still signed in`).toBeVisible();
        await expect(page).toHaveURL(new RegExp(`${route}$`));
        await gotoApp(page, route); // second load = reload of the deep link
        await expect(page.locator(LOGOUT_BUTTON), `${route}: signed in after reload`).toBeVisible();
        expect(await readToken(page)).toBe(token);
        await expect(page.locator("html")).toHaveAttribute("lang", lang);
      }
      await expectHealthyPage(page, lang, `${lang} deep links`, probe.errors);
    });
  });
}
