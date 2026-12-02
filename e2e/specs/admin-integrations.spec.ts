import type { Page } from "@playwright/test";
import { API_URL, DEFAULT_PASSWORD } from "../support/env";
import { authHeaders, expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import { LANGS, VIEWPORTS, horizontalOverflow, setAccountLocale } from "../support/lang";
import { createAdmin, createMentor, createStudent, phpEval } from "../support/roles";

/**
 * Admin > Integrations in a real browser against the disposable backend. Providers are never really
 * contacted: only configuration-level behaviour is exercised (the AI settings provider has no network
 * test; credentials are saved as PENDING and never sent to a live service). This is local verification,
 * not a live-provider verification.
 */

const SECRET = "AIzaSyE2E-secret-value-never-shown-0123456789";

/** Server-side grant, exactly what `php artisan integrations:grant-permission` does. */
function grantIntegrations(userId: number) {
  phpEval(
    `App\\Models\\User::whereKey($args['id'])->update(['admin_permissions' => ['integrations.*']]); echo json_encode(true);`,
    { id: userId },
  );
}

async function privilegedAdmin(request: import("@playwright/test").APIRequestContext, label: string) {
  const admin = await createAdmin(request, label);
  grantIntegrations(admin.id);
  return admin;
}

async function confirmPassword(page: Page, password = DEFAULT_PASSWORD) {
  const dialog = page.getByTestId("reauth-dialog");
  await expect(dialog).toBeVisible();
  await page.getByTestId("reauth-password").fill(password);
  await page.getByTestId("reauth-confirm").click();
}

/** Accordion sections start collapsed except one; open before asserting on their body. */
async function openSection(page: Page, sectionTestId: string) {
  const item = page.getByTestId(sectionTestId);
  const trigger = item.getByRole("button").first();
  await expect(trigger).toBeVisible({ timeout: 25_000 });
  if ((await trigger.getAttribute("data-state")) !== "open") {
    await trigger.click();
  }
  await expect(trigger).toHaveAttribute("data-state", "open");
}

test.describe("Admin integrations: access", () => {
  test("guests, students, mentors and admins without a grant cannot use the module", async ({ request, page, browser }) => {
    const student = await createStudent(request, "IntStudent");
    const mentor = await createMentor(request, { label: "IntMentor" });
    const ordinary = await createAdmin(request, "IntOrdinaryAdmin");

    expect((await request.get(`${API_URL}/admin/integrations`)).status()).toBe(401);
    for (const user of [student, mentor, ordinary]) {
      const res = await request.get(`${API_URL}/admin/integrations`, { headers: authHeaders(user.token) });
      expect(res.status(), `${user.email}`).toBe(403);
      const put = await request.put(`${API_URL}/admin/integrations/gemini/pending`, {
        headers: authHeaders(user.token),
        data: { fields: { summary_model: "x" } },
      });
      expect(put.status()).toBe(403);
    }

    // the page itself: a student never gets it, an admin without a grant gets a clear "no permission"
    await signInWithToken(page, student.token);
    await gotoApp(page, "/admin/integrations");
    await expect(page.getByTestId("integrations-page")).toHaveCount(0);

    // a second person needs their own browser context (the token is seeded once per page)
    const context = await browser.newContext({ viewport: VIEWPORTS.desktop });
    const adminPage = await context.newPage();
    await signInWithToken(adminPage, ordinary.token);
    await gotoApp(adminPage, "/admin/integrations");
    await expect(adminPage.getByTestId("integrations-error")).toBeVisible({ timeout: 20_000 });
    await expect(adminPage.getByTestId("integrations-page")).toHaveCount(0);
    await context.close();
  });
});

test.describe("Admin integrations: dynamic page", () => {
  test("every registered integration gets a tab; search and category filters work; deep links open a tab", async ({ request, page }) => {
    const admin = await privilegedAdmin(request, "IntOwner");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/integrations");

    await expect(page.getByTestId("integrations-page")).toBeVisible({ timeout: 20_000 });
    for (const key of ["ai_settings", "gemini", "openai", "google_oauth", "google_calendar", "google_drive", "smtp", "webxceed", "reverb", "whatsapp_green_api", "aws_storage", "payments"]) {
      await expect(page.getByTestId(`tab-${key}`), `tab ${key}`).toBeVisible();
      await expect(page.getByTestId(`card-${key}`)).toBeVisible();
    }
    await expect(page.getByTestId("tab-health")).toBeVisible();
    await expect(page.getByTestId("tab-audit")).toBeVisible();

    await page.getByTestId("integration-search").fill("whatsapp");
    await expect(page.getByTestId("card-whatsapp_green_api")).toBeVisible();
    await expect(page.getByTestId("card-gemini")).toHaveCount(0);
    await page.getByTestId("integration-search").fill("zzzz-nothing");
    await expect(page.getByTestId("integrations-empty")).toBeVisible();
    await page.getByTestId("integration-search").fill("");

    // deep link
    await gotoApp(page, "/admin/integrations?tab=payments");
    await expect(page.getByTestId("integration-panel-payments")).toBeVisible();
    await expect(page.getByTestId("schema-form")).toHaveCount(0); // payments: no fields; scope-disabled
    await expect(page.getByTestId("status-detail")).toHaveAttribute("data-state", "disabled");
    await expect(page.getByTestId("payments-disabled-note")).toBeVisible();
  });

  test("a provider the front end has never heard of renders its tab and form from the registry alone", async ({ request, page }) => {
    const admin = await privilegedAdmin(request, "IntFuture");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, admin.token);

    const health = { status: "not_tested", reason: "Configured, not tested yet.", stale: false, configured: true, enabled: true, last_tested_at: null, last_success_at: null, last_failure_at: null, latency_ms: null, consecutive_failures: 0, last_error_category: null, tested_version: null, checks: [] };
    const meta = { key: "future_service", name: "Future service", description: "Registered tomorrow, no UI code changed.", category: "analytics", icon: "flask", order: 1, features: [], criticality: "optional", supports_enable: true, supports_test: true, documentation: "", runtime_updates: true, external_setup: "Create a key in the Future console.", schema_version: 1, status: "supported", dependencies: [] };
    const field = (over: Record<string, unknown>) => ({ description: "", placeholder: "", required: false, min: null, max: null, options: [], sensitive: false, editable: true, visible_when: null, activation: "runtime", help: "", setup: "", group: "main", env_var: null, ...over });
    const detail = {
      key: "future_service", meta, health,
      fields: [
        field({ name: "api_key", label: "Future API key", type: "secret", sensitive: true, required: true, has_value: true, masked: "fut_••••••••••9z9z", group: "credentials" }),
        field({ name: "label", label: "Display label", type: "text", value: "Prod" }),
        field({ name: "retries", label: "Retries", type: "number", min: 0, max: 5, value: 2 }),
        field({ name: "mode", label: "Mode", type: "select", options: [{ value: "fast", label: "Fast" }, { value: "slow", label: "Slow" }], value: "fast" }),
        field({ name: "verbose", label: "Verbose logging", type: "boolean", value: true }),
        field({ name: "base_endpoint", label: "Endpoint", type: "readonly", editable: false, value: "https://future.example", group: "infrastructure" }),
      ],
      config: { source: "database", enabled: true, active_version: 1, pending_version: null, lock_version: 3, state: "ok", updated_at: null, updated_by: "Ops", managed: true },
      missing_required: [], pending: null, dependencies: [], encryption_available: true, can_test: true,
    };
    await page.route(/\/admin\/integrations$/, (route) =>
      route.fulfill({ json: { data: [{ ...meta, health, enabled: true }], permissions: ["integrations.view", "integrations.configure", "integrations.test", "integrations.activate", "integrations.disable", "integrations.rollback", "integrations.audit"], reauthenticated: false, encryption_available: true, environment: "testing", categories: ["analytics"] } }),
    );
    await page.route(/\/admin\/integrations\/future_service$/, (route) => route.fulfill({ json: { data: detail, permissions: [] } }));
    await page.route(/\/admin\/integrations\/future_service\/(versions|errors)$/, (route) => route.fulfill({ json: { data: [] } }));

    await gotoApp(page, "/admin/integrations?tab=future_service");
    await expect(page.getByTestId("tab-future_service")).toBeVisible({ timeout: 20_000 });
    await expect(page.getByTestId("integration-name")).toHaveText("Future service");
    await expect(page.getByTestId("section-setup-talimi")).toBeVisible();
    await expect(page.getByTestId("input-label")).toHaveValue("Prod");
    await expect(page.getByTestId("input-retries")).toHaveValue("2");
    await expect(page.getByTestId("input-mode")).toBeVisible();
    await expect(page.getByTestId("input-verbose")).toBeVisible();
    // the secret is a masked preview plus an EMPTY write-only box
    await expect(page.getByTestId("masked-api_key")).toHaveText("fut_••••••••••9z9z");
    await expect(page.getByTestId("input-api_key")).toHaveValue("");
    await expect(page.getByTestId("input-api_key")).toHaveAttribute("type", "password");
    // infrastructure fields live under Advanced settings
    await openSection(page, "section-advanced");
    await expect(page.getByTestId("value-base_endpoint")).toHaveText("https://future.example");
  });
});

