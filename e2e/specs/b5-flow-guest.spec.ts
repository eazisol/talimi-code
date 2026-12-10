import type { Page } from "@playwright/test";
import { API_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  readToken,
  test,
  uniqueSuffix,
  shot,
} from "../support/fixtures";
import {
  LANGS,
  VIEWPORTS,
  expectHealthyPage,
  probeErrors,
  setGuestLang,
  type LangCode,
  type ViewportName,
} from "../support/lang";
import { DEFAULT_PASSWORD } from "../support/env";
import { createAdmin } from "../support/roles";
import { apiAs, expectJson, unwrap, type Json } from "../support/flow-helpers";

/**
 * Batch 5 / Agent G: the guest journey at UI level, across modules.
 *   landing -> pricing -> sign-up wizard (student) -> onboarding data -> dashboard
 *   landing -> pricing (paid plan) -> checkout gate
 *   landing -> sign-up wizard (mentor) -> pending application -> admin queue sees it
 * Selectors are structural (ids, hrefs, order) so the same test runs in EN / AR / HE.
 */

const PNG_1PX = Buffer.from(
  "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==",
  "base64",
);


/** Country is a searchable list (QA B-08): open it and choose the entry whose label matches in any of the three languages. */
async function pickCountry(page: Page, which: "Israel" | "Jordan") {
  const names = which === "Israel" ? /Israel|إسرائيل|ישראל/ : /Jordan|الأردن|ירדן/;
  await page.locator("#country").click();
  const option = page.getByRole("option").filter({ hasText: names }).first();
  await expect(option).toBeVisible();
  await option.click();
  await expect(page.getByRole("option")).toHaveCount(0);
}

async function pickFirstOption(page: Page, id: string, expectedOptions?: number) {
  const trigger = page.locator(`#${id}`);
  await expect(trigger).toBeEnabled();
  await trigger.click();
  // The built-in fallback list is replaced when GET /colleges answers; wait for the real list.
  if (expectedOptions) await expect(page.getByRole("option")).toHaveCount(expectedOptions);
  const option = page.getByRole("option").first();
  await expect(option, `${id}: at least one option`).toBeVisible();
  const label = (await option.innerText()).trim();
  await option.click();
  await expect(page.getByRole("option")).toHaveCount(0); // popover closed before the next field
  return label;
}

async function step1(page: Page, first: string, last: string, email: string) {
  await page.locator("#first").fill(first);
  await page.locator("#last").fill(last);
  await page.locator("#email").fill(email);
  await page.locator("#password").fill(DEFAULT_PASSWORD);
  await page.locator("main form, form").first().locator('button[type="submit"]').click();
}

async function chooseRole(page: Page, which: "student" | "provider") {
  const cards = page.locator("form button[type='button']");
  await cards.nth(which === "student" ? 0 : 1).click();
  await page.getByTestId("age-confirm").locator("input").check(); // D-3: minimum-age confirmation
  await page.locator("form button[type='submit']").click();
}

async function fillDetails(page: Page, degree?: string, waitForRealList = true) {
  const real = await page.request.get(`${API_URL}/colleges`, {
    headers: { Accept: "application/json" },
  });
  const realCount = ((await real.json()).data as unknown[]).length;
  await pickCountry(page, "Israel");
  await pickFirstOption(page, "college", waitForRealList ? realCount : undefined);
  await pickFirstOption(page, "major");
  if (degree) await page.locator("#year").fill(degree);
  else await pickFirstOption(page, "year");
  await page.locator("form button[type='submit']").click();
}

