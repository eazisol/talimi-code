import { API_URL } from "../support/env";
import { expect, gotoApp, shot, signInWithToken, test } from "../support/fixtures";

// Clickable summary timestamps seek the owner's recording (fixture: qa-student summary 1, an 8 s silent wav).
test("clicking a #t= timestamp opens the recording at that second", async ({ page, request }) => {
  const r = await request.post(`${API_URL}/auth/login`, { data: { email: "qa-student@example.test", password: "QaPass#12345" } });
  const token = (await r.json()).token as string;
  await page.setViewportSize({ width: 1440, height: 900 });
  await signInWithToken(page, token);
  await gotoApp(page, "/summaries/1");
  const link = page.locator('a[href="#t=4"]').first();
  await expect(link).toBeVisible({ timeout: 20000 });
  await link.click();
  const audio = page.getByTestId("summary-audio");
  await expect(audio).toBeVisible({ timeout: 15000 });
  await expect
    .poll(async () => audio.evaluate((a: HTMLAudioElement) => Math.round(a.currentTime)), { timeout: 15000 })
    .toBeGreaterThanOrEqual(4);
  expect(page.url(), "the link must not navigate").toContain("/summaries/1");
  await shot(page, "p7-seek");
});

test("another user cannot get a link to someone else's recording", async ({ request }) => {
  const r = await request.post(`${API_URL}/auth/login`, { data: { email: "qa-student2@example.test", password: "QaPass#12345" } });
  const token = (await r.json()).token as string;
  const res = await request.get(`${API_URL}/lectures/1/audio-link`, { headers: { Authorization: `Bearer ${token}`, Accept: "application/json" } });
  expect(res.status()).toBe(404);
});
