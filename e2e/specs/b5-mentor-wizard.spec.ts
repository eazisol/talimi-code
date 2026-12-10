import type { APIRequestContext, Page } from "@playwright/test";
import { API_URL } from "../support/env";
import { authHeaders, expect, gotoApp, shot, test, uniqueSuffix } from "../support/fixtures";
import { setGuestLang, type LangCode } from "../support/lang";
import { authSections } from "../../frontend/src/lib/i18n/auth";
import { setProviderPlan } from "../support/mentors-b4-helpers";
import { createAdmin } from "../support/roles";
import { DESKTOP, PHONE } from "../support/b5-mentor-helpers";

/**
 * Batch 5 / Agent B: the REAL six-step mentor sign-up wizard, clicked through the UI
 * (no API shortcut for the application itself). Text comes from the dictionaries.
 */

const PASSWORD = "E2e-Passw0rd!";
const CERT = {
  name: "degree.pdf",
  mimeType: "application/pdf",
  buffer: Buffer.from("%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n"),
};


/** Country is a searchable list (QA B-08): open it and choose the entry whose label matches in any of the three languages. */
async function pickCountry(page: Page, which: "Israel" | "Jordan") {
  const names = which === "Israel" ? /Israel|إسرائيل|ישראל/ : /Jordan|الأردن|ירדן/;
  await page.locator("#country").click();
  const option = page.getByRole("option").filter({ hasText: names }).first();
  await expect(option).toBeVisible();
  await option.click();
  await expect(page.getByRole("option")).toHaveCount(0);
}

async function runWizard(page: Page, lang: LangCode, email: string) {
  const w = authSections[lang].signupPage;
  await setGuestLang(page, lang);
  await gotoApp(page, "/signup");
  const next = page.locator("form button[type=submit]");

  // 1 account
  await expect(page.getByText(w.titleAccount)).toBeVisible();
  await page.locator("#first").fill("Wizard");
  await page.locator("#last").fill("Mentor");
  await page.locator("#email").fill(email);
  await page.locator("#password").fill(PASSWORD);
  await page.getByRole("button", { name: w.continueToRole }).click();

  // 2 role: continue stays disabled until a role is chosen
  await expect(next).toBeDisabled();
  await page.getByRole("button", { name: w.roleProvider }).click();
  await expect(next).toBeDisabled(); // D-3: the age confirmation is also required
  await page.getByTestId("age-confirm").locator("input").check(); // D-3: minimum-age confirmation
  await expect(next).toBeEnabled();
  await next.click();

  // 3 details (country required)
  await expect(
    page.getByText(w.stepCounter.replace("{step}", "3").replace("{total}", "5")),
  ).toBeVisible();
  await pickCountry(page, "Israel");
  await page.locator("#year").fill("MSc");
  // the phone number is a plain optional field: no fake verification / OTP
  await expect(page.locator("#phone")).toBeVisible();
  await expect(page.locator("#otp")).toHaveCount(0);
  await next.click();

  // 4 expertise, pricing and the degree certificate (the only document the application takes)
  await page.locator("#expertise").fill("Physics, Mechanics");
  await page.locator("#profession").selectOption("Tutor");
  await page.getByTestId("language-en").click();
  await page.locator("#chat-price").fill("7");
  await page.locator("#zoom-price").fill("25");
  await expect(page.locator("#transcript")).toHaveCount(0);
  await expect(page.locator("#cv")).toHaveCount(0);
  // the certificate is required: continuing without it shows an error and stays on the step
  await next.click();
  await expect(page.getByText(w.certificateRequired)).toBeVisible();
  await page.locator("#certificate").setInputFiles(CERT);
  await expect(page.getByText(w.certificateRequired)).toHaveCount(0);
  await next.click();

  // 5 submit
  await shot(page, `b5-wizard-step5-${lang}`);
  await next.click();

  // 6 pending review screen
  await expect(page.getByRole("heading", { name: w.reviewTitle })).toBeVisible();
  await expect(page.getByText(email)).toBeVisible();
  await shot(page, `b5-wizard-done-${lang}`);
}

async function apiLogin(request: APIRequestContext, email: string) {
  const res = await request.post(`${API_URL}/auth/login`, {
    headers: { Accept: "application/json" },
    data: { email, password: PASSWORD },
  });
  expect(res.status(), await res.text()).toBe(200);
  return (await res.json()).token as string;
}

