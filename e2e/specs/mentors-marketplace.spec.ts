import { API_URL, BASE_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  shot,
  signInWithToken,
  test,
  uniqueSuffix,
} from "../support/fixtures";
import {
  expectHealthyPage,
  horizontalOverflow,
  probeErrors,
  setAccountLocale,
  type LangCode,
} from "../support/lang";
import {
  applyAsMentor,
  createAdmin,
  publicMentorSlugs,
  registerStudent,
  setProviderPlan,
  setProviderPlanLike,
} from "../support/mentors-b4-helpers";

const PHONE = { width: 390, height: 844 };

/** A second signed-in tab in its OWN context (localStorage is shared inside a context). */
async function otherPage(
  browser: import("@playwright/test").Browser,
  token: string,
  viewport?: { width: number; height: number },
) {
  const context = await browser.newContext({ baseURL: BASE_URL, viewport });
  const p = await context.newPage();
  await signInWithToken(p, token);
  return p;
}

function saveProfile(p: import("@playwright/test").Page) {
  const done = p.waitForResponse(
    (r) => r.url().endsWith("/mentor/profile") && r.request().method() === "PUT",
  );
  return p
    .getByTestId("mentor-save-profile")
    .click()
    .then(() => done);
}

async function approveViaAdminUi(page: import("@playwright/test").Page, email: string) {
  await gotoApp(page, "/admin/mentors");
  const row = page.locator(`[data-testid="mentor-row"][data-email="${email}"]`);
  await expect(row).toBeVisible();
  await row.getByTestId("mentor-approve").click();
  await page.getByTestId("mentor-check-certificate").click();
  await page.getByTestId("mentor-check-identity").click();
  await page.getByTestId("mentor-approve-confirm").click();
  await expect(row).toHaveCount(0);
}

async function searchDirectory(page: import("@playwright/test").Page, text: string) {
  await gotoApp(page, "/mentors");
  await page.getByTestId("mentor-search").fill(text);
  await expect(page.getByTestId("mentor-count")).toBeVisible();
}

test.describe("mentors - apply, review, directory", () => {
  test("apply -> admin approves in UI -> hidden until plan active -> listed, searchable, public profile", async ({
    page,
    request,
    browser,
  }) => {
    const admin = await createAdmin(request);
    const student = await registerStudent(request);
    const tag = uniqueSuffix();
    const mentor = await applyAsMentor(request, "apply", {
      field: `Astro${tag}`,
      languages: ["Hebrew"],
    });

    // Pending: not listed.
    expect(await publicMentorSlugs(request, `&q=Astro${tag}`)).toEqual([]);

    await signInWithToken(page, admin.token);
    await approveViaAdminUi(page, mentor.email);
    await shot(page, "mentors-admin-approved");

    // Approved but plan inactive: still hidden (entitlement is not bypassed).
    expect(await publicMentorSlugs(request, `&q=Astro${tag}`)).toEqual([]);
    const gated = await request.get(`${API_URL}/mentor/availability`, {
      headers: authHeaders(mentor.token),
    });
    expect(gated.status()).toBe(403);
    expect((await gated.json()).code).toBe("PROVIDER_PLAN_INACTIVE");

    setProviderPlan(mentor.email, true);

    const studentPage = await otherPage(browser, student.token);
    await searchDirectory(studentPage, `Astro${tag}`);
    await expect(studentPage.getByTestId("mentor-card")).toHaveCount(1);
    await studentPage.getByTestId("filter-language").click();
    await studentPage.getByRole("option", { name: "Hebrew" }).click();
    await expect(studentPage.getByTestId("mentor-card")).toHaveCount(1);

    await studentPage.getByTestId("mentor-card").getByRole("link").first().click();
    await expect(studentPage).toHaveURL(new RegExp(`/mentors/${mentor.slug}`));
    await expect(studentPage.getByRole("heading", { name: mentor.name }).first()).toBeVisible();
  });

  test("rejection shows the reason; editing resubmits; admin approves", async ({
    page,
    request,
    browser,
  }) => {
    const admin = await createAdmin(request);
    const mentor = await applyAsMentor(request, "reject");

    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/mentors");
    const row = page.locator(`[data-testid="mentor-row"][data-email="${mentor.email}"]`);
    await row.getByTestId("mentor-reject").click();
    await page.getByTestId("mentor-reject-confirm").click();
    await expect(page.getByRole("alert")).toBeVisible(); // reason required
    await page.getByTestId("mentor-reject-reason").fill("Scan is unreadable");
    await page.getByTestId("mentor-reject-confirm").click();
    await expect(row).toHaveCount(0);

    // Mentor sees the reason and resubmits through the settings form.
    const mentorPage = await otherPage(browser, mentor.token);
    await gotoApp(mentorPage, "/mentor/settings");
    await expect(mentorPage.getByTestId("mentor-rejection-reason")).toHaveText(
      "Scan is unreadable",
    );
    await mentorPage.locator("#bio").fill("Fixed bio after rejection");
    await saveProfile(mentorPage);
    await expect(mentorPage.getByTestId("mentor-status-badge")).toHaveAttribute(
      "data-status",
      "pending",
    );
    await shot(mentorPage, "mentors-resubmitted");

    // Back in the admin queue; approve.
    await approveViaAdminUi(page, mentor.email);
    const mine = await request.get(`${API_URL}/mentor/profile`, {
      headers: authHeaders(mentor.token),
    });
    expect((await mine.json()).data.verification_status).toBe("approved");
  });

  test("profile edit is reflected on the public profile", async ({ page, request, browser }) => {
    const admin = await createAdmin(request);
    const student = await registerStudent(request);
    const mentor = await applyAsMentor(request, "edit");
    const approve = await request.post(`${API_URL}/admin/mentors/${mentor.profileId}/approve`, {
      headers: authHeaders(admin.token),
    });
    expect(approve.status()).toBe(200);
    setProviderPlan(mentor.email, true);

    await signInWithToken(page, mentor.token);
    await gotoApp(page, "/mentor/settings");
    const bio = `Edited bio ${uniqueSuffix()}`;
    await page.locator("#bio").fill(bio);
    await saveProfile(page);
    await expect(page.getByTestId("mentor-status-badge")).toHaveAttribute(
      "data-status",
      "approved",
    );

    const studentPage = await otherPage(browser, student.token);
    await gotoApp(studentPage, `/mentors/${mentor.slug}`);
    await expect(studentPage.getByText(bio)).toBeVisible();
  });

  test("directory paginates with load more and API-side search", async ({
    page,
    request,
    browser,
  }) => {
    test.setTimeout(300_000);
    const admin = await createAdmin(request);
    const student = await registerStudent(request);
    const run = uniqueSuffix();
    for (let i = 0; i < 13; i++) {
      const m = await applyAsMentor(request, `pg-${run}-${i}`, { field: `Pg${run}` });
      const r = await request.post(`${API_URL}/admin/mentors/${m.profileId}/approve`, {
        headers: authHeaders(admin.token),
      });
      expect(r.status()).toBe(200);
    }
    setProviderPlanLike(`e2e-b4-pg-${run}-`, true);

    await signInWithToken(page, student.token);
    await searchDirectory(page, `Pg${run}`);
    await expect(page.getByTestId("mentor-count")).toContainText("13");
    await expect(page.getByTestId("mentor-card")).toHaveCount(12);
    await page.getByTestId("mentor-load-more").click();
    await expect(page.getByTestId("mentor-card")).toHaveCount(13);
    await expect(page.getByTestId("mentor-load-more")).toHaveCount(0);
  });
});

