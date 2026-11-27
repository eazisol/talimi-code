import type { Page } from "@playwright/test";
import { API_URL } from "../support/env";
import {
  expect,
  gotoApp,
  note,
  registerUser,
  shot,
  signInWithToken,
  test,
} from "../support/fixtures";

const PHONE = { width: 390, height: 844 };

async function horizontalOverflow(page: Page) {
  return page.evaluate(() => {
    const doc = document.documentElement;
    return Math.max(doc.scrollWidth, document.body.scrollWidth) - window.innerWidth;
  });
}

async function chooseArabic(page: Page) {
  await page.getByTestId("language-switcher").locator("visible=true").first().click();
  await page.getByRole("menuitem", { name: "العربية" }).click();
  await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
}

test.describe("Flow 6 - mobile viewport (390x844)", () => {
  test.use({ viewport: PHONE, isMobile: true, hasTouch: true });

  test("dashboard has no horizontal overflow and the menu sheet navigates", async ({ page }) => {
    const user = await registerUser(page.request, "Mobile");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/dashboard");
    await expect(page.getByRole("button", { name: "Log out" })).toBeVisible();
    await expect(page.locator("main [aria-busy='true']")).toHaveCount(0);

    expect(
      await horizontalOverflow(page),
      "dashboard scrollWidth - innerWidth",
    ).toBeLessThanOrEqual(0);
    await expect(page.getByRole("navigation", { name: "Primary" })).toBeVisible();
    await shot(page, "06-mobile-dashboard");

    // The top-bar switcher is hidden below `sm`; phones use the one in the menu
    // sheet (AUD-P2-005 / row 53). It is labelled with the translated "Language".
    await expect(page.getByRole("button", { name: "Change language" })).toBeHidden();

    await page.getByRole("button", { name: "Open menu" }).click();
    const sheet = page.getByRole("dialog");
    await expect(sheet).toBeVisible();
    const switcherInSheet = sheet.getByRole("button", { name: "Language", exact: true });
    await expect(switcherInSheet).toBeVisible();
    const box = await switcherInSheet.boundingBox();
    expect(box?.height ?? 0, "touch target height").toBeGreaterThanOrEqual(40);
    await shot(page, "06-mobile-menu-open");

    await sheet.getByRole("link", { name: "Courses", exact: true }).click();
    await expect(page).toHaveURL(/\/courses$/);
    await expect(sheet).toBeHidden();

    // Page actions (e.g. "New course") live in the header slot, which is sm+ only.
    const newCourseVisible = await page.getByRole("button", { name: "New course" }).isVisible();
    note("mobile-courses-new-course-button", newCourseVisible ? "visible" : "NOT visible on phone");
  });

  test("language can be changed from the app-shell menu on a phone and is saved", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "MobileLang");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/dashboard");
    await expect(page.getByRole("button", { name: "Log out" })).toBeVisible();

    await page.getByRole("button", { name: "Open menu" }).click();
    const sheet = page.getByRole("dialog");
    await sheet.getByRole("button", { name: "Language", exact: true }).click();
    await page.getByRole("menuitem", { name: "العربية" }).click();

    await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
    await expect(page.locator("html")).toHaveAttribute("lang", "ar");
    expect(await horizontalOverflow(page), "overflow after switching").toBeLessThanOrEqual(0);
    await shot(page, "06-mobile-menu-language-arabic");

    // The choice is saved on the account (PUT /profile {locale}).
    await expect
      .poll(
        async () => {
          const res = await page.request.get(`${API_URL}/auth/me`, {
            headers: { Authorization: `Bearer ${user.token}`, Accept: "application/json" },
          });
          const body = await res.json();
          return (body.user ?? body.data ?? body).locale;
        },
        { timeout: 10_000 },
      )
      .toBe("ar");
  });

  test("key pages render on a phone", async ({ page }) => {
    const user = await registerUser(page.request, "MobilePages");
    await signInWithToken(page, user.token);
    const apiFailures: string[] = [];
    page.on("response", (response) => {
      if (response.url().startsWith(API_URL) && response.status() >= 400) {
        apiFailures.push(`${response.status()} ${response.request().method()} ${response.url()}`);
      }
    });
    const pages: Array<[string, RegExp | string]> = [
      ["/summaries", /.+/],
      ["/courses", /.+/],
      ["/books", /.+/],
      ["/checkout", "Choose your plan"],
      ["/pricing", /.+/],
    ];
    for (const [route, heading] of pages) {
      await gotoApp(page, route);
      await expect
        .soft(page.getByRole("heading", { name: "Sign in to continue" }), "still signed in")
        .toHaveCount(0);
      if (apiFailures.length) note("api-failures", `${route}: ${apiFailures.splice(0).join(", ")}`);
      await expect(page.getByRole("heading", { name: heading }).first()).toBeVisible();
      await expect(page.getByText("This page didn't load")).toHaveCount(0);
      const overflow = await horizontalOverflow(page);
      note("mobile-overflow", `${route}: ${overflow}px`);
      await shot(page, `06-mobile${route.replace(/\//g, "-")}`);
    }
  });

  test("marketing header language switcher works on a phone and sets dir=rtl", async ({ page }) => {
    await gotoApp(page, "/");
    // Marketing SiteHeader keeps the switcher visible on phones (not AppShell's sm:hidden top bar).
    await expect(page.getByTestId("language-switcher").locator("visible=true").first()).toBeVisible();
    await chooseArabic(page);
    note("html-lang-after-arabic", (await page.locator("html").getAttribute("lang")) ?? "(none)");
    await shot(page, "06-mobile-home-rtl");
  });
});

test.describe("Flow 6 - RTL", () => {
  test("switching the app to Arabic sets <html dir=rtl> and survives reload", async ({ page }) => {
    const user = await registerUser(page.request, "Rtl");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/dashboard");
    await expect(page.locator("html")).toHaveAttribute("dir", "ltr");
    // The switcher only saves the choice on the account once the account has loaded, so wait for
    // the signed-in shell before switching; otherwise the server's locale wins after a reload.
    await expect(page.getByRole("button", { name: "Log out" })).toBeVisible();

    const saved = page.waitForResponse(
      (response) =>
        response.url().startsWith(API_URL) &&
        response.url().includes("/profile") &&
        response.request().method() === "PUT",
    );
    await chooseArabic(page);
    expect((await saved).ok(), "PUT /profile saved the language").toBe(true);

    await page.waitForLoadState("networkidle");
    await page.reload();
    await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
    await expect(page.getByRole("button", { name: "تسجيل الخروج" })).toBeVisible();
    await shot(page, "06-dashboard-rtl");
  });
});