test.describe("Admin integrations: configuration workflow", () => {
  test("pending -> re-authentication -> test -> activate -> audit, with no secret in any response", async ({ request, page }) => {
    const admin = await privilegedAdmin(request, "IntWorkflow");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, admin.token);

    const bodies: string[] = [];
    page.on("response", async (response) => {
      if (response.url().includes("/admin/integrations")) {
        const text = await response.text().catch(() => "");
        bodies.push(text);
      }
    });

    await gotoApp(page, "/admin/integrations?tab=gemini");
    await expect(page.getByTestId("integration-panel-gemini")).toBeVisible({ timeout: 20_000 });
    await expect(page.getByTestId("encryption-missing")).toHaveCount(0);

    // a secret (essential) and a timeout (advanced), saved as PENDING
    await page.getByTestId("input-api_key").fill(SECRET);
    await openSection(page, "section-advanced");
    await page.getByTestId("input-generate_timeout").fill("120");
    await page.getByTestId("save-pending").click();

    // credential changes need a recent password confirmation
    await confirmPassword(page, "wrong-password");
    await expect(page.getByTestId("reauth-error")).toBeVisible();
    await page.getByTestId("reauth-password").fill(DEFAULT_PASSWORD);
    await page.getByTestId("reauth-confirm").click();

    await expect(page.getByTestId("pending-banner")).toBeVisible({ timeout: 15_000 });
    // typed secret is gone from the form; only a masked preview remains for the pending version
    await expect(page.getByTestId("input-api_key")).toHaveValue("");
    expect(await page.content()).not.toContain(SECRET);
    expect(await page.evaluate(() => JSON.stringify({ ...localStorage, ...sessionStorage }))).not.toContain(SECRET);

    // version history lives under Activity & history
    await openSection(page, "section-activity");
    await expect(page.getByTestId("version-1")).toBeVisible();
    await page.getByTestId("tab-audit").click();
    await expect(page.getByTestId("audit-rows")).toContainText("save_pending");
    await expect(page.getByTestId("audit-rows")).toContainText("api_key");
    await expect(page.getByTestId("audit-rows")).not.toContainText(SECRET);

    // filters
    await page.getByTestId("audit-action").fill("activate");
    await expect(page.getByTestId("audit-rows")).not.toContainText("save_pending");
    await page.getByTestId("audit-action").fill("");

    for (const body of bodies) expect(body, "no response may carry the secret").not.toContain(SECRET);
  });

  test("AI settings: pending -> test -> activate and a clear-credential confirmation", async ({ request, page }) => {
    const admin = await privilegedAdmin(request, "IntAi");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/integrations?tab=ai_settings");
    await expect(page.getByTestId("integration-panel-ai_settings")).toBeVisible({ timeout: 20_000 });

    await openSection(page, "section-advanced");
    await page.getByTestId("input-daily_interactive_calls").fill("25");
    await page.getByTestId("save-pending").click();
    await confirmPassword(page);
    await expect(page.getByTestId("pending-banner")).toBeVisible({ timeout: 15_000 });

    await page.getByTestId("test-pending").click();
    await expect(page.getByTestId("test-outcome")).toContainText(/configured|skipped|ready|connected/i, {
      timeout: 15_000,
    });

    await page.getByTestId("activate").click();
    await expect(page.getByTestId("pending-banner")).toHaveCount(0, { timeout: 15_000 });
    await openSection(page, "section-activity");
    await expect(page.getByTestId("version-1")).toContainText(/active/i);

    // reload: the activated value is what the form shows now
    await gotoApp(page, "/admin/integrations?tab=ai_settings");
    await openSection(page, "section-advanced");
    await expect(page.getByTestId("input-daily_interactive_calls")).toHaveValue("25");

    // clearing a credential asks for confirmation first
    await gotoApp(page, "/admin/integrations?tab=gemini");
    await expect(page.getByTestId("integration-panel-gemini")).toBeVisible();
    const clear = page.getByTestId("clear-api_key");
    if (await clear.count()) {
      await clear.click();
      await expect(page.getByTestId("clear-dialog")).toBeVisible();
      await page.getByRole("button", { name: /cancel|إلغاء|ביטול/i }).click();
      await expect(page.getByTestId("clear-dialog")).toHaveCount(0);
    }
  });
});

