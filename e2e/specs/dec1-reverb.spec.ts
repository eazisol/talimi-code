import { expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import { createAdmin, phpEval } from "../support/roles";

/**
 * REAL browser WebSocket delivery through a real Laravel Reverb server (QA/owner request 2026-12-01).
 * Needs the harness started with E2E_REVERB=1 (it then runs `php artisan reverb:start` on a free port and builds the web app with the
 * matching VITE_REVERB_* values). Skipped otherwise. Local verification only: it proves the code path, not the staging server.
 */
test.skip(process.env.E2E_REVERB !== "1", "needs E2E_REVERB=1 (a real Reverb server)");

test("the browser receives the isolated test event through an authenticated WebSocket and the server records it", async ({ page, request }) => {
  const admin = await createAdmin(request, "ReverbAdmin");
  phpEval(`App\\Models\\User::whereKey($args['id'])->update(['admin_permissions' => ['integrations.*']]); echo json_encode(true);`, { id: admin.id });
  await signInWithToken(page, admin.token);

  const frames: string[] = [];
  page.on("websocket", (ws) => ws.on("framereceived", (f) => frames.push(String(f.payload))));

  await gotoApp(page, "/admin/integrations?tab=reverb");
  await expect(page.getByTestId("functional-websocket")).toBeVisible({ timeout: 25_000 });
  await page.getByTestId("run-websocket").click();

  const result = page.getByTestId("result-websocket");
  await expect(result).toBeVisible({ timeout: 30_000 });
  await expect(result).toHaveAttribute("data-status", "connected");
  await expect(result).toContainText("authenticated WebSocket");
  // the frame really travelled over the socket
  expect(frames.some((f) => f.includes("integration.reverb_test"))).toBeTruthy();
});
