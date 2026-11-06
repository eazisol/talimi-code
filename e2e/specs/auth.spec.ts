import {
  authHeaders,
  expect,
  loginViaUi,
  note,
  readToken,
  registerUser,
  shot,
  test,
} from "../support/fixtures";
import { API_URL } from "../support/env";

const PROTECTED_ROUTES = ["/dashboard", "/summaries", "/courses", "/books", "/checkout"];

test.describe("Flow 1 - login, logout and protected routes", () => {
  test("guests are gated on protected routes and sent to /login", async ({ page }) => {
    for (const route of PROTECTED_ROUTES) {
      await page.goto(route);
      // AppShell renders a sign-in gate (it does not change the URL) with a link to /login.
      const gate = page.getByRole("heading", { name: "Sign in to continue" });
      const onLogin = page.locator("#password");
      await expect(gate.or(onLogin)).toBeVisible();
      if (await gate.isVisible()) {
        note(
          "guest-gate",
          `${route}: sign-in gate shown, URL stays ${new URL(page.url()).pathname}`,
        );
      } else {
        note("guest-gate", `${route}: redirected to ${new URL(page.url()).pathname}`);
      }
      // Nothing private is rendered for a guest.
      await expect(page.getByRole("button", { name: "Log out" })).toHaveCount(0);
      expect(await readToken(page)).toBeNull();
    }
    await shot(page, "01-guest-gate-checkout");

    await page.goto("/dashboard");
    await page.getByRole("link", { name: "Log in" }).click();
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.locator("#email")).toBeVisible();
  });

  test("login stores a token, logout clears it and revokes it server-side", async ({ page }) => {
    const user = await registerUser(page.request, "Auth");

    await loginViaUi(page, user.email, user.password);
    await expect(page).toHaveURL(/\/dashboard$/);
    await expect(page.getByRole("button", { name: "Log out" })).toBeVisible();
    const token = await readToken(page);
    expect(token, "token saved in localStorage after login").toBeTruthy();
    await shot(page, "01-dashboard-after-login");

    const me = await page.request.get(`${API_URL}/auth/me`, { headers: authHeaders(token!) });
    expect(me.status()).toBe(200);

    await page.getByRole("button", { name: "Log out" }).click();
    await expect(page).toHaveURL(/\/login$/);
    expect(await readToken(page), "token removed from localStorage on logout").toBeNull();
    await shot(page, "01-login-after-logout");

    // The old token no longer works against the API.
    const after = await page.request.get(`${API_URL}/auth/me`, { headers: authHeaders(token!) });
    expect(after.status()).toBe(401);

    // Back/forward or a direct visit does not show private pages again.
    await page.goto("/dashboard");
    await expect(page.getByRole("heading", { name: "Sign in to continue" })).toBeVisible();
  });
});
