import type { Page } from "@playwright/test";
import { API_URL } from "../support/env";
import { authHeaders, expect, gotoApp, shot, test } from "../support/fixtures";
import { horizontalOverflow, type LangCode } from "../support/lang";
import { createAdmin, createStudent, phpEval } from "../support/roles";
import { DESKTOP, PHONE, closeOpenedContexts, openAs } from "../support/b5-mentor-helpers";

/**
 * Stripe (2026-12-11), TEST MODE ONLY. The disposable backend has Stripe switched off, so the browser stubs only the three
 * Stripe-facing answers (options, plan quote, "start checkout"/refund). Orders, history, invoices, reports, authorization and the
 * return page run against the REAL API and database. Nothing here contacts Stripe; it is never live verification.
 * The Stripe-side logic (signatures, idempotency, refunds, renewals) is covered by backend/tests/Feature/StripePaymentsTest.php.
 */

test.afterEach(async () => {
  await closeOpenedContexts();
});

const LANGS: LangCode[] = ["en", "ar", "he"];

function seedOrder(userId: number, over: Record<string, unknown> = {}) {
  return phpEval<number>(
    `$o = App\\Models\\Order::create(array_merge(['user_id' => $args['u'], 'plan_id' => App\\Models\\Plan::query()->value('id'), 'amount_cents' => 4130, 'currency' => 'ILS', 'status' => 'paid', 'provider' => 'stripe',
      'kind' => 'subscription', 'billing_interval' => 'monthly', 'buyer_total_minor' => 4130, 'vat_minor' => 630, 'mode' => 'test', 'paid_at' => now(), 'invoice_number' => 'TLM-2026-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
      'receipt_url' => 'https://pay.stripe.com/receipts/test',
      'pricing_snapshot' => ['currency' => 'ILS', 'price_net_minor' => 3500, 'platform_commission_minor' => 0, 'vat_minor' => 630, 'processing_fee_minor' => 0, 'processing_fee_vat_minor' => 0, 'buyer_total_minor' => 4130, 'provisional' => true, 'snapshot' => ['vat_rate_bps' => 1800, 'vat_mode' => 'exclusive']],
      'stripe_payment_intent_id' => 'pi_e2e_'.random_int(1000, 9999)], $args['over'])); echo json_encode($o->id);`,
    { u: userId, over },
  );
}

async function stubStripeFacing(page: Page, seen: { checkoutBody?: unknown; quoteUrl?: string[]; refundBody?: unknown }) {
  await page.route("**/billing/options", (route) =>
    route.fulfill({
      json: { data: { stripe_ready: true, mode: "test", intervals: ["monthly", "yearly"], currencies: ["USD", "ILS"], default_currency: "ILS" } },
    }),
  );
  await page.route("**/billing/plan-quote*", (route) => {
    (seen.quoteUrl ??= []).push(route.request().url());
    const yearly = route.request().url().includes("interval=yearly");
    const net = yearly ? 35000 : 3500;
    return route.fulfill({
      json: { data: { price_net_minor: net, vat_minor: net * 0.18, processing_fee_minor: 0, processing_fee_vat_minor: 0, buyer_total_minor: net * 1.18, trial_days: 0 } },
    });
  });
  await page.route("**/checkout", (route) => {
    if (route.request().method() !== "POST") return route.fallback();
    seen.checkoutBody = route.request().postDataJSON();
    return route.fulfill({ json: { order_id: 1, checkout_url: "https://checkout.stripe.test/pay/cs_test_1" } });
  });
  await page.route("https://checkout.stripe.test/**", (route) =>
    route.fulfill({ contentType: "text/html", body: "<html><body><h1 id='stripe-page'>Stripe test page</h1></body></html>" }),
  );
}

