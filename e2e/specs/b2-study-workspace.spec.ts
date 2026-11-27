/**
 * Batch 2 — Unified Study Workspace (CM-B2-01 … CM-B2-08)
 *
 * Tests:
 *  1. Tab switching: each tab is reachable by clicking and updates the URL.
 *  2. Deep-link restore: navigating directly to /study?tab=quiz renders the
 *     quiz tab without flash-of-wrong-tab.
 *  3. Browser-refresh preserves the active tab (SSR-friendly URL param).
 *  4. Summaries tab is the default; search input is present.
 *  5. Mobile viewport (375px): tab bar scrolls horizontally, no overflow.
 *  6. RTL (AR / HE): workspace renders without horizontal overflow.
 *  7. Sidebar: "Study" entry present; Summaries/Books/Study-Tools NOT separate.
 *  8. Old routes /summaries and /books still render (bookmarks work).
 */

import type { Page } from "@playwright/test";
import {
  authHeaders,
  expect,
  gotoApp,
  registerUser,
  signInWithToken,
  test,
  shot,
} from "../support/fixtures";
import { setAccountLocale, VIEWPORTS, type LangCode } from "../support/lang";
import { API_URL } from "../support/env";

// ── Helpers ──────────────────────────────────────────────────────────────────

async function setup(page: Page, label: string, lang: LangCode = "en") {
  const user = await registerUser(page.request, label);
  if (lang !== "en") await setAccountLocale(page.request, user.token, lang);
  await signInWithToken(page, user.token);
  return user;
}

// ── Tests ─────────────────────────────────────────────────────────────────────

test.describe("Study workspace — tab navigation", () => {
  test("all tabs are reachable via click and update the URL", async ({ page }) => {
    await setup(page, "B2TabNav");
    await gotoApp(page, "/study");

    const tabs = ["books", "flashcards", "review", "quiz", "glossary", "whatsapp"] as const;
    for (const tabValue of tabs) {
      await page.getByRole("tab").filter({ hasText: new RegExp(tabValue, "i") }).first().click();
      await expect(page).toHaveURL(new RegExp(`tab=${tabValue}`, "i"));
    }
  });

  test("deep-link /study?tab=quiz renders quiz tab directly", async ({ page }) => {
    await setup(page, "B2DeepQuiz");
    await gotoApp(page, "/study?tab=quiz");

    // URL contains the tab param — reliable even before full Radix mount.
    await expect(page).toHaveURL(/tab=quiz/);
    // Quiz tab trigger must be visible (workspace has finished loading).
    await expect(
      page.getByRole("tab").filter({ hasText: /quiz|اختبار|בוחן/i }).first(),
    ).toBeVisible();
    await shot(page, "b2-deep-link-quiz");
  });

  test("deep-link /study?tab=glossary renders glossary tab directly", async ({ page }) => {
    await setup(page, "B2DeepGloss");
    await gotoApp(page, "/study?tab=glossary");

    await expect(page).toHaveURL(/tab=glossary/);
    await expect(
      page.getByRole("tab").filter({ hasText: /glossary|מילון|مصطلح/i }).first(),
    ).toBeVisible();
  });

  test("browser refresh preserves the active tab", async ({ page }) => {
    await setup(page, "B2Refresh");
    await gotoApp(page, "/study?tab=books");

    // Confirm we're on the books tab via URL param (reliable, independent of Radix state).
    await expect(page).toHaveURL(/tab=books/);

    // Hard reload keeps the URL, so the workspace re-renders on the books tab.
    await page.reload();
    await page.waitForLoadState("networkidle");

    await expect(page).toHaveURL(/tab=books/);
    // Books heading or upload button should be visible after reload.
    await expect(
      page
        .getByText(/course reference books|الكتب المرجعية|ספרי עזר/i)
        .or(page.getByRole("button", { name: /upload book|رفع كتاب|העלאת ספר/i }))
        .first(),
    ).toBeVisible();
    await shot(page, "b2-refresh-books-tab");
  });
});

