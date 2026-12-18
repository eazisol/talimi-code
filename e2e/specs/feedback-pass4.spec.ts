import { API_URL } from "../support/env";
import { expect, gotoApp, shot, signInWithToken, test } from "../support/fixtures";
import { LANGS } from "../support/lang";

// Pass 4: fixtures qa-student/qa-provider live in the disposable QA database (never staging).
const SIZES = [
  { name: "390", width: 390, height: 844 },
  { name: "768", width: 768, height: 1024 },
  { name: "1440", width: 1440, height: 900 },
] as const;

async function login(request: import("@playwright/test").APIRequestContext, email: string, locale: string) {
  const r = await request.post(`${API_URL}/auth/login`, { data: { email, password: "QaPass#12345" } });
  expect(r.status()).toBe(200);
  const token = (await r.json()).token as string;
  await request.put(`${API_URL}/profile`, { headers: { Authorization: `Bearer ${token}`, Accept: "application/json" }, data: { locale } });
  return token;
}

for (const size of SIZES) {
  for (const lang of LANGS) {
    test(`L-4 provider CTA not clipped, heading, @${size.name} ${lang.code}`, async ({ page }) => {
      await page.setViewportSize({ width: size.width, height: size.height });
      await signInWithToken(page, await login(page.request, "qa-student@example.test", lang.code));
      await gotoApp(page, "/mentors");
      const cta = page.locator('a[href*="/mentors/"]').filter({ hasText: /\S/ }).first();
      await expect(cta).toBeVisible({ timeout: 20000 });
      const clipped = await cta.evaluate((el) => {
        const b = el.closest("a,button") as HTMLElement;
        return b.scrollWidth > b.clientWidth + 1 || b.scrollHeight > b.clientHeight + 1;
      });
      expect(clipped, "CTA text clipped").toBe(false);
      const h = await page.locator("header h1, main h1").first().evaluate((el) => ({ over: el.scrollWidth > el.clientWidth + 1, text: el.textContent }));
      expect(h.over, `heading truncated: ${h.text}`).toBe(false);
      await shot(page, `p4-providers-${size.name}-${lang.code}`);
    });

    test(`AI-1/AI-3 summary sidebar @${size.name} ${lang.code}`, async ({ page }) => {
      await page.setViewportSize({ width: size.width, height: size.height });
      await signInWithToken(page, await login(page.request, "qa-student@example.test", lang.code));
      await gotoApp(page, "/summaries/1");
      await expect(page.getByTestId("summary-mobile-actions")).toBeAttached({ timeout: 20000 });
      await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight / 2));
      await page.waitForTimeout(500);
      const labels = { en: "Ask Talimi", he: "תלימי", ar: "تعليمي" } as const;
      const ask = page.getByText(labels[lang.code]).locator("visible=true").first();
      if (size.width >= 1024) {
        await expect(ask).toBeVisible();
        const inView = await page.evaluate((label) => {
          const h = [...document.querySelectorAll("h3")].find((e) => e.textContent?.includes(label));
          if (!h) return "no card";
          const r = h.getBoundingClientRect();
          return r.top >= 0 && r.bottom <= innerHeight ? "ok" : `off-screen top=${r.top}`;
        }, labels[lang.code]);
        expect(inView, "Ask Talimi card visible mid-scroll on desktop").toBe("ok");
      }
      if (size.width < 1024) {
        const bar = page.getByTestId("summary-mobile-actions");
        await expect(bar, "pinned actions mid-scroll on phone/tablet").toBeInViewport();
        const nav = await page.getByRole("navigation").last().boundingBox();
        const b = await bar.boundingBox();
        expect(b!.y + b!.height, "pinned bar must not overlap the tab bar").toBeLessThanOrEqual(nav!.y + 1);
      }
      const body = await page.locator("body").innerText();
      expect(body.includes("Ask AI"), "old 'Ask AI' label").toBe(false);
      await shot(page, `p4-summary-${size.name}-${lang.code}`);
    });
  }
}

test("M-2 login prompt appears for an account without a username", async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await signInWithToken(page, await login(page.request, "qa-student2@example.test", "en"));
  await gotoApp(page, "/dashboard");
  const dlg = page.getByTestId("username-prompt");
  await expect(dlg).toBeVisible({ timeout: 20000 });
  await expect(dlg.locator("input")).not.toHaveValue("");
  await dlg.getByRole("button").filter({ hasText: "Save" }).click();
  await expect(dlg).toBeHidden();
  await page.reload();
  await expect(page.getByTestId("username-prompt")).toHaveCount(0);
  await shot(page, "p4-username-prompt-after");
});
