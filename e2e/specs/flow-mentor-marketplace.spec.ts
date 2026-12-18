import { API_URL, BASE_URL, DEFAULT_PASSWORD } from "../support/env";
import {
  expect,
  gotoApp,
  registerUser,
  signInWithToken,
  test,
  uniqueSuffix,
} from "../support/fixtures";
import { apiAs, expectJson, unwrap, type Json } from "../support/flow-helpers";
import {
  LANGS,
  VIEWPORTS,
  expectHealthyPage,
  horizontalOverflow,
  probeErrors,
  setAccountLocale,
} from "../support/lang";
import { createAdmin, createMentor, createStudent, freshToken } from "../support/roles";

/**
 * Flow c: Mentor application -> admin approval -> public listing
 * (+ rejection, + plan-inactive hidden, + permissions).
 */

const PDF = Buffer.from("%PDF-1.4\n%e2e certificate\n");

/** Registers a mentor through the public API and submits an application (profile + certificate). */
async function applyAsMentor(request: Parameters<typeof createStudent>[0], label: string) {
  const suffix = uniqueSuffix();
  const email = `e2e-${label.toLowerCase()}-${suffix}@example.test`;
  const name = `E2E ${label} ${suffix}`;
  const reg = await request.post(`${API_URL}/auth/register`, {
    headers: { Accept: "application/json" },
    data: {
      name,
      email,
      password: DEFAULT_PASSWORD,
      password_confirmation: DEFAULT_PASSWORD,
      age_confirmed: true,
      role: "mentor",
      locale: "en",
    },
  });
  expect(reg.status()).toBe(201);
  const body = await reg.json();
  const api = apiAs(request, body.token);
  const profile = unwrap<Json>(
    await expectJson(
      await api.put("/mentor/profile", {
        profession: "Tutor",
        field: "Physics",
        university: "E2E University",
        bio: `Bio ${suffix}`,
        languages: ["en"],
        chat_price: 15,
        zoom_price: 25,
        timezone: "UTC",
      }),
      200,
    ),
  );
  await expectJson(
    await api.multipart("/mentor/profile/certificate", {
      certificate: { name: "cert.pdf", mimeType: "application/pdf", buffer: PDF },
    }),
    [200, 201],
  );
  return {
    api,
    token: body.token as string,
    userId: Number(body.user.id),
    name,
    email,
    slug: String(profile.id),
    profileId: Number(profile.profile_id),
  };
}

