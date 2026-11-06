import type { Page } from "@playwright/test";
import {
  expect,
  gotoApp,
  loginViaUi,
  note,
  registerUser,
  shot,
  test,
  uniqueSuffix,
} from "../support/fixtures";
import { API_URL, BASE_URL } from "../support/env";
import { findResetLink, mailLogOffset } from "../support/mail-log";

const NEW_PASSWORD = "E2e-N3w-Passw0rd!";

async function requestReset(page: Page, email: string) {
  await gotoApp(page, "/forgot-password");
  await page.locator("#email").fill(email);
  await page.locator("form").getByRole("button").click();
}

test.describe("Flow 2 - forgot / reset password", () => {
  test("reset link from the mail log sets a new password; old one stops working", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "Reset");
    const offset = mailLogOffset();

    await requestReset(page, user.email);
    await expect(page.getByRole("heading", { name: "Check your inbox" })).toBeVisible();
    await shot(page, "02-forgot-password-sent");

    let link: string | null = null;
    await expect
      .poll(() => (link = findResetLink(user.email, offset)), {
        message: "reset link written to the Laravel mail log (MAIL_MAILER=log)",
        timeout: 15_000,
      })
      .not.toBeNull();
    const resetUrl = new URL(link!);
    note("reset-link-origin", resetUrl.origin);
    expect
      .soft(resetUrl.origin, "FRONTEND_URL should point at the frontend under test")
      .toBe(new URL(BASE_URL).origin);
    expect(resetUrl.searchParams.get("token")).toBeTruthy();

    // Open the link on the frontend under test (path + query from the email).
    await gotoApp(page, `${resetUrl.pathname}${resetUrl.search}`);
    await page.locator("#password").fill(NEW_PASSWORD);
    await page.locator("#confirmation").fill(NEW_PASSWORD);
    await shot(page, "02-reset-password-form");
    await page.locator("form").getByRole("button").click();
    await expect(page).toHaveURL(/\/login$/);

    // Old password is rejected.
    await loginViaUi(page, user.email, user.password);
    await expect(page.getByRole("alert")).toContainText(/invalid credentials/i);
    await expect(page).toHaveURL(/\/login/);

    // New password works.
    await loginViaUi(page, user.email, NEW_PASSWORD);
    await expect(page).toHaveURL(/\/dashboard$/);
    await shot(page, "02-login-with-new-password");

    // The link is single-use.
    await page.evaluate(() => window.localStorage.clear());
    await gotoApp(page, `${resetUrl.pathname}${resetUrl.search}`);
    await page.locator("#password").fill("Another-Passw0rd!");
    await page.locator("#confirmation").fill("Another-Passw0rd!");
    await page.locator("form").getByRole("button").click();
    await expect(page.getByRole("alert")).toContainText(/reset failed/i);
    await expect(page).toHaveURL(/\/reset-password/);
  });

  test("unknown email gets the same generic confirmation and no mail", async ({ page }) => {
    const known = await registerUser(page.request, "Known");
    const unknownEmail = `e2e-nobody-${uniqueSuffix()}@example.test`;

    // API: identical status and body for known and unknown addresses.
    const knownRes = await page.request.post(`${API_URL}/auth/forgot-password`, {
      headers: { Accept: "application/json" },
      data: { email: known.email },
    });
    const unknownRes = await page.request.post(`${API_URL}/auth/forgot-password`, {
      headers: { Accept: "application/json" },
      data: { email: unknownEmail },
    });
    expect(unknownRes.status()).toBe(knownRes.status());
    expect(await unknownRes.json()).toEqual(await knownRes.json());

    const offset = mailLogOffset();
    await requestReset(page, unknownEmail);
    await expect(page.getByRole("heading", { name: "Check your inbox" })).toBeVisible();
    await expect(page.getByRole("alert")).toHaveCount(0);
    await shot(page, "02-forgot-password-unknown-email");
    expect(findResetLink(unknownEmail, offset)).toBeNull();
  });

  test("bad, expired-looking or incomplete reset links show an error", async ({ page }) => {
    const user = await registerUser(page.request, "BadToken");

    await gotoApp(
      page,
      `/reset-password?token=${"0".repeat(64)}&email=${encodeURIComponent(user.email)}`,
    );
    await page.locator("#password").fill(NEW_PASSWORD);
    await page.locator("#confirmation").fill(NEW_PASSWORD);
    await page.locator("form").getByRole("button").click();
    await expect(page.getByRole("alert")).toContainText(/reset failed/i);
    await expect(page).toHaveURL(/\/reset-password/);
    await shot(page, "02-reset-password-bad-token");

    // The original password still works - nothing was changed.
    const login = await page.request.post(`${API_URL}/auth/login`, {
      headers: { Accept: "application/json" },
      data: { email: user.email, password: user.password },
    });
    expect(login.status()).toBe(200);

    // Link without token/email is rejected client-side.
    await gotoApp(page, "/reset-password");
    await page.locator("#password").fill(NEW_PASSWORD);
    await page.locator("#confirmation").fill(NEW_PASSWORD);
    await page.locator("form").getByRole("button").click();
    await expect(page.getByRole("alert")).toContainText(/invalid or incomplete/i);
  });
});
