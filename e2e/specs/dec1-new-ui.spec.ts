import type { Page } from "@playwright/test";
import { API_URL, DEFAULT_PASSWORD } from "../support/env";
import { authHeaders, expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import { VIEWPORTS, horizontalOverflow, setAccountLocale } from "../support/lang";
import { createAdmin, phpEval } from "../support/roles";

/**
 * Focused browser checks for Admin Integrations (configuration guide + functional tests).
 * Local verification against the disposable backend only: no provider is contacted and nothing is "live".
 */

async function privilegedAdmin(request: import("@playwright/test").APIRequestContext, label: string) {
  const admin = await createAdmin(request, label);
  phpEval(
    `App\\Models\\User::whereKey($args['id'])->update(['admin_permissions' => ['integrations.*']]); echo json_encode(true);`,
    { id: admin.id },
  );
  return admin;
}

async function confirmPassword(page: Page) {
  await expect(page.getByTestId("reauth-dialog")).toBeVisible();
  await page.getByTestId("reauth-password").fill(DEFAULT_PASSWORD);
  await page.getByTestId("reauth-confirm").click();
}

/** Accordion sections start collapsed; open before asserting on their body. */
async function openSection(page: Page, sectionTestId: string) {
  const item = page.getByTestId(sectionTestId);
  const trigger = item.getByRole("button").first();
  await expect(trigger).toBeVisible({ timeout: 25_000 });
  if ((await trigger.getAttribute("data-state")) !== "open") {
    await trigger.click();
  }
  await expect(trigger).toHaveAttribute("data-state", "open");
}

test.describe("Sign-up validation (B-01 / B-02 / B-04)", () => {
  test("required and short-password errors are shown in the page language, not browser bubbles", async ({
    page,
  }) => {
    await page.addInitScript(() => window.localStorage.setItem("talimi-lang", "ar"));
    await gotoApp(page, "/signup");
    await page.locator("form button[type=submit]").first().click();
    await expect(page.getByRole("alert").first()).toContainText("يرجى تعبئة هذا الحقل.");

    await page.locator("#first").fill("Sara");
    await page.locator("#last").fill("Cohen");
    await page.locator("#email").fill("short-pw@example.test");
    await page.locator("#password").fill("abc");
    await page.locator("form button[type=submit]").first().click();
    await expect(page.getByText("يجب أن تتكوّن كلمة المرور من 8 أحرف على الأقل.")).toBeVisible();
    await expect(page.locator("#first")).toHaveAttribute("placeholder", "سارة");
  });
});

test.describe("Contact form (B-44 / LP-07)", () => {
  test("a visitor message is stored and the admin can read it", async ({ page, request }) => {
    await gotoApp(page, "/contact");
    await page.locator("#name").fill("Rina Levi");
    await page.locator("#email").fill("rina@example.test");
    await page.locator("#subject").fill("Demo request");
    await page.locator("#message").fill("Please contact me about a demo for our class.");
    await page.getByRole("button", { name: /send message/i }).click();
    await expect(page.getByRole("status")).toContainText("Thank you");

    const admin = await createAdmin(request, "ContactAdmin");
    const list = await request.get(`${API_URL}/admin/contact-messages`, { headers: authHeaders(admin.token) });
    expect(list.status()).toBe(200);
    expect(JSON.stringify(await list.json())).toContain("rina@example.test");
  });
});

test.describe("Integration configuration guide", () => {
  test("WhatsApp: exact values, copy, secure token generation, nine-state status", async ({
    page,
    request,
    context,
  }) => {
    await context.grantPermissions(["clipboard-read", "clipboard-write"]);
    const admin = await privilegedAdmin(request, "GuideAdmin");
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/integrations?tab=whatsapp_green_api");
    await expect(page.getByTestId("integration-panel-whatsapp_green_api")).toBeVisible({ timeout: 25_000 });

    await expect(page.getByTestId("status-detail")).toBeVisible();
    await expect(page.getByTestId("status-detail")).not.toHaveAttribute("data-state", "operational");
    await expect(page.getByTestId("status-next-action")).not.toBeEmpty();
    await expect(page.getByTestId("integration-summary")).toBeVisible();
    await expect(page.getByTestId("quick-actions")).toBeVisible();
    await expect(page.getByTestId("status-detail-state")).not.toContainText(/out of scope|خارج النطاق|מחוץ להיקף/i);

    // Essential form shows instance fields; help lists env names
    await expect(page.getByTestId("section-setup-talimi")).toBeVisible();
    await expect(page.getByTestId("input-id_instance")).toBeVisible();
    await openSection(page, "section-help");
    const help = page.getByTestId("guide-internal");
    await expect(help).toContainText(/instance id|معرّف|מזהה/i);
    await expect(help).toContainText("GREEN_API_ID_INSTANCE");
    await expect(help).toContainText("GREEN_API_TOKEN");
    await expect(help).toContainText("GREEN_API_WEBHOOK_SECRET");

    // Copyable webhook URL
    const external = page.getByTestId("guide-external");
    await expect(external).toBeVisible();
    const url = page.getByTestId("value-webhookUrl");
    await expect(url).toContainText("/api/v1/webhooks/whatsapp");
    await expect(url).not.toContainText("{");
    await url.getByRole("button", { name: /copy|نسخ|העתק/i }).click();
    await expect(page.getByText(/copied|تم النسخ|הועתק/i).first()).toBeVisible();
    const copied = await page.evaluate(() => navigator.clipboard.readText());
    expect(copied).toMatch(/\/api\/v1\/webhooks\/whatsapp$/);
    const consoleLink = page.getByTestId("console-link-console");
    await expect(consoleLink).toHaveAttribute("href", "https://console.green-api.com");
    await expect(consoleLink).toHaveAttribute("target", "_blank");
    await expect(consoleLink).toContainText(/Open Green API Settings|إعدادات Green API|הגדרות Green API/i);

    await page.getByTestId("generate-secret").click();
    await confirmPassword(page);
    const token = page.getByTestId("generated-token").locator("code");
    await expect(token).toBeVisible({ timeout: 20_000 });
    const value = (await token.textContent()) ?? "";
    expect(value).toMatch(/^[0-9a-f]{48}$/);
    const detail = await request.get(`${API_URL}/admin/integrations/whatsapp_green_api`, {
      headers: authHeaders(admin.token),
    });
    expect(await detail.text()).not.toContain(value);
  });

  test("every integration shows the same compact shell and the page fits a phone", async ({
    page,
    request,
  }) => {
    const admin = await privilegedAdmin(request, "GuideAdmin2");
    await signInWithToken(page, admin.token);
    await page.setViewportSize(VIEWPORTS.mobile);
    for (const key of ["gemini", "google_oauth", "smtp", "reverb", "payments"]) {
      await gotoApp(page, `/admin/integrations?tab=${key}`);
      await expect(page.getByTestId(`integration-panel-${key}`)).toBeVisible({ timeout: 25_000 });
      await expect(page.getByTestId("status-detail")).toBeVisible();
      await expect(page.getByTestId("integration-summary")).toBeVisible();
      await expect(page.getByTestId("section-help")).toBeVisible();
      await expect(page.getByTestId("section-advanced")).toBeVisible();
      await expect(page.getByTestId("section-activity")).toBeVisible();
      if (key !== "payments") {
        await expect(page.getByTestId("quick-actions")).toBeVisible();
      }
      expect(await horizontalOverflow(page), `${key} overflows on a phone`).toBeFalsy();
    }
    await gotoApp(page, "/admin/integrations?tab=google_oauth");
    await expect(page.getByTestId("value-Authorized redirect URI").first()).toContainText(
      "/api/v1/auth/google/callback",
    );
  });

  test("Arabic and Hebrew render the guide chrome right-to-left", async ({ page, request }) => {
    const admin = await privilegedAdmin(request, "GuideAdmin3");
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/");
    for (const [lang, word] of [
      ["ar", "هل تحتاج مساعدة"],
      ["he", "צריכים עזרה"],
    ] as const) {
      await setAccountLocale(request, admin.token, lang);
      await page.evaluate((l) => window.localStorage.setItem("talimi-lang", l), lang);
      await gotoApp(page, "/admin/integrations?tab=whatsapp_green_api");
      await expect(page.getByTestId("section-help")).toContainText(word, { timeout: 25_000 });
      await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
      await expect(page.getByTestId("integration-summary")).toContainText(
        lang === "ar" ? "يستقبل رسائل مجموعات WhatsApp" : "מקבל הודעות מקבוצות WhatsApp",
      );
      await expect(page.getByTestId("integration-summary")).not.toContainText(
        "Receives messages from approved WhatsApp groups through Green API",
      );
    }
  });
});

test.describe("Admin functional testing center", () => {
  test("every integration lists its tests; local tests run and report honestly; nothing is called outside", async ({
    page,
    request,
  }) => {
    const admin = await privilegedAdmin(request, "FuncAdmin");
    await signInWithToken(page, admin.token);

    await gotoApp(page, "/admin/integrations?tab=payments");
    await expect(page.getByTestId("payments-disabled-note")).toBeVisible({ timeout: 25_000 });

    await gotoApp(page, "/admin/integrations?tab=whatsapp_green_api");
    await expect(page.getByTestId("section-functional")).toBeVisible({ timeout: 25_000 });
    for (const id of ["webhook_receipt", "group_sync", "phone_match", "summary_readiness"]) {
      await expect(page.getByTestId(`functional-${id}`)).toBeVisible({ timeout: 25_000 });
    }
    await page.getByTestId("run-webhook_receipt").click();
    const hook = page.getByTestId("result-webhook_receipt");
    await expect(hook).toBeVisible();
    await expect(hook).toHaveAttribute("data-status", "external_setup_required");
    await expect(hook).not.toContainText("evidence");

    await gotoApp(page, "/admin/integrations?tab=smtp");
    await expect(page.getByTestId("functional-send_email")).toBeVisible({ timeout: 25_000 });
    await expect(page.getByTestId("mail-spam-note")).toBeVisible();
    await expect(page.getByTestId("input-send_email-recipient")).toHaveValue(admin.email);
    await page.getByTestId("input-send_email-recipient").fill("not-an-email");
    await page.getByTestId("run-send_email").click();
    await expect(page.getByTestId("result-send_email")).toHaveCount(0);
  });

  test("the functional tests are translated and fit a phone", async ({ page, request }) => {
    const admin = await privilegedAdmin(request, "FuncAdmin2");
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/");
    for (const [lang, word] of [
      ["ar", "جرّب اختبارًا حقيقيًا"],
      ["he", "נסו בדיקה אמיתית"],
    ] as const) {
      await setAccountLocale(request, admin.token, lang);
      await page.evaluate((l) => window.localStorage.setItem("talimi-lang", l), lang);
      await gotoApp(page, "/admin/integrations?tab=aws_storage");
      await expect(page.getByTestId("section-functional")).toContainText(word, { timeout: 25_000 });
      await expect(page.getByTestId("functional-object_roundtrip")).toContainText(
        lang === "ar" ? "رفع كائن اختباري معزول" : "העלאה, קריאה ומחיקה של אובייקט בדיקה מבודד",
      );
    }
    await page.setViewportSize(VIEWPORTS.mobile);
    await gotoApp(page, "/admin/integrations?tab=smtp");
    await expect(page.getByTestId("functional-tests")).toBeVisible({ timeout: 25_000 });
    expect(await horizontalOverflow(page)).toBeFalsy();
  });
});