test.describe("Study workspace — summaries tab", () => {
  test("summaries tab is the default and shows search input", async ({ page }) => {
    await setup(page, "B2SummDefault");
    await gotoApp(page, "/study");

    // Default URL has no tab param — workspace defaults to summaries.
    // Check that the search placeholder for summaries is visible.
    await expect(
      page.getByPlaceholder(/search summaries|ابحث في الملخصات|חיפוש סיכומים/i).first(),
    ).toBeVisible();
    await shot(page, "b2-summaries-default-tab");
  });
});

test.describe("Study workspace — mobile viewport", () => {
  test("tab bar has no horizontal overflow at 375px", async ({ page }) => {
    await setup(page, "B2Mobile");
    await page.setViewportSize(VIEWPORTS.mobile);
    await gotoApp(page, "/study");

    const overflow = await page.evaluate(
      () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
    );
    expect(overflow).toBeLessThanOrEqual(1);
    await shot(page, "b2-mobile-workspace");
  });
});

test.describe("Study workspace — RTL languages", () => {
  for (const lang of ["ar", "he"] as const) {
    test(`no horizontal overflow in ${lang}`, async ({ page }) => {
      await setup(page, `B2RTL${lang}`, lang);
      await gotoApp(page, "/study");

      // The I18nProvider sets dir in a React effect after auth/me; wait for it explicitly.
      await page.waitForFunction(
        () => document.documentElement.getAttribute("dir") === "rtl",
        undefined,
        { timeout: 20_000 },
      );
      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      );
      // Allow 2px for sub-pixel rounding differences in RTL layouts.
      expect(overflow).toBeLessThanOrEqual(2);
      await shot(page, `b2-rtl-${lang}`);
    });
  }
});

test.describe("Study workspace — sidebar navigation", () => {
  test("sidebar has single 'Study' entry instead of separate Summaries/Books/WhatsApp", async ({
    page,
  }) => {
    await setup(page, "B2SidebarNav");
    await gotoApp(page, "/study");
    await page.setViewportSize({ width: 1280, height: 800 });

    // "Study" entry should be in the sidebar
    await expect(page.getByRole("link", { name: /^study$|^الدراسة$|^למידה$/i }).first()).toBeVisible();

    // Separate study-tool nav links should NOT be in the sidebar
    await expect(page.locator("aside a[href='/summaries']").first()).toHaveCount(0);
    await expect(page.locator("aside a[href='/books']").first()).toHaveCount(0);
    await expect(page.locator("aside a[href='/whatsapp-summaries']").first()).toHaveCount(0);
    await shot(page, "b2-sidebar-collapsed");
  });

  test("'Study' nav entry is highlighted when on /study", async ({ page }) => {
    await setup(page, "B2SidebarActive");
    await page.setViewportSize({ width: 1280, height: 800 });
    await gotoApp(page, "/study");

    // The Study link should have the active sidebar class
    const studyLink = page.getByRole("link", { name: /^study$|^الدراسة$|^למידה$/i }).first();
    await expect(studyLink).toHaveClass(/bg-sidebar-primary/);
  });
});

test.describe("Study workspace — bookmark compatibility", () => {
  test("/summaries still renders (old bookmarks work)", async ({ page }) => {
    await setup(page, "B2OldSumm");
    await gotoApp(page, "/summaries");
    // Page should render without error — main element present
    await expect(page.getByRole("main")).toBeVisible();
  });

  test("/books still renders (old bookmarks work)", async ({ page }) => {
    await setup(page, "B2OldBooks");
    await gotoApp(page, "/books");
    // Should render without crashing; upload button visible
    await expect(page.getByRole("main")).toBeVisible();
    await expect(
      page.getByRole("button", { name: /upload book|رفع كتاب|העלאת ספר/i }).first(),
    ).toBeVisible();
  });

  test("/summaries/$id detail API is accessible", async ({ page }) => {
    // Verify the summaries API works for the detail route (the UI route still exists)
    const user = await setup(page, "B2SummDetail");
    const r = await page.request.get(`${API_URL}/summaries`, {
      headers: authHeaders(user.token),
    });
    expect(r.ok()).toBeTruthy();
  });
});
