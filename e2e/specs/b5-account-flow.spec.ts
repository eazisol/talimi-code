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
import { VIEWPORTS, setAccountLocale, setGuestLang, type LangCode } from "../support/lang";
import { requestResetLink } from "../support/lang";

const PNG = Buffer.from(
  "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==",
  "base64",
);
const PDF = Buffer.from("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
const NEW_PASSWORD = "E2e-B5-N3w-Pass!";

for (const viewport of ["desktop", "mobile"] as const) {
  test.describe(`b5 account journey / ${viewport}`, () => {
    test.use({
      viewport: VIEWPORTS[viewport],
      isMobile: viewport === "mobile",
      hasTouch: viewport === "mobile",
    });

    test("profile edit, avatar, bio, password change, logout, login", async ({ page }) => {
      const user = await registerUser(page.request, `B5Flow-${viewport}`);
      await signInWithToken(page, user.token);

      await gotoApp(page, "/profile/edit");
      await page.locator("#name").fill(`${user.name} Edited`);
      await page.locator("#bio").fill("Studying biology");

      // Wrong type is refused client-side, a PNG is accepted and previewed.
      await page.getByTestId("avatar-input").setInputFiles({
        name: "doc.pdf",
        mimeType: "application/pdf",
        buffer: PDF,
      });
      await page.getByTestId("avatar-input").setInputFiles({
        name: "me.png",
        mimeType: "image/png",
        buffer: PNG,
      });
      await expect(page.locator("main img[src^='blob:']")).toBeVisible();
      await page
        .getByRole("button")
        .filter({ has: page.locator("svg.lucide-save") })
        .click();
      await expect(page).toHaveURL(/\/profile$/);
      await expect(page.locator("main img[src^='blob:']")).toBeVisible();

      const me = await (
        await page.request.get(`${API_URL}/auth/me`, { headers: authHeaders(user.token) })
      ).json();
      expect(me.user.bio).toBe("Studying biology");
      expect(me.user.name).toBe(`${user.name} Edited`);
      expect(me.user.avatar_url).toBeTruthy();
      // The avatar is private: not readable without the token.
      const anon = await page.request.get(me.user.avatar_url, { headers: { Accept: "image/*" } });
      expect(anon.status()).toBe(401);

      // Password change.
      await gotoApp(page, "/profile/settings");
      await page.locator("#current").fill(user.password);
      await page.locator("#new").fill(NEW_PASSWORD);
      await page.locator("#confirm").fill(NEW_PASSWORD);
      const changed = page.waitForResponse(
        (r) => r.url().endsWith("/profile/password") && r.request().method() === "PUT",
      );
      await page.locator("svg.lucide-save").first().click();
      expect((await changed).status()).toBe(200);

      // Logout (API) then log back in with the new password through the UI.
      await page.evaluate(() => window.localStorage.removeItem("talimi.auth.token"));
      await loginViaUi(page, user.email, user.password);
      await expect(page.getByRole("alert")).toBeVisible();
      await loginViaUi(page, user.email, NEW_PASSWORD);
      await expect(page).toHaveURL(/\/dashboard$/);
      expect(await readToken(page)).toBeTruthy();
    });

    test("student verification upload and status", async ({ page }) => {
      const user = await registerUser(page.request, `B5Verify-${viewport}`);
      await signInWithToken(page, user.token);
      await gotoApp(page, "/profile/settings");
      const card = page.getByTestId("student-verification-card");
      await expect(card.getByTestId("verification-status")).toHaveAttribute("data-status", "none");

      await card.getByTestId("verification-file").setInputFiles({
        name: "x.exe",
        mimeType: "application/x-msdownload",
        buffer: Buffer.from("MZ"),
      });
      await expect(card.getByRole("alert")).toBeVisible();

      await card.getByTestId("verification-file").setInputFiles({
        name: "id.pdf",
        mimeType: "application/pdf",
        buffer: PDF,
      });
      await card.getByRole("button").click();
      await expect(card.getByTestId("verification-status")).toHaveAttribute(
        "data-status",
        "pending",
      );
      const status = await (
        await page.request.get(`${API_URL}/student/verification`, {
          headers: authHeaders(user.token),
        })
      ).json();
      expect(status.data.status).toBe("pending");
      expect(status.data.proof_path).toBeUndefined();
    });

    test("assistant report with screenshot reaches the admin-only queue", async ({ page }) => {
      const user = await registerUser(page.request, `B5Report-${viewport}`);
      await signInWithToken(page, user.token);
      await gotoApp(page, "/notifications");
      await page.locator("button.fixed.rounded-2xl").click();
      await page.getByRole("dialog").getByRole("tab").nth(2).click();
      await page.locator("#report-description").fill("The page layout looks broken for me");
      await page.locator("#report-screenshot").setInputFiles({
        name: "shot.png",
        mimeType: "image/png",
        buffer: PNG,
      });
      const sent = page.waitForResponse(
        (r) => r.url().endsWith("/support/reports") && r.request().method() === "POST",
      );
      await page.getByRole("dialog").locator("form button[type=submit]").click();
      expect((await sent).status()).toBe(201);
      const forbidden = await page.request.get(`${API_URL}/admin/support-reports`, {
        headers: authHeaders(user.token),
      });
      expect(forbidden.status()).toBe(403);
    });
  });
}

test.describe("b5 account security UI", () => {
  test("repeated wrong logins show a too-many-attempts message, not the AI cooldown text", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "B5Throttle");
    for (let i = 0; i < 10; i++) {
      const r = await page.request.post(`${API_URL}/auth/login`, {
        headers: { Accept: "application/json" },
        data: { email: user.email, password: "wrong-wrong" },
      });
      expect(r.status()).toBe(401);
    }
    await loginViaUi(page, user.email, "wrong-wrong");
    const alert = page.getByRole("alert");
    await expect(alert).toBeVisible();
    await expect(alert).not.toContainText(/question generator/i);
    await expect(alert).toContainText(/too many attempts/i);
  });

  test("forgot/reset link still works and guests are bounced from account pages", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "B5Reset");
    const link = await requestResetLink(page.request, user.email);
    await gotoApp(page, link);
    await expect(page.locator("#password")).toBeVisible();
    for (const route of ["/profile", "/profile/settings", "/profile/edit", "/support"]) {
      await page.evaluate(() => window.localStorage.removeItem("talimi.auth.token"));
      await gotoApp(page, route);
      await expect(page.locator("body")).not.toContainText(user.email);
    }
  });
});

for (const lang of ["ar", "he"] as LangCode[]) {
  test.describe(`b5 account language ${lang}`, () => {
    test("language persists across reload and the verification card is translated", async ({
      page,
    }) => {
      const user = await registerUser(page.request, `B5Lang-${lang}`);
      await setAccountLocale(page.request, user.token, lang);
      await signInWithToken(page, user.token);
      await gotoApp(page, "/profile/settings");
      await expect(page.locator("html")).toHaveAttribute("lang", lang);
      await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
      const card = page.getByTestId("student-verification-card");
      await expect(card).toBeVisible();
      await expect(card).not.toContainText(/Student verification|Not submitted/);
      await page.reload();
      await expect(page.locator("html")).toHaveAttribute("lang", lang);
    });

    test("guest language persists on the login page", async ({ page }) => {
      await setGuestLang(page, lang);
      await gotoApp(page, "/login");
      await expect(page.locator("html")).toHaveAttribute("lang", lang);
      await page.reload();
      await expect(page.locator("html")).toHaveAttribute("lang", lang);
    });
  });
}
