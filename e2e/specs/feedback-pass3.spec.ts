import { API_URL } from "../support/env";
import { expect, gotoApp, registerUser, shot, signInWithToken, test, authHeaders } from "../support/fixtures";
import { LANGS, setGuestLang } from "../support/lang";

// Client feedback pass 3: STUDENT-M-2 (username), L-4/L-6, AI-1..3 layout at 390/768/1440 in EN/HE/AR.
const SIZES = [
  { name: "390", width: 390, height: 844 },
  { name: "768", width: 768, height: 1024 },
  { name: "1440", width: 1440, height: 900 },
] as const;

for (const size of SIZES) {
  for (const lang of LANGS) {
    test(`username setting + providers page @${size.name} ${lang.code}`, async ({ page }) => {
      await page.setViewportSize({ width: size.width, height: size.height });
      await setGuestLang(page, lang.code);
      const user = await registerUser(page.request, `P3${size.name}${lang.code}`);
      await page.request.put(`${API_URL}/profile`, { headers: authHeaders(user.token), data: { locale: lang.code } });
      await signInWithToken(page, user.token);

      await gotoApp(page, "/profile/settings");
      await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
      const card = page.getByTestId("username-setting");
      await card.scrollIntoViewIfNeeded();
      await expect(card).toBeVisible();
      const input = card.locator("input");
      await input.fill("admin");
      await expect(card.getByRole("status")).toBeVisible(); // reserved name message
      await input.fill(`pass3_${size.name}_${lang.code}_${Date.now() % 100000}`);
      await expect(card.getByRole("status")).toBeVisible(); // available message
      const saved = page.waitForResponse((r) => r.url().endsWith("/username") && r.request().method() === "PUT");
      await card.getByRole("button").last().click();
      expect((await saved).status()).toBe(200);
      await page.reload();
      await expect(page.getByTestId("username-setting").locator("input")).toHaveValue(/^pass3_/);
      const over = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      expect(over, "horizontal overflow on settings").toBeLessThanOrEqual(0);
      await shot(page, `p3-settings-${size.name}-${lang.code}`);

      await gotoApp(page, "/mentors");
      const over2 = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      expect(over2, "horizontal overflow on providers").toBeLessThanOrEqual(0);
      await shot(page, `p3-providers-${size.name}-${lang.code}`);
    });
  }
}

test("username API: unique regardless of case, exact lookup only", async ({ page }) => {
  const a = await registerUser(page.request, "UnameA");
  const b = await registerUser(page.request, "UnameB");
  const name = `Case_${Date.now() % 1000000}`;
  const put = (t: string, u: string) =>
    page.request.put(`${API_URL}/username`, { headers: authHeaders(t), data: { username: u } });
  expect((await put(a.token, name)).status()).toBe(200);
  expect((await put(b.token, name.toLowerCase())).status()).toBe(422);
  const miss = await page.request.get(`${API_URL}/users/by-username/${name.slice(0, 5)}`, { headers: authHeaders(b.token) });
  expect(miss.status()).toBe(404);
  const hit = await page.request.get(`${API_URL}/users/by-username/${name.toUpperCase()}`, { headers: authHeaders(b.token) });
  expect(hit.status()).toBe(200);
});