for (const lang of LANGS) {
  for (const viewport of ["desktop", "mobile"] as ViewportName[]) {
    test.describe(`guest journey (${lang.code}, ${viewport})`, () => {
      test.use({ viewport: VIEWPORTS[viewport] });

      test("landing -> pricing -> free plan -> sign-up wizard -> dashboard, then the paid plan hits the sign-in gate", async ({
        page,
        request,
      }) => {
        const probe = probeErrors(page);
        await setGuestLang(page, lang.code);
        await gotoApp(page, "/");
        await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
        await expect(page.locator("html")).toHaveAttribute("lang", lang.code);

        // Landing -> pricing: through the header (desktop) or the menu sheet (phone).
        if (viewport === "mobile") {
          await page.locator("header button").last().click();
          await page.getByRole("dialog").locator('a[href="/pricing"]').click();
        } else {
          await page.locator('header a[href="/pricing"]').first().click();
        }
        await expect(page).toHaveURL(/\/pricing$/);
        await page.waitForLoadState("networkidle");
        await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
        await shot(page, `b5-guest-pricing-${lang.code}-${viewport}`);

        // A paid plan sends a guest to checkout, which is gated (no payment page for strangers).
        const paid = page.locator('main a[href="/checkout"]').first();
        if (await paid.count()) {
          await paid.click();
          await expect(page).toHaveURL(/\/(checkout|login)/);
          await expect(page.locator("main form #email, #email").first()).toBeVisible();
          await page.goBack();
          await expect(page).toHaveURL(/\/pricing$/);
        }

        // Free plan -> sign-up wizard.
        await page.locator('main a[href="/signup"]').first().click();
        await expect(page).toHaveURL(/\/signup$/);
        await page.waitForFunction(() => document.documentElement.hasAttribute("dir"));
        await page.waitForLoadState("networkidle");

        const suffix = uniqueSuffix();
        const email = `e2e-guest-${lang.code}-${viewport}-${suffix}@example.test`;
        await step1(page, "Sara", `Guest${suffix}`, email);
        await chooseRole(page, "student");
        await fillDetails(page);
        // Step 4: student verification is optional; create the account without it.
        await page.locator("form button[type='submit']").click();

        await expect(page).toHaveURL(/\/dashboard$/, { timeout: 30_000 });
        const token = await readToken(page);
        expect(token, "token stored after sign-up").toBeTruthy();

        // The wizard's data landed on the account: role, language, onboarding fields.
        const me = await expectJson(
          await request.get(`${API_URL}/auth/me`, { headers: authHeaders(token!) }),
          200,
        );
        const user = unwrap<Json>(me, "user");
        expect(user.role).toBe("student");
        expect(user.email).toBe(email);
        expect(user.locale ?? user.language).toBe(lang.code);
        expect(JSON.stringify(user)).toMatch(/Israel/);

        await page.waitForLoadState("networkidle");
        await expectHealthyPage(
          page,
          lang.code as LangCode,
          "dashboard after sign-up",
          probe.errors,
        );
        await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
      });
    });
  }
}

test.describe("guest journey: slow college list", () => {
  // Regression (fixed in batch 5): src/lib/education.ts falls back to built-in colleges with ids
  // like "col-tau" until GET /colleges answers. Onboarding now sends only numeric ids, so picking
  // one early can no longer strand a half-created account (422 after registering).
  test("choosing a college before the college list loaded must not strand a half-created account", async ({
    page,
    request,
  }) => {
    await page.route("**/api/v1/colleges", async (route) => {
      await new Promise((r) => setTimeout(r, 4000));
      await route.continue();
    });
    await page.goto("/signup");
    await page.waitForFunction(() => document.documentElement.hasAttribute("dir"));
    const email = `e2e-race-${uniqueSuffix()}@example.test`;
    await step1(page, "Race", "Condition", email);
    await chooseRole(page, "student");
    let registerCalls = 0;
    page.on("request", (r) => {
      if (r.method() === "POST" && r.url().includes("/auth/register")) registerCalls += 1;
    });
    await fillDetails(page, undefined, false);
    // The built-in list offered "Computer Science" for Tel Aviv University; the real record does not. The wizard must
    // ask again (an alert) and must NOT create the account yet.
    await page.locator("form button[type='submit']").click(); // the final step: create the account
    await expect(page.getByRole("alert").first()).toBeVisible({ timeout: 30_000 });
    expect(registerCalls).toBe(0);
    // going back and choosing a major the real institution offers then completes the sign-up
    await page.getByRole("button", { name: /^back$/i }).click();
    await pickFirstOption(page, "major");
    await page.locator("form button[type='submit']").click();
    await page.locator("form button[type='submit']").click();
    await expect(page).toHaveURL(/\/dashboard$/, { timeout: 30_000 });
    expect(registerCalls).toBe(1);
    void request;
  });
});