test.describe("mentors - security", () => {
  test("role boundaries and cross-user access", async ({ request }) => {
    const student = await registerStudent(request);
    const a = await applyAsMentor(request, "sec-a");
    const b = await applyAsMentor(request, "sec-b");
    const get = (token: string, p: string) =>
      request.get(`${API_URL}${p}`, { headers: authHeaders(token) });

    expect((await get(student.token, "/mentor/profile")).status()).toBe(403);
    expect((await get(a.token, "/admin/mentors")).status()).toBe(403);
    expect((await get(a.token, `/admin/mentors/${b.profileId}/certificate`)).status()).toBe(403);
    expect(
      (
        await request.get(`${API_URL}/admin/mentors`, { headers: { Accept: "application/json" } })
      ).status(),
    ).toBe(401);

    const put = await request.put(`${API_URL}/mentor/profile`, {
      headers: authHeaders(a.token),
      data: { bio: "A only", user_id: b.id },
    });
    expect(put.status()).toBe(200);
    const bProfile = (await (await get(b.token, "/mentor/profile")).json()).data;
    expect(bProfile.bio).toBe("Initial bio");
  });
});

for (const lang of ["ar", "he"] as LangCode[]) {
  test.describe(`mentors - ${lang}`, () => {
    test(`directory, profile and admin queue render in ${lang}`, async ({
      page,
      request,
      browser,
    }) => {
      const probe = probeErrors(page);
      const admin = await createAdmin(request);
      const student = await registerStudent(request, `lang-${lang}`);
      const mentor = await applyAsMentor(request, `lang-${lang}`);
      await request.post(`${API_URL}/admin/mentors/${mentor.profileId}/approve`, {
        headers: authHeaders(admin.token),
      });
      setProviderPlan(mentor.email, true);
      await setAccountLocale(request, student.token, lang);
      await setAccountLocale(request, admin.token, lang);

      await signInWithToken(page, student.token);
      await gotoApp(page, "/mentors");
      await expect(page.getByTestId("mentor-card").first()).toBeVisible();
      await expectHealthyPage(page, lang, `directory ${lang}`, probe.errors);
      await gotoApp(page, `/mentors/${mentor.slug}`);
      await expectHealthyPage(page, lang, `profile ${lang}`, probe.errors);

      const adminPage = await otherPage(browser, admin.token);
      const adminProbe = probeErrors(adminPage);
      await gotoApp(adminPage, "/admin/mentors");
      await expect(adminPage.getByTestId("mentor-queue")).toBeVisible();
      await expectHealthyPage(
        adminPage,
        lang,
        `admin mentors ${lang}`,
        adminProbe.errors.filter((e) => !/same key/.test(e)),
      );
    });
  });
}

test.describe("mentors - phone viewport", () => {
  test.use({ viewport: PHONE, isMobile: true, hasTouch: true });

  test("directory and public profile have no horizontal overflow", async ({
    page,
    request,
    browser,
  }) => {
    const admin = await createAdmin(request);
    const student = await registerStudent(request);
    const mentor = await applyAsMentor(request, "phone");
    await request.post(`${API_URL}/admin/mentors/${mentor.profileId}/approve`, {
      headers: authHeaders(admin.token),
    });
    setProviderPlan(mentor.email, true);

    await signInWithToken(page, student.token);
    await gotoApp(page, "/mentors");
    await expect(page.getByTestId("mentor-card").first()).toBeVisible();
    expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
    await shot(page, "mentors-phone-directory");
    await gotoApp(page, `/mentors/${mentor.slug}`);
    expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
    await shot(page, "mentors-phone-profile");

    const mentorPage = await otherPage(browser, mentor.token, PHONE);
    await gotoApp(mentorPage, "/mentor/settings");
    await expect(mentorPage.getByTestId("mentor-profile-form")).toBeVisible();
    expect(await horizontalOverflow(mentorPage)).toBeLessThanOrEqual(0);
  });
});
