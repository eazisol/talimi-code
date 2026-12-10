import type { APIRequestContext, Page } from "@playwright/test";
import { API_URL, DEFAULT_PASSWORD } from "../support/env";
import { authHeaders, expect, gotoApp, registerUser, signInWithToken, test } from "../support/fixtures";
import { LANGS, horizontalOverflow, setAccountLocale, type LangCode } from "../support/lang";
import { phpEval } from "../support/roles";

/**
 * Integration field status QA matrix (local disposable backend, no provider contacted):
 * every registered provider x EN/AR/HE x desktop/tablet/phone. Checks per page: summary visible, one status badge per editable field
 * with visible text (icon + text, never colour alone), document direction, no horizontal overflow, no secret value anywhere in the page.
 * The save / refresh / clear flow is exercised in the UI for one provider; activation, replacement and rollback status accuracy for ALL
 * providers is covered server-side by IntegrationFieldStatusTest.
 */
const SIZES = {
  desktop: { width: 1280, height: 800 },
  tablet: { width: 768, height: 1024 },
  phone: { width: 390, height: 844 },
} as const;

const SECRET = "AIzaSyD-matrix-secret-0000000000000000";

async function admin(request: APIRequestContext, label: string, lang: LangCode) {
  const user = await registerUser(request, label);
  phpEval(
    `app('db')->table('users')->where('id', $args['id'])->update(['role' => 'admin', 'email_verified_at' => now(), 'admin_permissions' => json_encode(['integrations.*'])]); echo json_encode(true);`,
    { id: user.id },
  );
  await setAccountLocale(request, user.token, lang);
  return user;
}

async function providerKeys(request: APIRequestContext, token: string): Promise<string[]> {
  const list = await request.get(`${API_URL}/admin/integrations`, { headers: authHeaders(token) });
  return ((await list.json()).data as { key: string; meta?: { status?: string } }[])
    .filter((i) => !["disabled", "unsupported"].includes(i.meta?.status ?? ""))
    .map((i) => i.key);
}

async function reauth(page: Page) {
  await page.getByTestId("reauth-dialog").waitFor({ state: "visible", timeout: 8_000 }).then(async () => {
    await page.getByTestId("reauth-password").fill(DEFAULT_PASSWORD);
    await page.getByTestId("reauth-confirm").click();
  }).catch(() => undefined);
}

test.describe("Integration field status matrix", () => {
  for (const lang of LANGS) {
    for (const [sizeName, size] of Object.entries(SIZES)) {
      test(`all providers: ${lang.code} / ${sizeName}`, async ({ page, request }) => {
        test.setTimeout(900_000);
        const user = await admin(request, `FsMatrix${lang.code}${sizeName}`, lang.code);
        await signInWithToken(page, user.token);
        await page.setViewportSize(size);
        const keys = await providerKeys(request, user.token);
        expect(keys.length, "all 13 registered providers are listed").toBeGreaterThanOrEqual(13);

        for (const key of keys) {
          await page.waitForTimeout(6000); // each page load is about 5 API calls: stay under the API rate limit (60/min)
          await gotoApp(page, `/admin/integrations?tab=${key}`);
          const panel = page.getByTestId(`integration-panel-${key}`);
          if (!(await panel.isVisible({ timeout: 20_000 }).catch(() => false))) {
            // one backed-off reload if the API answered 429 (a rate limit, not a UI state); a second miss fails the test
            await page.waitForTimeout(30_000);
            await gotoApp(page, `/admin/integrations?tab=${key}`);
          }
          await expect(panel, key).toBeVisible({ timeout: 25_000 });
          expect(await page.evaluate(() => document.documentElement.dir), `${key} direction`).toBe(lang.dir);

          if (key !== "payments") {
            // payments is a framework-only entry: no editable fields, so no summary by design
            await expect(page.getByTestId("config-summary"), `${key} summary`).toBeVisible();
            const badges = page.locator('[data-testid^="fieldstatus-"]');
            const count = await badges.count();
            for (let i = 0; i < count; i++) {
              const badge = badges.nth(i);
              await expect(badge, `${key} field ${i} has a state`).toHaveAttribute("data-status", /^(active|pending|unsaved|missing|optional)$/);
              expect((await badge.innerText()).trim().length, `${key} field ${i} shows text, not colour only`).toBeGreaterThan(0);
            }
          }

          expect(await horizontalOverflow(page), `${key} overflows (${lang.code}/${sizeName})`).toBeLessThanOrEqual(0);
          expect(await page.content(), `${key} leaks a secret`).not.toContain(SECRET);
        }
      });
    }
  }

  test("save, refresh and clear keep the field status exact (UI)", async ({ page, request }) => {
    const user = await admin(request, "FsMatrixFlow", "en");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/admin/integrations?tab=gemini");
    await expect(page.getByTestId("integration-panel-gemini")).toBeVisible({ timeout: 25_000 });
    const status = page.getByTestId("fieldstatus-api_key");

    await page.getByTestId("input-api_key").fill(SECRET);
    await expect(status).toHaveAttribute("data-status", "unsaved");
    await page.getByTestId("save-pending").click();
    await reauth(page);
    await expect(status).toHaveAttribute("data-status", "pending", { timeout: 20_000 });

    await page.reload();
    await expect(page.getByTestId("fieldstatus-api_key")).toHaveAttribute("data-status", "pending", { timeout: 25_000 });
    expect(await page.content()).not.toContain(SECRET);

    // Clearing is a staged change: 'unsaved' (will be removed when saved) until it is saved; then the field is "missing" again.
    const clear = page.getByTestId("clear-api_key");
    await expect(clear).toBeVisible();
    await clear.click();
    await page.getByTestId("clear-confirm").click();
    await expect(page.getByTestId("fieldstatus-api_key")).toHaveAttribute("data-status", "unsaved");
    await page.getByTestId("save-pending").click();
    await reauth(page);
    await expect(page.getByTestId("fieldstatus-api_key")).toHaveAttribute("data-status", /missing|optional/, { timeout: 20_000 });
    await page.reload();
    await expect(page.getByTestId("fieldstatus-api_key")).toHaveAttribute("data-status", /missing|optional/, { timeout: 25_000 });
  });
});
