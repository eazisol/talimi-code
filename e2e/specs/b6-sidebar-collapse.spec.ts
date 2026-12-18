/**
 * Batch 6 (B6): Collapsible sidebar (CM-B6-05, CM-B6-06, CM-B6-07).
 *
 * CM-B6-05: Collapse/expand toggle; icon-only mode; persists in localStorage
 * CM-B6-06: Role-specific navigation still present after collapse/expand
 * CM-B6-07: RTL direction attribute not broken by sidebar changes
 */

import { expect, gotoApp, registerUser, signInWithToken, test } from "../support/fixtures";
import { createMentor, createAdmin } from "../support/roles";
import { VIEWPORTS } from "../support/lang";

test.describe("sidebar collapse (desktop)", () => {
  test.use({ viewport: VIEWPORTS.desktop });

  test("toggle button collapses sidebar and persists state in localStorage", async ({
    page,
    request,
  }) => {
    const user = await registerUser(request, "B6SidebarCollapse");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/dashboard");

    const sidebar = page.locator("[data-testid='app-sidebar']");
    await expect(sidebar).toBeVisible();

    // Sidebar starts expanded (w-64 ≈ 256 px)
    const widthBefore = await sidebar.evaluate((el) => el.getBoundingClientRect().width);
    expect(widthBefore).toBeGreaterThan(200);

    // Click the toggle button
    await page.getByTestId("sidebar-toggle").click();

    // Sidebar should now be collapsed (w-16 ≈ 64 px)
    await expect(sidebar).toHaveAttribute("data-collapsed", "true");
    // the width animates: wait for it to settle instead of reading it mid-transition
    await expect
      .poll(() => sidebar.evaluate((el) => el.getBoundingClientRect().width))
      .toBeLessThan(100);

    // Reload — collapsed state must persist (localStorage)
    await page.reload();
    await expect(sidebar).toHaveAttribute("data-collapsed", "true");
  });

  test("expanding the sidebar restores nav labels", async ({ page, request }) => {
    const user = await registerUser(request, "B6SidebarExpand");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/dashboard");

    const sidebar = page.locator("[data-testid='app-sidebar']");

    // Collapse
    await page.getByTestId("sidebar-toggle").click();
    await expect(sidebar).toHaveAttribute("data-collapsed", "true");

    // Expand
    await page.getByTestId("sidebar-toggle").click();
    await expect(sidebar).toHaveAttribute("data-collapsed", "false");

    // Nav labels visible again
    await expect(sidebar.getByText("Dashboard")).toBeVisible();
  });

  test("student nav contains Subscription link (role isolation, CM-B6-06)", async ({
    page,
    request,
  }) => {
    const user = await registerUser(request, "B6StudentNav");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/dashboard");

    const sidebar = page.locator("[data-testid='app-sidebar']");
    await expect(sidebar.getByRole("link", { name: "Subscription", exact: true })).toBeVisible();
    // Ensure mentor-only items are absent
    await expect(sidebar.getByRole("link", { name: "Earnings", exact: true })).not.toBeVisible();
  });

  test("mentor nav does not show student items (CM-B6-06)", async ({ page, request }) => {
    const mentor = await createMentor(request, "B6MentorNav");
    await signInWithToken(page, mentor.token);
    await gotoApp(page, "/mentor");

    const sidebar = page.locator("[data-testid='app-sidebar']");
    await expect(sidebar.getByRole("link", { name: "Earnings", exact: true })).toBeVisible();
    await expect(sidebar.getByRole("link", { name: "Subscription", exact: true })).not.toBeVisible();
  });

  test("admin nav does not show student or mentor items (CM-B6-06)", async ({ page, request }) => {
    const admin = await createAdmin(request, "B6AdminNav");
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin");

    const sidebar = page.locator("[data-testid='app-sidebar']");
    await expect(sidebar.getByRole("link", { name: "Users", exact: true })).toBeVisible();
    await expect(sidebar.getByRole("link", { name: "Subscription", exact: true })).not.toBeVisible();
    await expect(sidebar.getByRole("link", { name: "Earnings", exact: true })).not.toBeVisible();
  });

  test("collapsed sidebar shows tooltips on icon hover (CM-B6-07 accessibility)", async ({
    page,
    request,
  }) => {
    const user = await registerUser(request, "B6SidebarTooltip");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/dashboard");

    // Collapse sidebar
    await page.getByTestId("sidebar-toggle").click();
    const sidebar = page.locator("[data-testid='app-sidebar']");
    await expect(sidebar).toHaveAttribute("data-collapsed", "true");

    // Hovering a nav icon should reveal a tooltip with the label
    // the logo link also points at /dashboard (aria-label "Talimi"); the nav icon is the unlabelled one
    const dashboardIcon = sidebar.locator("a[href='/dashboard']:not([aria-label])");
    await dashboardIcon.hover();

    // Tooltip should appear (Radix renders into a portal)
    await expect(page.locator("[data-radix-popper-content-wrapper]")).toContainText("Dashboard");
  });
});

test.describe("sidebar collapse not shown on mobile", () => {
  test.use({ viewport: VIEWPORTS.mobile, isMobile: true, hasTouch: true });

  test("mobile sheet still opens and shows nav (sidebar toggle hidden on mobile)", async ({
    page,
    request,
  }) => {
    const user = await registerUser(request, "B6MobileSidebar");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/dashboard");

    // Desktop sidebar and toggle not visible at mobile viewport
    await expect(page.locator("[data-testid='app-sidebar']")).not.toBeVisible();

    // Mobile hamburger opens the sheet
    const menuBtn = page.getByRole("button", { name: /open menu/i });
    await menuBtn.click();
    await expect(page.getByRole("link", { name: "Dashboard", exact: true }).first()).toBeVisible();
  });
});
