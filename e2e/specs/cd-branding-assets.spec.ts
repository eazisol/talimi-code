// e2e-phase: base
import { expect, registerUser, signInWithToken, test, gotoApp } from "../support/fixtures";
import { LANGS, VIEWPORTS, horizontalOverflow, setGuestLang } from "../support/lang";

/**
 * #51: the supplied Talimi artwork (not generated substitutes) is served from this site and used by the
 * header, auth screen, collapsed sidebar, favicons, web manifest and the /app-icons page.
 */
const FILES: Record<string, [number, number]> = {
  "/brand/talimi-logo.png": [591, 328],
  "/brand/talimi-icon.png": [1024, 1024],
  "/brand/favicon.png": [256, 256],
  "/brand/icon-192.png": [192, 192],
  "/brand/icon-512.png": [512, 512],
  "/brand/apple-touch-icon.png": [180, 180],
  "/brand/app-icon-1024.png": [1024, 1024],
  "/favicon.png": [256, 256],
};

test("brand files are real PNGs with the expected size and are served with an image type", async ({
  request,
  baseURL,
}) => {
  for (const [path, [w, h]] of Object.entries(FILES)) {
    const res = await request.get(`${baseURL}${path}`);
    expect(res.status(), path).toBe(200);
    expect(res.headers()["content-type"], path).toContain("image/png");
    const body = await res.body();
    expect(body.subarray(1, 4).toString(), `${path} is a PNG`).toBe("PNG");
    expect([body.readUInt32BE(16), body.readUInt32BE(20)], `${path} size`).toEqual([w, h]);
  }
  const ico = await request.get(`${baseURL}/favicon.ico`);
  expect(ico.status()).toBe(200);
  expect(ico.headers()["content-type"]).toMatch(/icon|octet/);
});

test("web manifest and head links point at files that exist", async ({ page, request, baseURL }) => {
  const manifest = await (await request.get(`${baseURL}/site.webmanifest`)).json();
  expect(manifest.name).toBe("Talimi");
  for (const icon of manifest.icons) {
    expect((await request.get(`${baseURL}${icon.src}`)).status(), icon.src).toBe(200);
  }
  await page.goto("/");
  await expect(page.locator('link[rel="manifest"]')).toHaveAttribute("href", "/site.webmanifest");
  await expect(page.locator('link[rel="apple-touch-icon"]')).toHaveAttribute(
    "href",
    "/brand/apple-touch-icon.png",
  );
});

for (const lang of LANGS) {
  test(`${lang.code}: logo on landing, auth and /app-icons loads, keeps proportions, no overflow`, async ({
    page,
  }) => {
    await setGuestLang(page, lang.code);
    for (const vp of [VIEWPORTS.desktop, VIEWPORTS.mobile]) {
      await page.setViewportSize(vp);
      for (const path of ["/", "/login", "/app-icons"]) {
        await page.goto(path);
        await page.waitForLoadState("networkidle");
        const bad = await page.evaluate(() =>
          Array.from(document.images)
            .filter((i) => i.currentSrc.includes("/brand/"))
            .map((i) => ({
              src: i.currentSrc,
              loaded: i.complete && i.naturalWidth > 0,
              // displayed ratio must match the artwork ratio (never stretched)
              ratio: i.naturalWidth ? i.getBoundingClientRect().width / Math.max(1, i.getBoundingClientRect().height) / (i.naturalWidth / i.naturalHeight) : 1,
              shown: i.getBoundingClientRect().width > 0,
            }))
            .filter((i) => !i.loaded || (i.shown && Math.abs(i.ratio - 1) > 0.08)),
        );
        expect(bad, `${path} @${vp.width}`).toEqual([]);
        expect(await horizontalOverflow(page), `${path} overflow`).toBeLessThanOrEqual(0);
      }
    }
    await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
  });
}

test("the app shell shows the real logo, and the collapsed sidebar shows the real icon (not a letter tile)", async ({
  page,
  request,
}) => {
  const user = await registerUser(request, "BrandShell");
  await signInWithToken(page, user.token);
  await page.setViewportSize(VIEWPORTS.desktop);
  await gotoApp(page, "/dashboard");
  const logo = page.getByTestId("brand-logo").first();
  await expect(logo).toBeVisible();
  const src = await page.locator("img[src*='/brand/']").first().getAttribute("src");
  expect(src).toContain("/brand/");

  // collapse the sidebar (if the toggle exists) and look for the icon-only mark
  const toggle = page.getByRole("button", { name: /collapse|sidebar|toggle/i }).first();
  if (await toggle.count()) {
    await toggle.click();
    await expect(page.getByTestId("brand-icon").first()).toBeVisible();
    const t = (await page.getByTestId("brand-icon").first().innerText()).trim();
    expect(t, "no placeholder 'T' tile").toBe("");
  }
});
