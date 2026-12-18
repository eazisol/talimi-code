// e2e-phase: base
import { API_URL } from "../support/env";
import { authHeaders, expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import { LANGS, VIEWPORTS, horizontalOverflow, setAccountLocale, setGuestLang } from "../support/lang";
import { createAdmin } from "../support/roles";

/**
 * Admin > Platform Settings and the public website that reads it. Local disposable backend, no provider contacted.
 * Edits are made through the same admin API the screen uses and verified on the real public pages.
 */
for (const lang of LANGS) {
  test(`platform settings screen renders in ${lang.code} (${lang.dir}) without horizontal overflow`, async ({ page, request }) => {
    const admin = await createAdmin(request, `PSet-${lang.code}`);
    await setAccountLocale(request, admin.token, lang.code);
    await setGuestLang(page, lang.code);
    await signInWithToken(page, admin.token);
    for (const viewport of Object.values(VIEWPORTS)) {
      await page.setViewportSize(viewport);
      await gotoApp(page, "/admin/settings");
      await expect(page.getByTestId("platform-settings")).toBeVisible({ timeout: 25_000 });
      const card = page.getByTestId("setting-plans.week_starts_on");
      await expect(card).toBeVisible();
      if (lang.code !== "en") {
        // translated label, not the server's English text
        const script = lang.code === "ar" ? /\p{Script=Arabic}/u : /\p{Script=Hebrew}/u;
        expect(await card.innerText()).toMatch(script);
      }
      expect(await horizontalOverflow(page)).toBeFalsy();
    }
  });
}

test("an administrator edit of the earnings label and hero text reaches the real API and public page", async ({ page, request }) => {
  const admin = await createAdmin(request, "PSetEdit");
  const put = (key: string, value: unknown) =>
    request.put(`${API_URL}/admin/settings/${key}`, { headers: authHeaders(admin.token), data: { value } });
  expect((await put("content.hero_subtitle_en", "Record or upload your lectures. E2E edited text.")).status()).toBe(200);
  expect((await put("localization.currency_symbol_position", "after")).status()).toBe(200);

  await setGuestLang(page, "en");
  await gotoApp(page, "/");
  await expect(page.getByText("E2E edited text.")).toBeVisible({ timeout: 25_000 });
  // no invented prices on the landing page: the preview shows only real, published plans
  const plans = page.getByTestId("home-plans");
  await expect(plans).toBeAttached(); // the cards are whatever plans are published (none in a bare scratch database)
  // every price shown must be one the real plans API publishes (never a hard-coded figure)
  const published = await (await request.get(`${API_URL}/plans`)).json();
  const known = new Set<string>();
  for (const plan of published.data ?? published) {
    for (const v of [plan.price, plan.monthly_price, plan.price_monthly]) if (v != null) known.add(String(Number(v)));
  }
  const shown = [...(await plans.innerText()).matchAll(/(\d+(?:\.\d+)?)\s*\$/g)].map((m) => String(Number(m[1])));
  for (const price of shown) expect(price === "0" || known.has(price), `price ${price} must come from /plans`).toBeTruthy();

  // restore the recommended defaults so later specs see the standard site
  const reset = await request.post(`${API_URL}/admin/settings/content.hero_subtitle_en/reset`, { headers: authHeaders(admin.token), data: {} });
  expect([200, 204]).toContain(reset.status());
  await request.post(`${API_URL}/admin/settings/localization.currency_symbol_position/reset`, { headers: authHeaders(admin.token), data: {} });
});

test("a normal user cannot open the platform settings screen", async ({ page, request }) => {
  const { registerUser } = await import("../support/fixtures");
  const user = await registerUser(request, "PSetStudent");
  await signInWithToken(page, user.token);
  await gotoApp(page, "/admin/settings");
  await expect(page.getByTestId("platform-settings")).toHaveCount(0);
});

for (const lang of LANGS) {
  test(`admin plans and registration-form screens render in ${lang.code} on desktop and phone`, async ({ page, request }) => {
    const admin = await createAdmin(request, `PPlans-${lang.code}`);
    await setAccountLocale(request, admin.token, lang.code);
    await setGuestLang(page, lang.code);
    await signInWithToken(page, admin.token);
    for (const viewport of Object.values(VIEWPORTS)) {
      await page.setViewportSize(viewport);
      await gotoApp(page, "/admin/plans");
      await expect(page.getByTestId("admin-plans")).toBeVisible({ timeout: 25_000 });
      expect(await horizontalOverflow(page)).toBeFalsy();
      await gotoApp(page, "/admin/onboarding");
      await expect(page.getByTestId("admin-onboarding")).toBeVisible({ timeout: 25_000 });
      expect(await horizontalOverflow(page)).toBeFalsy();
    }
  });
}
