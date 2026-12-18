import {
  expect,
  gotoApp,
  loginViaUi,
  note,
  readToken,
  registerUser,
  shot,
  signInWithToken,
  test,
  waitForHydration,
} from "../support/fixtures";
import { API_URL } from "../support/env";

test.describe("Flow 7 - error states", () => {
  test("wrong password shows an error and keeps the user signed out", async ({ page }) => {
    const user = await registerUser(page.request, "WrongPw");
    await loginViaUi(page, user.email, "definitely-not-the-password");
    await expect(page.getByRole("alert")).toContainText(/invalid credentials/i);
    await expect(page).toHaveURL(/\/login/);
    expect(await page.evaluate(() => window.localStorage.getItem("talimi.auth.token"))).toBeNull();
    await shot(page, "07-login-wrong-password");
  });

  test("unknown route renders the 404 page", async ({ page }) => {
    const response = await gotoApp(page, "/this-route-does-not-exist-e2e");
    note("404-http-status", String(response?.status()));
    await expect(page.getByRole("heading", { name: "404" })).toBeVisible();
    await expect(page.getByRole("heading", { name: "Page not found" })).toBeVisible();
    await expect(page.getByRole("link", { name: "Go home" })).toBeVisible();
    await shot(page, "07-not-found");
  });

  test("API 500 on the dashboard shows a graceful error with retry", async ({ page }) => {
    const user = await registerUser(page.request, "Api500");
    await signInWithToken(page, user.token);
    await page.route(`${API_URL}/dashboard`, (route) =>
      route.fulfill({
        status: 500,
        contentType: "application/json",
        headers: { "access-control-allow-origin": "*" },
        body: JSON.stringify({ message: "Server Error" }),
      }),
    );
    await gotoApp(page, "/dashboard");
    await expect(page.getByRole("alert")).toBeVisible();
    await expect(page.getByRole("alert")).toContainText(/server error/i);
    await expect(page.getByRole("button", { name: "Try again" })).toBeVisible();
    // The shell stays usable.
    await expect(page.getByRole("button", { name: "Log out" })).toBeVisible();
    await expect(page.getByText("This page didn't load")).toHaveCount(0);
    await shot(page, "07-dashboard-api-500");
  });

  test("network failure on the dashboard shows a graceful error", async ({ page }) => {
    const user = await registerUser(page.request, "ApiDown");
    await signInWithToken(page, user.token);
    await page.route(`${API_URL}/dashboard`, (route) => route.abort("connectionrefused"));
    await gotoApp(page, "/dashboard");
    await expect(page.getByRole("alert")).toContainText(/unable to reach talimi/i);
    await expect(page.getByRole("button", { name: "Try again" })).toBeVisible();
    await expect(page.getByText("This page didn't load")).toHaveCount(0);
    await shot(page, "07-dashboard-network-error");
  });

  test("session survives a transient /auth/me server error", async ({ page }) => {
    const user = await registerUser(page.request, "MeFlaky");
    await signInWithToken(page, user.token);
    let failures = 1;
    await page.route(`${API_URL}/auth/me`, (route) =>
      failures-- > 0
        ? route.fulfill({
            status: 503,
            contentType: "application/json",
            headers: { "access-control-allow-origin": "*" },
            body: JSON.stringify({ message: "Service Unavailable" }),
          })
        : route.fallback(),
    );
    await gotoApp(page, "/dashboard");
    // The token survives the failed check and the automatic retry restores the session.
    await expect(page.getByRole("button", { name: "Log out" })).toBeVisible({ timeout: 15_000 });
    expect(await readToken(page)).toBe(user.token);
    await page.reload();
    await waitForHydration(page);
    await expect(page.getByRole("button", { name: "Log out" })).toBeVisible();
    expect(await readToken(page)).toBe(user.token);
  });

  test("session survives a 429 and a network failure on /auth/me", async ({ page }) => {
    const user = await registerUser(page.request, "MeLimited");
    await signInWithToken(page, user.token);
    let calls = 0;
    await page.route(`${API_URL}/auth/me`, (route) => {
      calls += 1;
      if (calls === 1) {
        return route.fulfill({
          status: 429,
          contentType: "application/json",
          headers: { "access-control-allow-origin": "*", "retry-after": "1" },
          body: JSON.stringify({ message: "Too Many Attempts." }),
        });
      }
      if (calls === 2) return route.abort("connectionrefused");
      return route.fallback();
    });
    await gotoApp(page, "/dashboard");
    await expect(page.getByRole("button", { name: "Log out" })).toBeVisible({ timeout: 20_000 });
    expect(calls).toBeGreaterThanOrEqual(3);
    expect(await readToken(page)).toBe(user.token);
  });

  test("a throttled /auth/me honours Retry-After and never shows the sign-in gate", async ({
    page,
  }) => {
    // The API throttles for 12 s, longer than the old fixed 3 x 2 s retries that gave up and
    // showed "Sign in to continue" although the token was valid.
    test.setTimeout(90_000);
    const user = await registerUser(page.request, "MeThrottled");
    await signInWithToken(page, user.token);
    let firstCall = 0;
    let throttled = 0;
    await page.route(`${API_URL}/auth/me`, (route) => {
      if (!firstCall) firstCall = Date.now();
      if (Date.now() - firstCall < 12_000) {
        throttled += 1;
        return route.fulfill({
          status: 429,
          contentType: "application/json",
          headers: { "access-control-allow-origin": "*", "retry-after": "3" },
          body: JSON.stringify({ message: "Too Many Attempts." }),
        });
      }
      return route.fallback();
    });
    await gotoApp(page, "/dashboard");
    await expect(page.getByText("Sign in to continue")).toHaveCount(0);
    await expect(page.getByRole("button", { name: "Log out" })).toBeVisible({ timeout: 45_000 });
    expect(throttled).toBeGreaterThanOrEqual(2);
    expect(Date.now() - firstCall).toBeGreaterThanOrEqual(12_000);
    expect(await readToken(page)).toBe(user.token);
  });

  test("a genuine 401 from /auth/me still signs the user out and clears the token", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "MeExpired");
    await signInWithToken(page, user.token);
    await page.route(`${API_URL}/auth/me`, (route) =>
      route.fulfill({
        status: 401,
        contentType: "application/json",
        headers: { "access-control-allow-origin": "*" },
        body: JSON.stringify({ message: "Unauthenticated." }),
      }),
    );
    await gotoApp(page, "/dashboard");
    await expect(page.getByRole("link", { name: /log in/i })).toBeVisible({ timeout: 10_000 });
    await expect(page.getByRole("button", { name: "Log out" })).toHaveCount(0);
    expect(await readToken(page)).toBeNull();
  });

  test("session survives navigating away while /auth/me is in flight", async ({ page }) => {
    const user = await registerUser(page.request, "MeAbort");
    await signInWithToken(page, user.token);
    await page.route(`${API_URL}/auth/me`, async (route) => {
      await new Promise((resolve) => setTimeout(resolve, 1_500));
      await route.fallback().catch(() => undefined);
    });
    const meRequested = page.waitForRequest((request) => request.url() === `${API_URL}/auth/me`);
    await page.goto("/dashboard");
    await meRequested;
    await page.unroute(`${API_URL}/auth/me`);
    await gotoApp(page, "/courses");
    await expect(page.getByRole("button", { name: "Log out" })).toBeVisible({ timeout: 10_000 });
    expect(await readToken(page)).toBe(user.token);
  });

  test("network failure on login shows an error instead of hanging", async ({ page }) => {
    await page.route(`${API_URL}/auth/login`, (route) => route.abort("connectionrefused"));
    await loginViaUi(page, "e2e-offline@example.test", "whatever-password");
    await expect(page.getByRole("alert")).toContainText(/unable to reach talimi/i);
    await expect(page.locator("form").getByRole("button")).toBeEnabled();
    await shot(page, "07-login-network-error");
  });
});
