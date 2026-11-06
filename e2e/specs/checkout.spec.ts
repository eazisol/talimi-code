import {
  authHeaders,
  expect,
  gotoApp,
  registerUser,
  shot,
  signInWithToken,
  test,
} from "../support/fixtures";
import { API_URL } from "../support/env";

test.describe("Flow 5 - checkout with payments disabled", () => {
  test("Confirm plan shows 'Payments are currently unavailable' (503) without crashing", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "Checkout");

    // Precondition: the API runs with PAYMENTS_FAKE unset/false.
    const plans = (await (await page.request.get(`${API_URL}/plans`)).json()).data as Array<{
      id: number;
      code: string;
    }>;
    const probe = await page.request.post(`${API_URL}/checkout`, {
      headers: authHeaders(user.token),
      data: { plan_id: plans.find((p) => p.code === "student")?.id ?? plans[0].id },
    });
    test.skip(
      probe.status() !== 503,
      `API has payments enabled (POST /checkout -> ${probe.status()})`,
    );
    expect((await probe.json()).code).toBe("PAYMENTS_UNAVAILABLE");

    const pageErrors: string[] = [];
    page.on("pageerror", (error) => pageErrors.push(error.message));

    await signInWithToken(page, user.token);
    await gotoApp(page, "/checkout?plan=student");
    await expect(page.getByRole("heading", { name: "Choose your plan" })).toBeVisible();
    await expect(page.getByRole("button", { name: /Student/ })).toBeVisible();

    const checkoutResponse = page.waitForResponse(
      (response) =>
        response.url() === `${API_URL}/checkout` && response.request().method() === "POST",
    );
    await page.getByRole("button", { name: "Confirm plan" }).click();
    expect((await checkoutResponse).status()).toBe(503);

    await expect(page.getByRole("alert")).toHaveText("Payments are currently unavailable");
    await expect(page.getByRole("button", { name: "Confirm plan" })).toBeEnabled();
    await expect(page.getByRole("heading", { name: "Plan activated" })).toHaveCount(0);
    await expect(page.getByText("This page didn't load")).toHaveCount(0);
    await shot(page, "05-checkout-payments-unavailable");
    expect(pageErrors, "no uncaught page errors").toEqual([]);
  });

  test("pricing page renders its plan links", async ({ page }) => {
    await gotoApp(page, "/pricing");
    const checkoutLinks = page.locator('a[href*="/checkout"]');
    await expect(checkoutLinks.first()).toBeVisible();
    expect(await checkoutLinks.count()).toBeGreaterThanOrEqual(1);
    await expect(page.locator('main a[href="/signup"], a[href="/signup"]').first()).toBeVisible();
    const hrefs = await checkoutLinks.evaluateAll((links) =>
      links.map((link) => link.getAttribute("href")),
    );
    expect(hrefs.every((href) => /\/checkout\?plan=\w+/.test(href ?? ""))).toBe(true);
    await shot(page, "05-pricing");

    await checkoutLinks.first().click();
    await expect(page).toHaveURL(/\/checkout\?plan=/);
  });
});