test.describe("mentor application -> admin approval -> public listing", () => {
  test("application is hidden until approved AND the provider plan is on, then listed", async ({
    request,
  }) => {
    const admin = await createAdmin(request, "McAdmin");
    const adminApi = apiAs(request, admin.token);
    const guest = apiAs(request, null);
    const student = await createStudent(request, "McStudent");
    const mentor = await applyAsMentor(request, "Applicant");

    // Before review: pending, not public, not bookable, cannot self-list or self-approve.
    expect((await guest.get(`/mentors/${mentor.slug}`)).status()).toBe(404);
    expect(
      JSON.stringify(
        await expectJson(await guest.get(`/mentors?q=${encodeURIComponent(mentor.name)}`), 200),
      ),
    ).not.toContain(mentor.name);
    expect((await mentor.api.put("/mentor/profile", { is_listed: true })).status()).toBe(422);
    expect((await mentor.api.post(`/admin/mentors/${mentor.profileId}/approve`)).status()).toBe(
      403,
    );
    const booking = await apiAs(request, student.token).post("/sessions", {
      mentor: mentor.slug,
      date: "2099-01-05",
      time: "10:00",
      type: "chat",
    });
    expect(booking.status()).toBeGreaterThanOrEqual(404);
    expect(booking.status()).toBeLessThan(500);

    // Admin sees it in the pending queue (with counts), certificate downloadable by admin only.
    const queue = await expectJson(await adminApi.get("/admin/mentors?status=pending"), 200);
    expect(JSON.stringify(queue)).toContain(mentor.name);
    expect((await adminApi.get(`/admin/mentors/${mentor.profileId}/certificate`)).status()).toBe(
      200,
    );
    expect(
      (
        await apiAs(request, student.token).get(`/admin/mentors/${mentor.profileId}/certificate`)
      ).status(),
    ).toBe(403);

    // Approve -> verified, but the provider plan is still off: still hidden.
    await expectJson(await adminApi.post(`/admin/mentors/${mentor.profileId}/approve`), 200);
    const own = unwrap<Json>(await expectJson(await mentor.api.get("/mentor/profile"), 200));
    expect(own.verification_status).toBe("approved");
    expect(
      (await guest.get(`/mentors/${mentor.slug}`)).status(),
      "approved but plan inactive stays hidden",
    ).toBe(404);
    expect(
      (await mentor.api.get("/mentor/availability")).status(),
      "plan inactive blocks provider features",
    ).toBe(403);

    // Admin switches the provider plan on -> public.
    await expectJson(
      await adminApi.put(`/admin/users/${mentor.userId}`, { provider_plan_active: true }),
      200,
    );
    const pub = unwrap<Json>(await expectJson(await guest.get(`/mentors/${mentor.slug}`), 200));
    expect(pub.name).toBe(mentor.name);
    expect(
      JSON.stringify(
        await expectJson(await guest.get(`/mentors?q=${encodeURIComponent(mentor.name)}`), 200),
      ),
    ).toContain(mentor.name);
    // Public payload never exposes the certificate or contact email.
    const publicText = JSON.stringify(pub);
    expect(publicText).not.toContain(mentor.email);
    expect(publicText).not.toMatch(/certificate/i);

    // Plan switched off again -> disappears again.
    await expectJson(
      await adminApi.put(`/admin/users/${mentor.userId}`, { provider_plan_active: false }),
      200,
    );
    expect((await guest.get(`/mentors/${mentor.slug}`)).status()).toBe(404);
  });

  test("rejection: reason shown to the applicant, never public, resubmission goes back to pending", async ({
    request,
  }) => {
    const admin = await createAdmin(request, "McRejectAdmin");
    const adminApi = apiAs(request, admin.token);
    const guest = apiAs(request, null);
    const mentor = await applyAsMentor(request, "Rejectee");

    expect(
      (await adminApi.post(`/admin/mentors/${mentor.profileId}/reject`, {})).status(),
      "reason required",
    ).toBe(422);
    await expectJson(
      await adminApi.post(`/admin/mentors/${mentor.profileId}/reject`, {
        reason: "Certificate unreadable",
      }),
      200,
    );
    const own = unwrap<Json>(await expectJson(await mentor.api.get("/mentor/profile"), 200));
    expect(own.verification_status).toBe("rejected");
    const me = await expectJson(await mentor.api.get("/auth/me"), 200);
    expect(JSON.stringify(me.user ?? me)).toContain("Certificate unreadable");
    expect((await guest.get(`/mentors/${mentor.slug}`)).status()).toBe(404);
    expect((await mentor.api.put("/mentor/profile", { is_listed: true })).status()).toBe(422);

    // Editing the profile is a resubmission.
    await expectJson(
      await mentor.api.put("/mentor/profile", { bio: "Updated after rejection" }),
      200,
    );
    const again = unwrap<Json>(await expectJson(await mentor.api.get("/mentor/profile"), 200));
    expect(again.verification_status).toBe("pending");
    const pending = await expectJson(await adminApi.get("/admin/mentors?status=pending"), 200);
    expect(JSON.stringify(pending)).toContain(mentor.name);
  });

  test("approved mentor with the plan switched off is hidden and cannot take bookings", async ({
    request,
  }) => {
    const mentor = await createMentor(request, { label: "NoPlan", planActive: false });
    const student = await createStudent(request, "NoPlanStudent");
    const guest = apiAs(request, null);
    expect((await guest.get(`/mentors/${mentor.slug}`)).status()).toBe(404);
    expect((await guest.get(`/mentors/${mentor.slug}/slots`)).status()).toBe(404);
    expect(
      JSON.stringify(
        await expectJson(await guest.get(`/mentors?q=${encodeURIComponent(mentor.name)}`), 200),
      ),
    ).not.toContain(mentor.name);
    const book = await apiAs(request, student.token).post("/sessions", {
      mentor: mentor.slug,
      date: "2099-01-05",
      time: "10:00",
      type: "chat",
    });
    expect([404, 422]).toContain(book.status());
    const m = apiAs(request, await freshToken(request, mentor));
    for (const path of ["/mentor/availability", "/mentor/earnings", "/mentor/students"]) {
      expect((await m.get(path)).status(), path).toBe(403);
    }
  });

  test("a student cannot become a provider by hitting mentor endpoints", async ({ request }) => {
    const student = await registerUser(request, "McNotMentor");
    const api = apiAs(request, student.token);
    expect((await api.put("/mentor/profile", { bio: "x" })).status()).toBe(403);
    const cert = await api.multipart("/mentor/profile/certificate", {
      certificate: { name: "c.pdf", mimeType: "application/pdf", buffer: PDF },
    });
    expect(cert.status()).toBe(403);
    expect((await api.put("/mentor/availability", { rules: [] })).status()).toBe(403);
    expect((await api.get("/admin/mentors")).status()).toBe(403);
  });
});

test.describe("mentor listing UI", () => {
  for (const lang of LANGS) {
    test(`${lang.code}: public profile page shows the mentor (desktop + phone, direction ${lang.dir})`, async ({
      page,
      request,
    }) => {
      const mentor = await createMentor(request, { label: `Ui${lang.code}` });
      const student = await createStudent(request, `McUi-${lang.code}`);
      await setAccountLocale(request, student.token, lang.code);
      const probe = probeErrors(page);
      await signInWithToken(page, student.token);
      for (const [name, size] of Object.entries(VIEWPORTS)) {
        await page.setViewportSize(size);
        await gotoApp(page, `/mentors/${mentor.slug}`);
        await expect(page.getByText(mentor.name).first()).toBeVisible();
        await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
        expect(await horizontalOverflow(page), `${lang.code}/${name} overflow`).toBeLessThanOrEqual(
          0,
        );
      }
      await expectHealthyPage(page, lang.code, `mentor page ${lang.code}`, probe.errors);
    });
  }

  test("admin queue page lists the applicant; a student is kept out of /admin", async ({
    page,
    request,
  }) => {
    const admin = await createAdmin(request, "McUiAdmin");
    const student = await createStudent(request, "McUiStudent");
    const mentor = await applyAsMentor(request, "UiApplicant");
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/mentors");
    await expect(page.getByText(mentor.name).first()).toBeVisible();

    const other = await page.context().browser()!.newContext({ baseURL: BASE_URL });
    const studentPage = await other.newPage();
    await signInWithToken(studentPage, student.token);
    await gotoApp(studentPage, "/admin/mentors");
    await expect(studentPage.getByText(mentor.name)).toHaveCount(0);
    await other.close();
  });
});