test.describe("mentor sign-up wizard (UI)", () => {
  test("EN desktop: five steps create a pending unlisted applicant with certificate; admin approval + plan make it public", async ({
    page,
    request,
  }) => {
    await page.setViewportSize(DESKTOP);
    const email = `e2e-b5-wiz-${uniqueSuffix()}@example.test`;
    await runWizard(page, "en", email);

    const token = await apiLogin(request, email);
    const mine = await request.get(`${API_URL}/mentor/profile`, { headers: authHeaders(token) });
    const dto = (await mine.json()).data;
    expect(dto.verification_status ?? dto.verification).toBe("pending");
    expect(dto.is_listed ?? dto.listed).toBeFalsy();
    expect(JSON.stringify(dto)).toContain("Mechanics");
    expect(dto.has_certificate).toBe(true); // the certificate reached the server
    // not public while pending
    expect((await request.get(`${API_URL}/mentors/${dto.id}`)).status()).toBe(404);

    // admin approves; still hidden until the provider plan is active
    const admin = await createAdmin(request, "B5Wiz");
    const approve = await request.post(`${API_URL}/admin/mentors/${dto.profile_id}/approve`, {
      headers: authHeaders(admin.token),
    });
    expect([200, 204]).toContain(approve.status());
    expect((await request.get(`${API_URL}/mentors/${dto.id}`)).status()).toBe(404);
    setProviderPlan(email, true);
    const listed = await request.put(`${API_URL}/mentor/profile`, {
      headers: authHeaders(token),
      data: { is_listed: true },
    });
    expect(listed.status(), await listed.text()).toBe(200);
    expect((await request.get(`${API_URL}/mentors/${dto.id}`)).status()).toBe(200);
  });

  test("required fields block progress (email format, role, country, expertise)", async ({
    page,
  }) => {
    const w = authSections.en.signupPage;
    await gotoApp(page, "/signup");
    const next = page.locator("form button[type=submit]");
    await page.getByRole("button", { name: w.continueToRole }).click();
    await expect(page.locator("#first")).toBeVisible(); // empty form: native validation stops it
    await page.locator("#first").fill("A");
    await page.locator("#last").fill("B");
    await page.locator("#email").fill("not-an-email");
    await page.locator("#password").fill(PASSWORD);
    await page.getByRole("button", { name: w.continueToRole }).click();
    await expect(page.locator("#email")).toBeVisible(); // bad e-mail: still step 1
    await page.locator("#email").fill(`e2e-b5-req-${uniqueSuffix()}@example.test`);
    await page.getByRole("button", { name: w.continueToRole }).click();
    await expect(next).toBeDisabled();
    await page.getByRole("button", { name: w.roleProvider }).click();
    await page.getByTestId("age-confirm").locator("input").check(); // D-3: minimum-age confirmation
    await next.click();
    await next.click(); // country empty
    await expect(page.locator("#country")).toBeVisible();
    await pickCountry(page, "Jordan");
    await next.click();
    await next.click(); // expertise empty
    await expect(page.locator("#expertise")).toBeVisible();
  });

  test("duplicate e-mail is rejected at the final step with a visible error", async ({
    page,
    request,
  }) => {
    const email = `e2e-b5-dup-${uniqueSuffix()}@example.test`;
    const first = await request.post(`${API_URL}/auth/register`, {
      headers: { Accept: "application/json" },
      data: {
        name: "Existing",
        email,
        password: PASSWORD,
        password_confirmation: PASSWORD,
        age_confirmed: true,
        role: "student",
        locale: "en",
      },
    });
    expect(first.status()).toBe(201);
    const w = authSections.en.signupPage;
    await gotoApp(page, "/signup");
    const next = page.locator("form button[type=submit]");
    await page.locator("#first").fill("Dup");
    await page.locator("#last").fill("Mentor");
    await page.locator("#email").fill(email);
    await page.locator("#password").fill(PASSWORD);
    await page.getByRole("button", { name: w.continueToRole }).click();
    await page.getByRole("button", { name: w.roleProvider }).click();
    await page.getByTestId("age-confirm").locator("input").check(); // D-3: minimum-age confirmation
    await next.click();
    await pickCountry(page, "Jordan");
    await next.click();
    await page.locator("#expertise").fill("Math");
    await page.locator("#profession").selectOption("Tutor");
    await page.getByTestId("language-en").click();
    await page.locator("#certificate").setInputFiles(CERT);
    await next.click();
    await next.click();
    await expect(page.getByRole("alert")).toBeVisible();
    await expect(page.getByRole("heading", { name: w.reviewTitle })).toHaveCount(0);
  });

  for (const lang of ["ar", "he"] as const) {
    test(`${lang} phone: wizard completes in RTL without horizontal overflow`, async ({
      page,
      request,
    }) => {
      await page.setViewportSize(PHONE);
      const email = `e2e-b5-wiz-${lang}-${uniqueSuffix()}@example.test`;
      await runWizard(page, lang, email);
      await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
      );
      expect(overflow).toBeLessThanOrEqual(1);
      const token = await apiLogin(request, email);
      const mine = await request.get(`${API_URL}/mentor/profile`, { headers: authHeaders(token) });
      expect(mine.status()).toBe(200);
    });
  }
});
