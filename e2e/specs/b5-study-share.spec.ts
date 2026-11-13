import { execFileSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { API_URL, BASE_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  registerUser,
  shot,
  signInWithToken,
  test,
} from "../support/fixtures";
import {
  horizontalOverflow,
  probeErrors,
  setGuestLang,
  VIEWPORTS,
  type LangCode,
} from "../support/lang";

/**
 * Batch 5 agent H: public share page (/share/<token>). Summaries are seeded straight into the
 * DISPOSABLE sqlite DB (e2e/support/ai-seed.php); nothing external is called.
 */
const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, "..", "..");
const backendDir = process.env.E2E_BACKEND_DIR ?? path.join(root, "backend");

function seed(userId: number, kind: "en" | "ar" | "he") {
  const out = execFileSync(
    "php",
    [path.join(root, "e2e/support/ai-seed.php"), backendDir, String(userId), kind, ""],
    { encoding: "utf8" },
  );
  return JSON.parse(out.trim().split("\n").pop() as string) as { summary_id: number };
}

const SHARED_BADGE: Record<LangCode, string> = {
  en: "Shared summary",
  ar: "ملخص مشترك",
  he: "סיכום משותף",
};
const MISSING_TITLE: Record<LangCode, string> = {
  en: "This link is no longer available",
  ar: "هذا الرابط لم يعد متاحًا",
  he: "הקישור הזה כבר אינו זמין",
};

