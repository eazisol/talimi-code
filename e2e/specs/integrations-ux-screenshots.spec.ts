import path from "node:path";
import { fileURLToPath } from "node:url";
import { expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import { createAdmin, phpEval } from "../support/roles";

/**
 * Captures one full-page screenshot per Admin > Integrations tab for UX review evidence.
 * Set UX_SHOT_DIR to the destination folder (before/ or after/).
 */
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "../..");
const OUT =
  process.env.UX_SHOT_DIR ??
  path.join(ROOT, "audit/remediation/integrations-ux-2026-12-02/before");

const TABS = [
  "ai_settings",
  "gemini",
  "openai",
  "google_oauth",
  "google_calendar",
  "google_drive",
  "smtp",
  "webxceed",
  "reverb",
  "whatsapp_green_api",
  "aws_storage",
  "payments",
] as const;

test.describe("Admin Integrations UX screenshots", () => {
  test("capture all 12 integration tabs", async ({ page, request }) => {
    test.setTimeout(300_000);
    const admin = await createAdmin(request, "UxShotAdmin");
    phpEval(
      `App\\Models\\User::whereKey($args['id'])->update(['admin_permissions' => ['integrations.*']]); echo json_encode(true);`,
      { id: admin.id },
    );
    await signInWithToken(page, admin.token);

    for (const key of TABS) {
      let visible = false;
      for (let attempt = 0; attempt < 3 && !visible; attempt++) {
        if (attempt > 0) await page.waitForTimeout(2_500);
        await gotoApp(page, `/admin/integrations?tab=${key}`);
        const panel = page.getByTestId(`integration-panel-${key}`);
        try {
          await expect(panel).toBeVisible({ timeout: 25_000 });
          visible = true;
        } catch {
          const err = page.getByTestId("integrations-error");
          if (await err.isVisible().catch(() => false)) {
            await page.getByRole("button", { name: /refresh|إعادة|רענן/i }).click().catch(() => undefined);
          }
        }
      }
      await expect(page.getByTestId(`integration-panel-${key}`)).toBeVisible({ timeout: 30_000 });
      // Expand Advanced so the screenshot includes the full configuration surface.
      const advanced = page.getByTestId("section-advanced").getByRole("button").first();
      if (await advanced.isVisible().catch(() => false)) {
        if ((await advanced.getAttribute("data-state")) !== "open") {
          await advanced.click();
        }
      }
      await page.waitForTimeout(500);
      await page.screenshot({
        path: path.join(OUT, `${key}.png`),
        fullPage: true,
      });
      // Stay under the per-user API throttle while walking all tabs.
      await page.waitForTimeout(1_200);
    }
  });
});