test.describe("Stripe checkout page", () => {
  for (const lang of LANGS) {
    test(`${lang}: period and currency choices send only ids to the server and open Stripe`, async ({ browser, request }) => {
      const student = await createStudent(request, `Stripe ${lang}`);
      const page = await openAs(browser, student, { lang, request, viewport: PHONE });
      const seen: Parameters<typeof stubStripeFacing>[1] = {};
      await stubStripeFacing(page, seen);
      await gotoApp(page, "/checkout?plan=student");
      await expect(page.getByTestId("stripe-options")).toBeVisible({ timeout: 25_000 });
      await expect(page.getByTestId("checkout-test-mode")).toBeVisible();

      await page.getByTestId("stripe-options").locator("select").nth(0).selectOption("yearly");
      await page.getByTestId("stripe-options").locator("select").nth(1).selectOption("USD");
      await expect(page.getByTestId("stripe-quote")).toContainText(/413|41,3|‏413/, { timeout: 15_000 }); // 350.00 + 18 % VAT = 413.00
      expect(seen.quoteUrl?.some((u) => u.includes("interval=yearly") && u.includes("currency=USD"))).toBe(true);
      expect(await horizontalOverflow(page), "no horizontal scroll on a phone").toBe(0);
      await shot(page, `stripe-checkout-${lang}`);

      await page.getByTestId("checkout-pay").click();
      await expect(page.locator("#stripe-page")).toBeVisible({ timeout: 15_000 });
      const body = seen.checkoutBody as Record<string, unknown>;
      expect(Object.keys(body).sort()).toEqual(["currency", "interval", "plan_id"]);
      expect(body.interval).toBe("yearly");
      expect(body.currency).toBe("USD");
    });
  }
});

test.describe("Stripe return page", () => {
  test("paid, failed with retry, canceled and a late webhook are shown from the server state", async ({ browser, request }) => {
    const student = await createStudent(request, "Stripe Return");
    const page = await openAs(browser, student, { viewport: DESKTOP });
    const seen: Parameters<typeof stubStripeFacing>[1] = {};
    await stubStripeFacing(page, seen);
    await page.route("**/checkout/*/retry", (route) =>
      route.fulfill({ json: { order_id: 99, checkout_url: "https://checkout.stripe.test/pay/cs_test_retry" } }),
    );

    const paid = seedOrder(student.id, { status: 'paid' });
    await gotoApp(page, `/checkout?status=success&order=${paid}`);
    await expect(page.getByTestId("checkout-return")).toHaveAttribute("data-status", "paid", { timeout: 25_000 });

    const failed = seedOrder(student.id, { status: "failed", failure_message: "Your card has insufficient funds.", paid_at: null });
    await gotoApp(page, `/checkout?status=success&order=${failed}`);
    await expect(page.getByTestId("checkout-return")).toHaveAttribute("data-status", "failed", { timeout: 25_000 });
    await expect(page.getByText("Your card has insufficient funds.")).toBeVisible();
    await page.getByRole("button", { name: "Try again" }).click();
    await expect(page.locator("#stripe-page")).toBeVisible({ timeout: 15_000 });

    const canceled = seedOrder(student.id, { status: "canceled", paid_at: null });
    await gotoApp(page, `/checkout?status=canceled&order=${canceled}`);
    await expect(page.getByRole("heading", { name: "Payment cancelled" })).toBeVisible({ timeout: 25_000 });

    // the webhook arrives while the buyer waits: the page follows the server
    const pending = seedOrder(student.id, { status: "pending", paid_at: null });
    await gotoApp(page, `/checkout?status=success&order=${pending}`);
    await expect(page.getByTestId("checkout-return")).toHaveAttribute("data-status", "pending", { timeout: 25_000 });
    phpEval(`App\\Models\\Order::whereKey($args['id'])->update(['status' => 'paid', 'paid_at' => now()]); echo json_encode(true);`, { id: pending });
    await expect(page.getByTestId("checkout-return")).toHaveAttribute("data-status", "paid", { timeout: 20_000 });
    await shot(page, "stripe-return-paid");
  });

  test("another person's order is not readable", async ({ request }) => {
    const owner = await createStudent(request, "Order Owner");
    const other = await createStudent(request, "Order Other");
    const id = seedOrder(owner.id);
    expect((await request.get(`${API_URL}/checkout/${id}`, { headers: authHeaders(other.token) })).status()).toBe(404);
    expect((await request.get(`${API_URL}/billing/invoices/${id}`, { headers: authHeaders(other.token) })).status()).toBe(404);
    expect((await request.get(`${API_URL}/checkout/${id}`, { headers: authHeaders(owner.token) })).status()).toBe(200);
    expect((await request.get(`${API_URL}/admin/payments/report`, { headers: authHeaders(owner.token) })).status()).toBe(403);
    expect((await request.get(`${API_URL}/admin/orders/${id}`, { headers: authHeaders(owner.token) })).status()).toBe(403);
    expect((await request.post(`${API_URL}/admin/orders/${id}/refund`, { headers: authHeaders(owner.token), data: { reason: "buyer_requested", confirm: true } })).status()).toBe(403);
  });
});

