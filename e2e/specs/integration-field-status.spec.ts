import type { Page } from "@playwright/test";
import { API_URL, DEFAULT_PASSWORD } from "../support/env";
import { authHeaders, expect, gotoApp, registerUser, signInWithToken, test } from "../support/fixtures";
import { VIEWPORTS, horizontalOverflow } from "../support/lang";
import { phpEval } from "../support/roles";

/**
 * Universal field-level configuration status in Admin > Integrations (local, disposable backend, no provider contacted).
 * Saved/pending status is configuration only: it is never reported as a verified connection.
 */
async function privilegedAdmin(request: import("@playwright/test").APIRequestContext, label: string) {
  // Plain query builder: the backslash-namespaced model call of createAdmin() is mangled by this Windows shell.
  const user = await registerUser(request, label);
  phpEval(
    `app('db')->table('users')->where('id', $args['id'])->update(['role' => 'admin', 'email_verified_at' => now(), 'admin_permissions' => json_encode(['integrations.*'])]); echo json_encode(true);`,
    { id: user.id },
  );
  return user;
}

async function confirmPassword(page: Page) {
  await expect(page.getByTestId("reauth-dialog")).toBeVisible();
  await page.getByTestId("reauth-password").fill(DEFAULT_PASSWORD);
  await page.getByTestId("reauth-confirm").click();
}

test.describe("Integration field status", () => {
  test("a saved pending secret is shown as pending (never 'No value stored'), survives refresh, and is not 'connected'", async ({
    page,
    request,
  }) => {
    const admin = await privilegedAdmin(request, "FieldStatusAdmin");
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/integrations?tab=gemini");
    await expect(page.getByTestId("integration-panel-gemini")).toBeVisible({ timeout: 25_000 });
    await expect(page.getByTestId("config-summary")).toBeVisible();

    const status = page.getByTestId("fieldstatus-api_key");
    await expect(status).toBeVisible();
    await expect(status).toHaveAttribute("data-status", /missing|active|optional/);

    // typing is an unsaved change (amber), saving makes it pending (amber check)
    await page.getByTestId("input-api_key").fill("AIzaSyD-e2e-field-status-secret-0000000000");
    await expect(status).toHaveAttribute("data-status", "unsaved");
    await expect(page.getByTestId("summary-unsaved")).toHaveText("1");
    await page.getByTestId("save-pending").click();
    await page.getByTestId("reauth-dialog").waitFor({ state: "visible", timeout: 8_000 }).then(() => confirmPassword(page)).catch(() => undefined);
    await expect(status).toHaveAttribute("data-status", "pending", { timeout: 20_000 });
    await expect(page.getByTestId("saved-api_key")).toBeVisible();
    await expect(page.getByTestId("summary-pending")).not.toHaveText("0");
    await expect(page.getByTestId("summary-connection")).not.toHaveText(/^(connected|operational)$/i);

    // preserved after a page reload; the secret value itself is never in the page
    await page.reload();
    await expect(page.getByTestId("fieldstatus-api_key")).toHaveAttribute("data-status", "pending", { timeout: 25_000 });
    await expect(page.getByTestId("saved-api_key")).toBeVisible();
    expect(await page.content()).not.toContain("AIzaSyD-e2e-field-status-secret");
  });

  test("every provider shows a compact summary and field statuses without overflowing a phone", async ({ page, request }) => {
    // One page load per registered provider (13 and growing) plus a 2.5 s pause that keeps the loop under the API throttle:
    // the default 120 s budget is shorter than the loop itself, so give it a budget that scales with the provider count.
    test.setTimeout(420_000);
    const admin = await privilegedAdmin(request, "FieldStatusAdmin2");
    await signInWithToken(page, admin.token);
    await page.setViewportSize(VIEWPORTS.mobile);
    const list = await request.get(`${API_URL}/admin/integrations`, { headers: authHeaders(admin.token) });
    const keys: string[] = ((await list.json()).data as { key: string; meta?: { status?: string } }[])
      .filter((i) => !["disabled", "unsupported"].includes(i.meta?.status ?? ""))
      .map((i) => i.key)
      .filter((k) => k !== "payments"); // framework only: no editable fields, so no summary by design
    expect(keys.length).toBeGreaterThanOrEqual(12);
    for (const key of keys) {
      await page.waitForTimeout(2500);
      await gotoApp(page, `/admin/integrations?tab=${key}`);
      await expect(page.getByTestId(`integration-panel-${key}`)).toBeVisible({ timeout: 25_000 });
      await expect(page.getByTestId("config-summary"), key).toBeVisible();
      expect(await horizontalOverflow(page), `${key} overflows on a phone`).toBeFalsy();
    }
  });
});