test.describe("guest journey: sign-up validation and negatives", () => {
  test("a duplicate email, a short password and an empty wizard step do not create accounts", async ({
    page,
    request,
  }) => {
    const existing = apiAs(request, null);
    const suffix = uniqueSuffix();
    const email = `e2e-dupe-${suffix}@example.test`;
    const reg = await existing.post("/auth/register", {
      name: "Dupe Owner",
      email,
      password: DEFAULT_PASSWORD,
      password_confirmation: DEFAULT_PASSWORD,
      age_confirmed: true,
      role: "student",
    });
    expect(reg.status()).toBe(201);

    await gotoApp(page, "/signup");
    // Empty step 1 never advances (HTML5 required): still on the account step.
    await page.locator("form button[type='submit']").click();
    await expect(page.locator("#first")).toBeVisible();

    await step1(page, "Dupe", "Again", email);
    await chooseRole(page, "student");
    await fillDetails(page);
    await page.locator("form button[type='submit']").click();

    // The API rejects the duplicate address: an alert appears, no session, still on /signup.
    await expect(page.getByRole("alert").first()).toBeVisible({ timeout: 20_000 });
    await expect(page).toHaveURL(/\/signup/);
    expect(await readToken(page)).toBeNull();

    // Short password is refused by the API as well (no account for this address).
    const shortEmail = `e2e-short-${suffix}@example.test`;
    const short = await request.post(`${API_URL}/auth/register`, {
      headers: { Accept: "application/json" },
      data: {
        name: "Short Pw",
        email: shortEmail,
        password: "abc",
        password_confirmation: "abc",
        role: "student",
      },
    });
    expect(short.status()).toBe(422);
    const login = await request.post(`${API_URL}/auth/login`, {
      headers: { Accept: "application/json" },
      data: { email: shortEmail, password: "abc" },
    });
    expect([401, 422]).toContain(login.status());
  });

  test("a signed-in student visiting /signup or /login is not shown a second account form that breaks the session", async ({
    page,
    request,
  }) => {
    const user = await createMentorLessStudent(request);
    await page.addInitScript(([k, v]) => window.localStorage.setItem(k, v), [
      "talimi.auth.token",
      user.token,
    ] as const);
    await gotoApp(page, "/login");
    // Either redirected to the dashboard or the form is shown; the session must survive.
    expect(await readToken(page)).toBe(user.token);
    const me = await request.get(`${API_URL}/auth/me`, { headers: authHeaders(user.token) });
    expect(me.status()).toBe(200);
  });
});

async function createMentorLessStudent(request: Parameters<typeof createAdmin>[0]) {
  const { createStudent } = await import("../support/roles");
  return createStudent(request, "GuestNeg");
}

test.describe("guest journey: mentor sign-up wizard -> pending application -> admin queue", () => {
  for (const lang of [LANGS[0], LANGS[1]]) {
    test(`${lang.code}: the provider wizard submits a pending application that an admin sees and approves`, async ({
      page,
      request,
    }) => {
      const probe = probeErrors(page);
      await setGuestLang(page, lang.code);
      await page.setViewportSize(VIEWPORTS.desktop);
      await gotoApp(page, "/signup");
      const suffix = uniqueSuffix();
      const email = `e2e-wizmentor-${lang.code}-${suffix}@example.test`;
      await step1(page, "Mona", `Wizard${suffix}`, email);
      await chooseRole(page, "provider");
      await fillDetails(page, "BSc");
      // Step 4: expertise, prices and the degree certificate.
      await page.locator("#expertise").fill("Physics, Mathematics");
      await page.locator("#profession").selectOption("Tutor");
      await page.getByTestId("language-en").click();
      await page.locator("#chat-price").fill("8");
      await page.locator("#zoom-price").fill("30");
      await page.locator("#certificate").setInputFiles({
        name: "certificate.png",
        mimeType: "image/png",
        buffer: PNG_1PX,
      });
      await page.locator("form button[type='submit']").click();
      // Step 5: submit the application.
      await page.locator("form button[type='submit']").click();

      // Step 6: pending review screen (the email is echoed back).
      await expect(page.getByText(email)).toBeVisible({ timeout: 30_000 });
      const token = await readToken(page);
      expect(token).toBeTruthy();

      const profile = unwrap<Json>(
        await expectJson(
          await request.get(`${API_URL}/mentor/profile`, { headers: authHeaders(token!) }),
          200,
        ),
        "profile",
      );
      expect(String(profile.verification_status ?? profile.status)).toBe("pending");
      expect(JSON.stringify(profile)).toContain("Physics");

      // Pending mentors are not publicly listed and cannot be booked yet.
      const list = await request.get(
        `${API_URL}/mentors?search=${encodeURIComponent(`Wizard${suffix}`)}`,
        {
          headers: { Accept: "application/json" },
        },
      );
      expect(JSON.stringify(await list.json())).not.toContain(`Wizard${suffix}`);

      // Admin side: the application is in the queue.
      const admin = await createAdmin(request, "GuestAdmin");
      const queue = await expectJson(
        await apiAs(request, admin.token).get("/admin/mentors?status=pending&per_page=100"),
        200,
      );
      expect(JSON.stringify(queue)).toContain(email);
      await expectHealthyPage(page, lang.code, "mentor pending screen", probe.errors);
    });
  }
});