test.describe("Billing history and invoices", () => {
  for (const lang of LANGS) {
    test(`${lang}: history, receipt and a printable invoice with the VAT line, no overflow on a phone`, async ({ browser, request }) => {
      const student = await createStudent(request, `Billing ${lang}`);
      seedOrder(student.id);
      const page = await openAs(browser, student, { lang, request, viewport: PHONE });
      await gotoApp(page, "/profile/settings");
      await expect(page.getByTestId("billing-history")).toBeVisible({ timeout: 25_000 });
      await expect(page.getByTestId("billing-history").locator("tr")).toHaveCount(2);
      await page.getByTestId("billing-history").locator("button").first().click();
      await expect(page.getByTestId("invoice-dialog")).toContainText("TLM-2026-");
      await expect(page.getByTestId("invoice-dialog")).toContainText(/630|6\.30|6,30/);
      await expect(page.getByTestId("invoice-dialog")).toContainText("18");
      await shot(page, `stripe-invoice-${lang}`);
      await page.keyboard.press("Escape");
      expect(await horizontalOverflow(page)).toBe(0);
    });
  }
});

test.describe("Admin Stripe transactions", () => {
  test("report, filters, detail and a confirmed partial refund (Stripe stubbed) on desktop and phone", async ({ browser, request }) => {
    const admin = await createAdmin(request, "Stripe Admin");
    const buyer = await createStudent(request, "Stripe Buyer");
    const id = seedOrder(buyer.id);
    for (const [view, size] of [["desktop", DESKTOP], ["phone", PHONE]] as const) {
      const page = await openAs(browser, admin, { viewport: size });
      let refundBody: Record<string, unknown> | undefined;
      await page.route("**/admin/orders/*/refund", (route) => {
        refundBody = route.request().postDataJSON();
        return route.fulfill({ json: { data: { refund: { status: "succeeded" }, order: {} } } });
      });
      await gotoApp(page, "/admin/orders");
      await expect(page.getByTestId("stripe-transactions")).toBeVisible({ timeout: 30_000 });
      await expect(page.getByTestId("stripe-report")).toContainText("ILS", { timeout: 20_000 });
      await expect(page.getByTestId("stripe-orders")).toContainText("TLM-2026-");
      await page.getByTestId("stripe-orders").getByRole("button", { name: "Details" }).first().click();
      const dlg = page.getByTestId("admin-order-dialog");
      await expect(dlg).toContainText(buyer.name);
      const refundForm = dlg.getByTestId("refund-form");
      await expect(refundForm).toBeVisible();
      const send = refundForm.getByRole("button", { name: "Refund" });
      await expect(send).toBeDisabled(); // needs the confirmation tick
      await refundForm.getByLabel("Amount to refund (leave empty for the full remaining amount)").fill("10.50");
      await refundForm.getByRole("checkbox").check();
      await send.click();
      await expect.poll(() => refundBody?.amount_minor).toBe(1050);
      expect(refundBody?.confirm).toBe(true);
      expect(await horizontalOverflow(page), `${view}: no horizontal scroll`).toBe(0);
      await shot(page, `stripe-admin-${view}`);
      await page.context().close();
    }
    expect(id).toBeGreaterThan(0);
  });
});