test.describe("b5 study - public share page", () => {
  test("share button copies the frontend URL; the page is public, read-only and has no private data", async ({
    page,
    context,
    browser,
  }) => {
    const owner = await registerUser(page.request, "ShareOwner");
    const { summary_id } = seed(owner.id, "en");
    await context.grantPermissions(["clipboard-read", "clipboard-write"], { origin: BASE_URL });
    await signInWithToken(page, owner.token);
    await gotoApp(page, `/summaries/${summary_id}`);
    await page.getByRole("button", { name: "Share", exact: true }).first().click();
    await expect(page.getByText("Share link copied.").first()).toBeVisible();
    const copied = await page.evaluate(() => navigator.clipboard.readText());
    expect(copied).toMatch(new RegExp(`^${BASE_URL}/share/[A-Za-z0-9]{64}$`));

    // A brand new browser context has no session: the page must load without sign-in.
    const guest = await browser.newContext({ baseURL: BASE_URL });
    const guestPage = await guest.newPage();
    const { errors } = probeErrors(guestPage);
    await gotoApp(guestPage, copied.replace(BASE_URL, ""));
    await expect(guestPage.getByTestId("shared-title")).toHaveText("Cell biology");
    await expect(guestPage.getByTestId("shared-content")).toContainText("Mitochondria");
    await expect(guestPage).not.toHaveURL(/login/);
    // read-only: no editor, no owner e-mail anywhere
    await expect(guestPage.locator("[contenteditable]")).toHaveCount(0);
    expect(await guestPage.locator("body").innerText()).not.toContain(owner.email);
    expect(await guestPage.content()).not.toContain(owner.email);
    expect(errors).toEqual([]);
    await shot(guestPage, "b5-study-share-desktop-en");

    // The API URL of older links keeps working.
    const token = copied.split("/share/")[1];
    const pub = await page.request.get(`${API_URL}/public/shared/${token}`);
    expect(pub.status()).toBe(200);
    expect(JSON.stringify(await pub.json())).not.toContain(owner.email);
    await guest.close();
  });

  test("revoked, unknown and cross-user: 404 page; other user cannot revoke", async ({
    page,
    browser,
  }) => {
    const owner = await registerUser(page.request, "ShareRevoke");
    const other = await registerUser(page.request, "ShareOther");
    const { summary_id } = seed(owner.id, "en");
    const created = await page.request.post(`${API_URL}/summaries/${summary_id}/share`, {
      headers: authHeaders(owner.token),
    });
    expect(created.status()).toBe(200);
    const token = (await created.json()).share_token as string;

    const foreign = await page.request.delete(`${API_URL}/summaries/${summary_id}/share`, {
      headers: authHeaders(other.token),
    });
    expect(foreign.status()).toBe(404);
    const foreignCreate = await page.request.post(`${API_URL}/summaries/${summary_id}/share`, {
      headers: authHeaders(other.token),
    });
    expect(foreignCreate.status()).toBe(404);

    const guest = await browser.newContext({ baseURL: BASE_URL });
    const gp = await guest.newPage();
    await gotoApp(gp, `/share/${token}`);
    await expect(gp.getByTestId("shared-summary")).toBeVisible();

    const revoked = await page.request.delete(`${API_URL}/summaries/${summary_id}/share`, {
      headers: authHeaders(owner.token),
    });
    expect(revoked.status()).toBe(200);
    await gotoApp(gp, `/share/${token}`);
    await expect(gp.getByTestId("shared-missing")).toBeVisible();
    await expect(gp.getByText(MISSING_TITLE.en)).toBeVisible();
    await gotoApp(gp, "/share/not-a-real-token");
    await expect(gp.getByTestId("shared-missing")).toBeVisible();
    await guest.close();
  });

  test("hostile HTML from the API is neutralised in the browser (XSS)", async ({ page }) => {
    await page.route("**/public/shared/xss-token", (route) =>
      route.fulfill({
        status: 200,
        contentType: "application/json",
        body: JSON.stringify({
          title: "<img src=x onerror=window.__xss=1>",
          content_html:
            '<p onclick="window.__xss=1">hello</p><script>window.__xss=1</script><img src=x onerror="window.__xss=1"><a href="javascript:window.__xss=1">link</a><iframe src="about:blank"></iframe>',
          content_markdown: null,
          language: "en",
          created_at: null,
        }),
      }),
    );
    await gotoApp(page, "/share/xss-token");
    await expect(page.getByTestId("shared-content")).toContainText("hello");
    const html = await page.getByTestId("shared-content").innerHTML();
    expect(html).not.toMatch(/<script|onerror|onclick|javascript:|<iframe/i);
    // the title is rendered as text, never as markup
    await expect(page.getByTestId("shared-title")).toContainText("<img src=x");
    expect(await page.evaluate(() => (window as unknown as { __xss?: number }).__xss)).toBe(
      undefined,
    );
  });

  for (const lang of ["ar", "he"] as const) {
    for (const vp of ["desktop", "mobile"] as const) {
      test(`${lang.toUpperCase()} shared summary renders RTL without overflow (${vp})`, async ({
        page,
        browser,
      }) => {
        const owner = await registerUser(page.request, `ShareRtl${lang}${vp}`);
        const { summary_id } = seed(owner.id, lang);
        const created = await page.request.post(`${API_URL}/summaries/${summary_id}/share`, {
          headers: authHeaders(owner.token),
        });
        const token = (await created.json()).share_token as string;
        const guest = await browser.newContext({ baseURL: BASE_URL, viewport: VIEWPORTS[vp] });
        const gp = await guest.newPage();
        await setGuestLang(gp, lang);
        const { errors } = probeErrors(gp);
        await gotoApp(gp, `/share/${token}`);
        await expect(gp.locator("html")).toHaveAttribute("dir", "rtl");
        await expect(gp.getByText(SHARED_BADGE[lang])).toBeVisible();
        await expect(gp.getByTestId("shared-content")).toHaveAttribute("dir", "rtl");
        expect(await horizontalOverflow(gp)).toBeLessThanOrEqual(0);
        expect(errors).toEqual([]);
        await shot(gp, `b5-study-share-${lang}-${vp}`);
        await guest.close();
      });
    }
  }

  test("phone EN: shared page has no horizontal overflow", async ({ page, browser }) => {
    const owner = await registerUser(page.request, "SharePhone");
    const { summary_id } = seed(owner.id, "en");
    const created = await page.request.post(`${API_URL}/summaries/${summary_id}/share`, {
      headers: authHeaders(owner.token),
    });
    const token = (await created.json()).share_token as string;
    const guest = await browser.newContext({ baseURL: BASE_URL, viewport: VIEWPORTS.mobile });
    const gp = await guest.newPage();
    await gotoApp(gp, `/share/${token}`);
    await expect(gp.getByTestId("shared-summary")).toBeVisible();
    expect(await horizontalOverflow(gp)).toBeLessThanOrEqual(0);
    await shot(gp, "b5-study-share-en-mobile");
    await guest.close();
  });
});
