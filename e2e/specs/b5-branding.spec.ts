// e2e-phase: base
import { expect, test } from "../support/fixtures";
import { LANGS, horizontalOverflow, setGuestLang } from "../support/lang";

/**
 * Feature #51 (branding): the official logo/icon files are served only by the original design
 * host, so on any other host they 404. The header logo and the /app-icons page must then degrade
 * to the in-repo favicon mark instead of broken-image icons. The favicon itself must be served.
 */
test("favicon is served and linked", async ({ page, request, baseURL }) => {
  const res = await request.get(`${baseURL}/favicon.png`);
  expect(res.status()).toBe(200);
  expect(res.headers()["content-type"]).toContain("image/png");
  await page.goto("/");
  // the PNG favicon and the .ico fallback are both linked (the head has more than one rel=icon)
  const hrefs = await page.locator('link[rel="icon"]').evaluateAll((els) => els.map((e) => e.getAttribute("href")));
  expect(hrefs).toContain("/favicon.png");
  expect(hrefs).toContain("/favicon.ico");
});

for (const lang of LANGS) {
  test(`${lang.code}: logo and /app-icons show no broken images (390px)`, async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await setGuestLang(page, lang.code);
    for (const path of ["/", "/app-icons"]) {
      await page.goto(path);
      await page.waitForLoadState("networkidle");
      const broken = await page.evaluate(() =>
        Array.from(document.images)
          .filter((i) => i.complete && i.naturalWidth === 0 && !i.closest("[aria-hidden='true']"))
          .map((i) => i.currentSrc),
      );
      expect(broken, `${path}: broken <img>`).toEqual([]);
      expect(await horizontalOverflow(page), `${path} overflow`).toBeLessThanOrEqual(0);
    }
    await expect(page.getByRole("link", { name: /talimi/i }).first()).toBeVisible();
    await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
  });
}