/** Admin > Integrations > Stripe: the shared Environments panel (test / live). Real API and database, no Stripe contact, never live verification. */
test.describe("Stripe environments in Admin > Integrations", () => {
  for (const [lang, size] of [["en", DESKTOP], ["ar", PHONE], ["he", PHONE]] as const) {
    test(`${lang}: test and live are separate tabs with their own credentials and status; live stays blocked`, async ({ browser, request }) => {
      const admin = await createAdmin(request, `Stripe Env ${lang}`);
      phpEval(`app('db')->table('users')->where('id', $args['id'])->update(['admin_permissions' => json_encode(['integrations.*'])]); echo 1;`, { id: admin.id });
      const page = await openAs(browser, admin, { lang, request, viewport: size });
      await gotoApp(page, "/admin/integrations?tab=stripe");
      await expect(page.getByTestId("environments-panel")).toBeVisible({ timeout: 30_000 });
      // test is the default environment and is used for new payments
      await expect(page.getByTestId("env-tab-test")).toHaveAttribute("aria-selected", "true");
      await expect(page.getByTestId("env-selected")).toBeVisible();
      await expect(page.getByTestId("env-webhook-url")).toContainText("/api/v1/webhooks/stripe");
      await expect(page.getByTestId("field-group-test")).toBeVisible();
      await expect(page.getByTestId("field-group-live")).toHaveCount(0); // the other environment's credentials are hidden
      // live: its own credentials, nothing approved, every blocker listed, never "ready"
      await page.getByTestId("env-tab-live").click();
      await expect(page.getByTestId("field-group-live")).toBeVisible();
      await expect(page.getByTestId("field-group-test")).toHaveCount(0);
      await expect(page.getByTestId("env-ready")).toBeVisible();
      await expect(page.getByTestId("env-blockers").locator("li")).toHaveCount(4);
      await expect(page.getByTestId("env-row-approval")).toHaveAttribute("data-state", "warn");
      await expect(page.getByTestId("env-test-connection")).toBeVisible();
      await expect(page.getByTestId("env-verify-webhook")).toBeVisible();
      expect(await horizontalOverflow(page), "no horizontal scroll").toBe(0);
      await shot(page, `stripe-environments-${lang}`);
      await page.context().close();
    });
  }
});

test("test and live payments are marked in the admin report and never summed", async ({ browser, request }) => {
  const admin = await createAdmin(request, "Stripe Mode Admin");
  const buyer = await createStudent(request, "Stripe Mode Buyer");
  seedOrder(buyer.id, { mode: "test" });
  seedOrder(buyer.id, { mode: "live" });
  const page = await openAs(browser, admin, { viewport: DESKTOP });
  await gotoApp(page, "/admin/orders");
  await expect(page.getByTestId("stripe-report")).toBeVisible({ timeout: 30_000 });
  await expect(page.getByTestId("stripe-report-test-ILS")).toBeVisible({ timeout: 20_000 });
  await expect(page.getByTestId("stripe-report-live-ILS")).toBeVisible();
  await expect(page.getByTestId("stripe-orders").getByTestId("mode-badge-live").first()).toBeVisible();
  await expect(page.getByTestId("stripe-orders").getByTestId("mode-badge-test").first()).toBeVisible();
  await page.getByTestId("stripe-mode-filter").selectOption("live");
  await expect(page.getByTestId("stripe-orders").getByTestId("mode-badge-test")).toHaveCount(0, { timeout: 15_000 });
  await page.context().close();
});
