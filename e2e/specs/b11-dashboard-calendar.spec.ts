// e2e-phase: base
import { API_URL } from "../support/env";
import { authHeaders, expect, gotoApp, registerUser, signInWithToken, test } from "../support/fixtures";

/**
 * Batch 11 dashboard audit: a brand-new student gets a working dashboard (empty states, no
 * console errors), the week strip has 7 days, the weekly goal saved through the API shows up,
 * and the dashboard's calendar link opens /calendar.
 */
test("dashboard: empty student, weekly goal, calendar link, no console errors", async ({ page, request }) => {
  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(`pageerror: ${e.message}`));
  page.on("console", (m) => {
    if (m.type() === "error" && !/favicon|Failed to load resource|WebSocket connection/i.test(m.text())) errors.push(m.text());
  });

  const user = await registerUser(request, "B11Dash");
  const goal = await request.put(`${API_URL}/me/weekly-goal`, { headers: authHeaders(user.token), data: { target_minutes: 150 } });
  expect(goal.ok()).toBeTruthy();

  const dash = await request.get(`${API_URL}/dashboard`, { headers: authHeaders(user.token) });
  const raw = await dash.json();
  const body = raw.data ?? raw;
  expect(body.week_days).toHaveLength(7);
  expect(body.weekly_goal.target_minutes).toBe(150);
  expect(body.streak).toBe(0);

  await signInWithToken(page, user.token);
  await gotoApp(page, "/dashboard");
  await expect(page.locator("main [aria-busy='true']")).toHaveCount(0);
  await expect(page.getByText(/150|2\.5/).first()).toBeVisible();

  await page.locator('main a[href="/calendar"]').first().click();
  await expect(page).toHaveURL(/\/calendar/);
  await expect(page.locator("main")).toBeVisible();

  expect(errors, errors.join("\n")).toEqual([]);
});
