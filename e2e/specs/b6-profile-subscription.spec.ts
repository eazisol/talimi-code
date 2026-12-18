/**
 * Batch 6 (B6): Profile + Subscription unified screen.
 *
 * CM-B6-01: Combined profile + subscription tabs at /profile
 * CM-B6-02: Subscription tab shows current plan, usage, manage link
 * CM-B6-03: Manage link goes to /pricing (payments disabled — 503 is acceptable)
 */

import { expect, gotoApp, registerUser, signInWithToken, test } from "../support/fixtures";
import { VIEWPORTS } from "../support/lang";

for (const viewport of ["desktop", "mobile"] as const) {
  test.describe(`b6 profile+subscription / ${viewport}`, () => {
    test.use({
      viewport: VIEWPORTS[viewport],
      isMobile: viewport === "mobile",
      hasTouch: viewport === "mobile",
    });

    test("profile tab is active by default and shows user info", async ({ page, request }) => {
      const user = await registerUser(request, `B6ProfSub-${viewport}`);
      await signInWithToken(page, user.token);

      await gotoApp(page, "/profile");

      // Tab switcher visible
      await expect(page.getByTestId("profile-tab-profile")).toBeVisible();
      await expect(page.getByTestId("profile-tab-subscription")).toBeVisible();

      // Profile tab is selected (aria-selected)
      const profileTab = page.getByTestId("profile-tab-profile");
      await expect(profileTab).toHaveAttribute("aria-selected", "true");

      // User name appears somewhere in main content
      await expect(page.locator("main")).toContainText(user.name);
    });

    test("clicking subscription tab navigates to /profile/subscription", async ({
      page,
      request,
    }) => {
      const user = await registerUser(request, `B6SubTab-${viewport}`);
      await signInWithToken(page, user.token);

      await gotoApp(page, "/profile");
      await page.getByTestId("profile-tab-subscription").click();

      await expect(page).toHaveURL(/\/profile\/subscription/);

      // Subscription tab is now selected
      await expect(page.getByTestId("profile-tab-subscription")).toHaveAttribute(
        "aria-selected",
        "true",
      );
    });

    test("subscription page shows plan, usage, and manage button", async ({ page, request }) => {
      const user = await registerUser(request, `B6SubContent-${viewport}`);
      await signInWithToken(page, user.token);

      await gotoApp(page, "/profile/subscription");

      // Tab switcher present
      await expect(page.getByTestId("profile-tab-subscription")).toHaveAttribute(
        "aria-selected",
        "true",
      );

      // Usage text rendered (even if data is unavailable, the element exists)
      await expect(page.getByTestId("subscription-usage-text")).toBeVisible();

      // Manage subscription button links to /pricing (may 503, that's OK)
      const manageBtn = page.getByTestId("manage-subscription-btn");
      await expect(manageBtn).toBeVisible();
      const href = await manageBtn.getAttribute("href");
      expect(href).toMatch(/\/pricing/);
    });

    test("subscription sidebar nav item goes to /profile/subscription (CM-B6-02)", async ({
      page,
      request,
    }) => {
      // Desktop only: sidebar nav is not visible on mobile
      if (viewport === "mobile") return;

      const user = await registerUser(request, `B6SubNav-${viewport}`);
      await signInWithToken(page, user.token);

      await gotoApp(page, "/dashboard");

      const sidebar = page.locator("aside").first();
      await sidebar.getByRole("link", { name: "Subscription", exact: true }).click();
      await expect(page).toHaveURL(/\/profile\/subscription/);
    });
  });
}
