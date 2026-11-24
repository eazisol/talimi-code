import { execFileSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { expect, gotoApp, registerUser, signInWithToken, test } from "../support/fixtures";
import { VIEWPORTS } from "../support/lang";

/**
 * Summary display regressions found on live staging:
 *  - the summary body could be blank after a hard reload,
 *  - the summaries list showed every summary as "Processing" and "0 min",
 *  - LaTeX-style chemistry ($H_2O$) and markdown tables rendered badly.
 *
 * The summary is seeded straight into the DISPOSABLE sqlite DB (ai-seed.php); no AI
 * provider is called.
 */

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, "..", "..");
const backendDir = process.env.E2E_BACKEND_DIR ?? path.join(root, "backend");

function seed(userId: number, kind: "table" | "math" | "en") {
  const out = execFileSync(
    "php",
    [path.join(root, "e2e/support/ai-seed.php"), backendDir, String(userId), kind, ""],
    { encoding: "utf8" },
  );
  return JSON.parse(out.trim().split("\n").pop() as string) as { summary_id: number };
}

test.describe("Summary display regressions", () => {
  test("hard reloads never leave the summary body blank (10 reloads, desktop)", async ({ page }) => {
    // Each hard load makes ~9 API calls and the API allows 60 per minute, so reloads are paced.
    test.setTimeout(240_000);
    const user = await registerUser(page.request, "SumReload");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);

    for (let i = 0; i < 10; i += 1) {
      if (i > 0) await page.waitForTimeout(7_000);
      await gotoApp(page, `/summaries/${summary_id}`);
      await expect(
        page.locator("[contenteditable]").first(),
        `reload ${i + 1}: body is filled`,
      ).toContainText("Cell biology", { timeout: 15_000 });
    }
  });

  test("hard reloads keep the body on a phone viewport too", async ({ page }) => {
    const user = await registerUser(page.request, "SumReloadPhone");
    const { summary_id } = seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.mobile);
    await signInWithToken(page, user.token);

    for (let i = 0; i < 4; i += 1) {
      await gotoApp(page, `/summaries/${summary_id}`);
      await expect(page.locator("[contenteditable]").first()).toContainText("Cell biology", {
        timeout: 15_000,
      });
    }
    const overflow = await page.evaluate(
      () => document.documentElement.scrollWidth > document.documentElement.clientWidth,
    );
    expect(overflow, "no horizontal page scroll at 390px").toBe(false);
  });

  test("the list shows a ready summary as Completed with its real duration", async ({ page }) => {
    const user = await registerUser(page.request, "SumList");
    seed(user.id, "en");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);
    await gotoApp(page, "/summaries");

    const card = page.getByText("Cell biology").first();
    await expect(card).toBeVisible();
    await expect(page.getByText(/Completed/i).first()).toBeVisible();
    await expect(page.getByText(/Processing/i)).toHaveCount(0);
    await expect(page.getByText(/27 min/)).toBeVisible();
    await expect(page.getByText(/\b0 min/)).toHaveCount(0);
  });

  test("markdown tables and chemistry notation render as real elements", async ({ page }) => {
    const user = await registerUser(page.request, "SumMath");
    const table = seed(user.id, "table");
    const math = seed(user.id, "math");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, user.token);

    await gotoApp(page, `/summaries/${table.summary_id}`);
    const body = page.locator("[contenteditable]").first();
    await expect(body.locator("table")).toHaveCount(1);
    await expect(body.locator("td")).toHaveCount(4);

    await gotoApp(page, `/summaries/${math.summary_id}`);
    const text = page.locator("[contenteditable]").first();
    await expect(text.locator("sub").first()).toBeVisible();
    await expect(text).not.toContainText("$H_2O$");
    await expect(text).toContainText("→");
    // A plain price is left exactly as written.
    await expect(text).toContainText("$5 or $6");
  });
});
