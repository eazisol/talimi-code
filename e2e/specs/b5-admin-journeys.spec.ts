import { adminB5Sections } from "../../frontend/src/lib/i18n/admin-b5";
import { adminContentSections } from "../../frontend/src/lib/i18n/admin-content";
import { adminPeopleSections } from "../../frontend/src/lib/i18n/admin-people";
import { expect, gotoApp, signInWithToken, test, uniqueSuffix } from "../support/fixtures";
import { apiAs, expectJson, futureSlot, unwrap, type Json } from "../support/flow-helpers";
import { createAdmin, createMentor, createStudent, freshToken } from "../support/roles";
import { startSessionNow } from "../support/sessions-b4-helpers";

const en = adminContentSections.en;
const b5 = adminB5Sections.en.adminB5;
const people = adminPeopleSections.en;

test.describe("admin journeys (EN, desktop)", () => {
  test("dashboard tiles match the API and the health card is real", async ({ page, request }) => {
    const admin = await createAdmin(request, "B5Dash");
    await createStudent(request, "B5DashStudent");
    const stats = (await expectJson(await apiAs(request, admin.token).get("/admin/stats"), 200))
      .data as Json;
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin");
    await expect(page.getByText(Number(stats.users_total).toLocaleString()).first()).toBeVisible();
    await expect(page.getByTestId("recordings-bytes")).toHaveText(/\d/);
    // No invented gateway / payments / storage-quota rows.
    await expect(page.getByText("AI Gateway")).toHaveCount(0);
    await expect(page.getByText("1.44 TB")).toHaveCount(0);
    await expect(page.getByText(b5.healthGemini)).toBeVisible();
    expect(stats.system.gemini_configured).toBe(false);
    await expect(page.getByText(b5.notConfigured).first()).toBeVisible();
    expect(JSON.stringify(stats)).not.toMatch(/api_key|sk-/);
  });

  test("blog: create, publish, public page, XSS inert, unpublish, delete", async ({
    page,
    request,
    browser,
  }) => {
    const admin = await createAdmin(request, "B5Blog");
    const adm = apiAs(request, admin.token);
    const tag = uniqueSuffix();
    const title = `B5 post ${tag}`;
    const slug = `b5-post-${tag}`;
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/blog");

    await page.getByRole("button", { name: en.adminBlog.newArticle }).click();
    const dlg = page.getByRole("dialog");
    await dlg.getByPlaceholder(en.adminBlog.titlePlaceholder).fill(title);
    await dlg.locator("#blog-slug").fill(slug);
    await dlg
      .getByPlaceholder(en.adminBlog.contentPlaceholder)
      .fill(
        'Line one <img src=x onerror="window.__xss=1"> <script>window.__xss=1</script>\nLine two',
      );
    await dlg.getByRole("combobox").click();
    await page.getByRole("option", { name: en.adminBlog.published, exact: true }).click();
    await dlg.getByRole("button", { name: en.adminBlog.publish }).click();
    await expect(page.getByText(en.adminBlog.saved)).toBeVisible();

    const list = (await expectJson(await adm.get("/admin/blog"), 200)).data as Json[];
    const row = list.find((p) => p.slug === slug)!;
    expect(row.status).toBe("published");
    expect(row.body).not.toContain("<");

    // Duplicate slug via UI: a validation error, not a crash.
    await page.getByRole("button", { name: en.adminBlog.newArticle }).click();
    await page.getByRole("dialog").getByPlaceholder(en.adminBlog.titlePlaceholder).fill("dup");
    await page.getByRole("dialog").locator("#blog-slug").fill(slug);
    await page.getByRole("dialog").getByRole("button", { name: en.adminBlog.save }).click();
    await expect(page.locator("[data-sonner-toast]").last()).toContainText(/slug/i);
    await page.keyboard.press("Escape");

    // Public list + detail (guest context).
    const guest = await browser.newContext({
      baseURL: new URL(page.url()).origin,
    });
    const gp = await guest.newPage();
    await gotoApp(gp, "/blog");
    await expect(gp.getByRole("link", { name: title })).toBeVisible();
    await gp.getByRole("link", { name: title }).click();
    await expect(gp).toHaveURL(new RegExp(`/blog/${slug}$`));
    await expect(gp.getByTestId("blog-body")).toContainText("Line two");
    expect(
      await gp.evaluate(() => (window as unknown as { __xss?: number }).__xss),
    ).toBeUndefined();
    expect(
      await gp.locator("[data-testid=blog-body] img, [data-testid=blog-body] script").count(),
    ).toBe(0);

    // Unpublish through the UI (edit -> draft).
    await page.reload();
    await page.waitForLoadState("networkidle");
    await page.getByRole("button", { name: "Actions" }).first().click();
    await page.getByRole("menuitem", { name: "Edit" }).click();
    const edit = page.getByRole("dialog");
    await edit.getByRole("combobox").click();
    await page.getByRole("option", { name: en.adminBlog.draft, exact: true }).click();
    await edit.getByRole("button", { name: en.adminBlog.save }).click();
    await expect(page.getByText(en.adminBlog.saved)).toBeVisible();
    await gp.reload();
    await expect(gp.getByTestId("blog-not-found")).toBeVisible();
    expect((await apiAs(request, null).get(`/blog/${slug}`)).status()).toBe(404);
    await guest.close();

    // Delete with confirmation.
    page.once("dialog", (d) => void d.accept());
    await page.getByRole("button", { name: "Actions" }).first().click();
    await page.getByRole("menuitem", { name: "Delete" }).click();
    await expect(page.getByText(en.adminBlog.deleted)).toBeVisible();
    const after = (await expectJson(await adm.get("/admin/blog"), 200)).data as Json[];
    expect(after.find((p) => p.slug === slug)).toBeUndefined();
  });

  test("users: search, admin list separation, impersonation entry point", async ({
    page,
    request,
  }) => {
    const admin = await createAdmin(request, "B5Users");
    const target = await createStudent(request, "B5Findme");
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/users");
    const search = page.getByPlaceholder(people.adminPeople.searchPlaceholder);
    await search.fill(target.email);
    await expect(page.locator("td", { hasText: target.email }).first()).toBeVisible();
    await search.fill("zz-no-such-user-zz");
    await expect(page.locator("td", { hasText: target.email })).toHaveCount(0);
    await search.fill(target.email);
    await page.getByRole("button", { name: "Actions" }).first().click();
    await expect(page.getByRole("menuitem", { name: "Log in as user" })).toBeVisible();
    await page.keyboard.press("Escape");
    await gotoApp(page, "/admin/list");
    await expect(page.locator("td", { hasText: admin.email }).first()).toBeVisible();
    await expect(page.locator("td", { hasText: target.email })).toHaveCount(0);
  });

  test("colleges and majors CRUD via the UI", async ({ page, request }) => {
    const admin = await createAdmin(request, "B5Edu");
    const adm = apiAs(request, admin.token);
    const tag = uniqueSuffix();
    const major = `B5 Major ${tag}`;
    const college = `B5 College ${tag}`;
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/majors");
    await page.getByRole("button", { name: en.adminMajors.addMajor }).click();
    await page.getByRole("dialog").getByPlaceholder(en.adminMajors.namePlaceholder).fill(major);
    await page.getByRole("dialog").getByRole("button", { name: en.adminMajors.addMajor }).click();
    await expect(page.getByText(major).first()).toBeVisible();

    await gotoApp(page, "/admin/colleges");
    await page.getByRole("button", { name: en.adminColleges.addCollege }).click();
    await page.locator("#college-name").fill(college);
    await page.getByRole("dialog").getByText(major).click();
    await page
      .getByRole("dialog")
      .getByRole("button", { name: en.adminColleges.addCollege })
      .click();
    await expect(page.getByText(college).first()).toBeVisible();
    const cols = (await expectJson(await adm.get("/admin/colleges"), 200)).data as Json[];
    const created = cols.find((c) => c.name === college)!;
    expect(created.major_ids.length).toBe(1);

    const card = () => page.locator("div.p-4", { hasText: college }).first();
    await card().getByRole("button", { name: "Actions" }).click();
    await page.getByRole("menuitem", { name: "Edit" }).click();
    await page.locator("#college-name").fill(`${college} X`);
    await page
      .getByRole("dialog")
      .getByRole("button", { name: en.adminColleges.saveChanges })
      .click();
    await expect(page.getByText(`${college} X`)).toBeVisible();

    await card().getByRole("button", { name: "Actions" }).click();
    await page.getByRole("menuitem", { name: "Delete" }).click();
    await expect(page.getByText(`${college} X`)).toHaveCount(0);
    const left = (await expectJson(await adm.get("/admin/colleges"), 200)).data as Json[];
    expect(left.find((c) => c.name.startsWith(college))).toBeUndefined();
  });

  test("reviews moderation: flag, publish, remove persist", async ({ page, request }) => {
    const admin = await createAdmin(request, "B5Rev");
    const mentor = await createMentor(request, { label: "B5RevMentor" });
    const student = await createStudent(request, "B5RevStudent");
    const s = apiAs(request, student.token);
    const m = apiAs(request, await freshToken(request, mentor));
    const slot = futureSlot(6, "12:00");
    const booked = unwrap<Json>(
      await expectJson(
        await s.post("/sessions", {
          mentor: mentor.slug,
          date: slot.date,
          time: slot.time,
          type: "chat",
          topic: "t",
        }),
        201,
      ),
    );
    await expectJson(await m.post(`/sessions/${booked.id}`, { action: "accept" }), 200);
    startSessionNow(booked.id);
    await expectJson(await m.post(`/sessions/${booked.id}`, { action: "complete" }), 200);
    const text = `Great mentor ${uniqueSuffix()}`;
    await expectJson(
      await s.post(`/sessions/${booked.id}/review`, { rating: 4, comment: text }),
      201,
    );

    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/reviews");
    await page.getByPlaceholder(en.adminReviews.searchPlaceholder).fill(text);
    const card = page.locator("div.p-4", { hasText: text }).first();
    await expect(card).toBeVisible();
    const adm = apiAs(request, admin.token);
    const statusOf = async () =>
      (
        (await expectJson(await adm.get(`/admin/reviews?q=${encodeURIComponent(text)}`), 200))
          .data as Json[]
      )[0]?.status;
    await card.getByRole("button", { name: en.adminReviews.flag }).click();
    await expect.poll(statusOf).toBe("Flagged");
    await card.getByRole("button", { name: en.adminReviews.publish }).click();
    await expect.poll(statusOf).toBe("Published");
    await card.getByRole("button", { name: en.adminReviews.remove }).click();
    await expect.poll(statusOf).toBeUndefined();
  });

  test("support report triage: review dialog sets status and note", async ({ page, request }) => {
    const admin = await createAdmin(request, "B5Sup");
    const student = await createStudent(request, "B5SupStudent");
    const desc = `Upload button does nothing ${uniqueSuffix()}`;
    await expectJson(
      await apiAs(request, student.token).post("/support/reports", {
        description: desc,
        page: "/record",
      }),
      201,
    );
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/feedbacks");
    await page.getByRole("tab", { name: en.adminFeedbacks.problemReports }).click();
    await page.getByPlaceholder(en.supportReports.searchPlaceholder).fill(desc);
    await page.getByRole("button", { name: en.supportReports.review }).first().click();
    const dlg = page.getByRole("dialog");
    await dlg.getByRole("combobox").click();
    await page.getByRole("option", { name: en.supportReports.resolved, exact: true }).click();
    await dlg.locator("#report-note").fill("Fixed in next release");
    await dlg.getByRole("button", { name: en.supportReports.save }).click();
    await expect(page.getByText(en.supportReports.updated)).toBeVisible();
    const rows = (
      await expectJson(await apiAs(request, admin.token).get("/admin/support-reports"), 200)
    ).data as Json[];
    const row = rows.find((r) => r.description === desc)!;
    expect(row.status).toBe("resolved");
    expect(row.admin_note).toBe("Fixed in next release");
    expect((await apiAs(request, student.token).get("/admin/support-reports")).status()).toBe(403);
  });

  test("student verification queue: approve and reject", async ({ page, request }) => {
    const admin = await createAdmin(request, "B5Ver");
    const a = await createStudent(request, "B5VerA");
    const b = await createStudent(request, "B5VerB");
    const png = Buffer.from(
      "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==",
      "base64",
    );
    for (const u of [a, b]) {
      await expectJson(
        await apiAs(request, u.token).multipart("/student/verification", {
          proof: { name: "proof.png", mimeType: "image/png", buffer: png },
        }),
        [200, 201],
      );
    }
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/users");
    const tv = people.studentVerification;
    const rowA = page.locator(
      `xpath=//p[contains(.,"${a.email}")]/ancestor::div[contains(@class,"rounded-xl")][1]`,
    );
    await rowA.getByRole("button", { name: tv.approve }).click();
    await expect(page.getByText(tv.approvedToast.replace("{name}", a.name))).toBeVisible();
    const rowB = page.locator(
      `xpath=//p[contains(.,"${b.email}")]/ancestor::div[contains(@class,"rounded-xl")][1]`,
    );
    await rowB.getByRole("button", { name: tv.reject }).click();
    await expect(page.getByText(tv.rejectedToast.replace("{name}", b.name))).toBeVisible();
    const sa = await expectJson(await apiAs(request, a.token).get("/student/verification"), 200);
    const sb = await expectJson(await apiAs(request, b.token).get("/student/verification"), 200);
    expect(JSON.stringify(sa)).toContain("approved");
    expect(JSON.stringify(sb)).toContain("rejected");
    expect((await apiAs(request, a.token).get("/admin/student-verifications")).status()).toBe(403);
  });

  test("processing page reflects the queue health API", async ({ page, request }) => {
    const admin = await createAdmin(request, "B5Proc");
    const body = await expectJson(
      await apiAs(request, admin.token).get("/admin/lectures/unprocessed"),
      200,
    );
    const queue = (body.queue ?? body.data?.queue) as Json | undefined;
    expect(queue).toBeTruthy();
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/processing");
    await expect(page.getByText(String(queue!.message))).toBeVisible();
  });
});