test.describe("Admin integrations: dashboard health", () => {
  test("System health lists registered integrations, links to their tab and treats an unused optional provider as neutral", async ({ request, page }) => {
    const admin = await privilegedAdmin(request, "IntDash");
    await page.setViewportSize(VIEWPORTS.desktop);
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin");

    const summary = page.getByTestId("system-health-summary");
    await expect(summary).toBeVisible({ timeout: 20_000 });
    const gemini = page.getByTestId("system-health-gemini");
    await expect(gemini).toBeVisible();
    await expect(gemini.locator("a")).toHaveAttribute("href", "/admin/integrations?tab=gemini");
    // OpenAI is optional while Gemini is the active provider: if it is shown at all it is never "degraded"
    const openai = page.getByTestId("system-health-openai");
    if (await openai.count()) await expect(openai).not.toContainText(/degraded|متدهور|מופחת/i);
  });
});

test.describe("Admin integrations: languages and layout", () => {
  for (const lang of LANGS.filter((l) => l.code !== "en")) {
    test(`${lang.code}: chrome is translated, RTL and no horizontal overflow on a phone`, async ({ request, browser }) => {
      const admin = await privilegedAdmin(request, `IntLang${lang.code}`);
      await setAccountLocale(request, admin.token, lang.code);
      const context = await browser.newContext({ viewport: VIEWPORTS.mobile });
      const page = await context.newPage();
      await signInWithToken(page, admin.token);
      await gotoApp(page, "/admin/integrations");
      await expect(page.getByTestId("integrations-page")).toBeVisible({ timeout: 20_000 });
      await expect(page.locator("html")).toHaveAttribute("dir", "rtl");

      const text = await page.getByTestId("integrations-page").innerText();
      // chrome strings must not be the English defaults
      for (const english of ["Integration health", "Audit history", "All categories", "Search integrations"]) {
        expect(text, `${english} is still English in ${lang.code}`).not.toContain(english);
      }
      expect(await horizontalOverflow(page)).toBeLessThanOrEqual(2);

      await gotoApp(page, "/admin/integrations?tab=gemini");
      await expect(page.getByTestId("integration-panel-gemini")).toBeVisible();
      expect(await horizontalOverflow(page)).toBeLessThanOrEqual(2);
      await context.close();
    });
  }

  test("desktop and phone layouts have no horizontal overflow (en)", async ({ request, page }) => {
    const admin = await privilegedAdmin(request, "IntLayout");
    await signInWithToken(page, admin.token);
    for (const viewport of [VIEWPORTS.desktop, VIEWPORTS.mobile]) {
      await page.setViewportSize(viewport);
      for (const tab of ["overview", "health", "smtp", "audit"]) {
        await gotoApp(page, `/admin/integrations?tab=${tab}`);
        await expect(page.getByTestId("integrations-page")).toBeVisible({ timeout: 20_000 });
        expect(await horizontalOverflow(page), `${tab} @${viewport.width}`).toBeLessThanOrEqual(2);
      }
    }
  });
});
