import { adminB5Sections } from "../../frontend/src/lib/i18n/admin-b5";
import { adminContentSections } from "../../frontend/src/lib/i18n/admin-content";
import { communityB4Sections } from "../../frontend/src/lib/i18n/community-b4";
import { socialSections } from "../../frontend/src/lib/i18n/social";
import { expect, gotoApp, signInWithToken, test, uniqueSuffix } from "../support/fixtures";
import { apiAs, expectJson, type Json } from "../support/flow-helpers";
import {
  LANGS,
  VIEWPORTS,
  expectHealthyPage,
  probeErrors,
  setAccountLocale,
  setGuestLang,
} from "../support/lang";
import { createAdmin, createMentor, createStudent, phpEval } from "../support/roles";

const ADMIN_ROUTES = [
  "/admin",
  "/admin/users",
  "/admin/list",
  "/admin/mentors",
  "/admin/orders",
  "/admin/colleges",
  "/admin/majors",
  "/admin/reviews",
  "/admin/feedbacks",
  "/admin/processing",
  "/admin/chatbot",
  "/admin/community",
  "/admin/blog",
  "/admin/summaries",
];

test.describe("admin permission boundaries (EN)", () => {
  test("student, mentor and guest cannot use admin pages or APIs", async ({ page, request }) => {
    const student = await createStudent(request, "B5NegS");
    const mentor = await createMentor(request, { label: "B5NegM" });
    for (const who of [student, mentor]) {
      const api = apiAs(request, who.token);
      for (const p of ["/admin/stats", "/admin/blog", "/admin/users", "/admin/colleges"]) {
        expect((await api.get(p)).status(), `${who.role} ${p}`).toBe(403);
      }
      expect((await api.post("/admin/blog", { title: "x" })).status()).toBe(403);
    }
    for (const p of ["/admin/stats", "/admin/blog", "/admin/reviews"]) {
      expect((await apiAs(request, null).get(p)).status(), `guest ${p}`).toBe(401);
    }
    // Pages: no admin navigation or admin data is rendered for a student.
    await signInWithToken(page, student.token);
    for (const route of ["/admin", "/admin/blog", "/admin/users", "/admin/reviews"]) {
      await gotoApp(page, route);
      await expect(page.locator('a[href="/admin/users"]'), route).toHaveCount(0);
      await expect(page.locator('a[href="/admin/blog"]'), route).toHaveCount(0);
    }
  });

  test("guest sees the sign-in gate, never admin content", async ({ page }) => {
    for (const route of ["/admin/blog", "/admin", "/admin/users"]) {
      await gotoApp(page, route);
      await expect(page.getByText(/log ?in/i).first(), route).toBeVisible();
      await expect(page.locator('a[href="/admin/users"]'), route).toHaveCount(0);
      await expect(page.locator("table"), route).toHaveCount(0);
    }
  });
});

for (const lang of LANGS) {
  for (const [vpName, size] of Object.entries(VIEWPORTS)) {
    test.describe(`admin screens ${lang.code} ${vpName}`, () => {
      test.use({ viewport: size, isMobile: vpName === "mobile", hasTouch: vpName === "mobile" });

      test("all admin routes render, correct direction, no overflow", async ({
        browser,
        request,
      }) => {
        test.setTimeout(600_000);
        const groups: string[][] = [];
        for (let i = 0; i < ADMIN_ROUTES.length; i += 4) groups.push(ADMIN_ROUTES.slice(i, i + 4));
        for (const routes of groups) {
          const admin = await createAdmin(request, `B5Lang-${lang.code}`);
          await setAccountLocale(request, admin.token, lang.code);
          const context = await browser.newContext({
            viewport: size,
            isMobile: vpName === "mobile",
            hasTouch: vpName === "mobile",
          });
          const page = await context.newPage();
          const probe = probeErrors(page);
          await signInWithToken(page, admin.token);
          for (const route of routes) {
            probe.errors.length = 0;
            await gotoApp(page, route);
            await page.waitForTimeout(400);
            await expectHealthyPage(
              page,
              lang.code,
              `${lang.code}/${vpName} ${route}`,
              probe.errors,
            );
          }
          await context.close();
        }
      });

      test("public blog list and article", async ({ browser, request }) => {
        const admin = await createAdmin(request, `B5Pub-${lang.code}`);
        const adm = apiAs(request, admin.token);
        const tag = uniqueSuffix();
        const title = `B5 public ${lang.code} ${tag}`;
        const created = await expectJson(
          await adm.post("/admin/blog", {
            title,
            slug: `b5-pub-${lang.code}-${vpName}-${tag}`,
            body: "Public body text",
            status: "published",
          }),
          201,
        );
        const context = await browser.newContext({
          viewport: size,
          isMobile: vpName === "mobile",
        });
        const page = await context.newPage();
        const probe = probeErrors(page);
        await setGuestLang(page, lang.code);
        await gotoApp(page, "/blog");
        await expectHealthyPage(page, lang.code, `${lang.code}/${vpName} /blog`, probe.errors);
        await page.getByRole("link", { name: title }).click();
        await expect(page.getByTestId("blog-body")).toHaveText("Public body text");
        await expectHealthyPage(page, lang.code, `${lang.code}/${vpName} article`, probe.errors);
        await expect(page.getByText(adminB5Sections[lang.code].blogArticle.back)).toBeVisible();
        await context.close();
        await adm.del(`/admin/blog/${(created.data as Json).id}`);
      });
    });
  }
}

test.describe("community admin: ban, paging, thread load-more (EN)", () => {
  const tc = adminContentSections.en.adminCommunity;
  const tb = communityB4Sections.en.communityB4;

  test("ban the author of a reported thread from the moderation queue UI", async ({
    page,
    request,
  }) => {
    const admin = await createAdmin(request, "B5Ban");
    const author = await createStudent(request, "B5BanAuthor");
    const reporter = await createStudent(request, "B5BanReporter");
    const title = `Ban me ${uniqueSuffix()}`;
    const thread = (
      await expectJson(
        await apiAs(request, author.token).post("/forum/threads", {
          title,
          category: "qa",
          body: "spam spam",
        }),
        201,
      )
    ).thread as Json;
    const report = (await expectJson(
      await apiAs(request, reporter.token).post("/forum/reports", {
        target_type: "thread",
        target_id: thread.id,
        target_title: title,
        reason: "spam",
      }),
      201,
    )) as Json;
    const reportId = Number(report.data?.id ?? report.report?.id ?? report.id);
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/community");
    await page.getByRole("tab", { name: tc.reports }).click();
    await page.getByTestId(`report-actions-${reportId}`).click();
    await page.getByRole("menuitem", { name: tc.banAuthor }).click();
    await page.getByRole("alertdialog").getByRole("button", { name: tc.banConfirm }).click();
    await expect(page.getByText(tc.reportResolved)).toBeVisible();
    await expect
      .poll(async () => {
        const res = await apiAs(request, admin.token).get(
          `/admin/users?role=student&q=${encodeURIComponent(author.email)}`,
        );
        const rows = ((await res.json()).data ?? []) as Json[];
        const v = rows[0]?.status ?? rows[0]?.active;
        return v === "suspended" || v === false || v === "inactive";
      })
      .toBe(true);
    // The banned author's thread is gone from the public list.
    const list = JSON.stringify(
      await (
        await apiAs(request, reporter.token).get(`/forum/threads?q=${encodeURIComponent(title)}`)
      ).json(),
    );
    expect(list).not.toContain(title);
  });

  test("admin reports Previous/Next paging", async ({ page, request }) => {
    const admin = await createAdmin(request, "B5Page");
    const reporter = await createStudent(request, "B5PageRep");
    phpEval(
      `for ($i = 0; $i < 55; $i++) { App\\Models\\ForumReport::create(['user_id' => $args['u'], 'target_type' => 'thread', 'target_id' => 900000 + $i, 'target_title' => 'E2E seeded page report ' . $i, 'reason' => 'spam', 'status' => 'open']); } echo json_encode(true);`,
      { u: reporter.id },
    );
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/community");
    await page.getByRole("tab", { name: tc.reports }).click();
    const pageOf = (p: number, last: number) =>
      tb.admin.pageOf.replace("{page}", String(p)).replace("{last}", String(last));
    const indicator = page.getByText(/^Page \d+ of \d+$/);
    await expect(indicator).toBeVisible();
    const first = await indicator.innerText();
    const last = Number(first.match(/of (\d+)/)![1]);
    expect(last).toBeGreaterThanOrEqual(2);
    expect(first).toBe(pageOf(1, last));
    await expect(page.getByRole("button", { name: tb.admin.previous })).toBeDisabled();
    await page.getByRole("button", { name: tb.admin.next }).click();
    await expect(page.getByText(pageOf(2, last))).toBeVisible();
    await expect(page.getByRole("button", { name: tb.admin.previous })).toBeEnabled();
    await page.getByRole("button", { name: tb.admin.previous }).click();
    await expect(page.getByText(pageOf(1, last))).toBeVisible();
  });

  test("public thread list Load more", async ({ page, request }) => {
    const student = await createStudent(request, "B5More");
    const tag = uniqueSuffix();
    phpEval(
      `for ($i = 0; $i < 23; $i++) { App\\Models\\ForumThread::create(['user_id' => $args['u'], 'title' => 'B5more ' . $args['t'] . ' ' . $i, 'category' => 'qa', 'body' => 'Body ' . $i, 'status' => 'published']); } echo json_encode(true);`,
      { u: student.id, t: tag },
    );
    await signInWithToken(page, student.token);
    await gotoApp(page, "/community");
    const loadMore = page.getByRole("button", { name: socialSections.en.community.loadMore });
    // Wait for the debounced, FILTERED reload by its request: on a clean database the initial
    // unfiltered list can read "20 of 23" too, so the text alone is not proof the filter applied.
    const filtered = page.waitForResponse(
      (r) => r.url().includes("/forum/threads") && r.url().includes("q=B5more"),
    );
    await page.getByPlaceholder(tb.searchPlaceholder).fill(`B5more ${tag}`);
    await filtered;
    const showing = socialSections.en.community.showingOf
      .replace("{shown}", "20")
      .replace("{total}", "23");
    await expect(page.getByText(showing)).toBeVisible();
    await expect(loadMore).toBeVisible();
    const rows = page.getByText(new RegExp(`^B5more ${tag} \\d+$`));
    await expect(rows).toHaveCount(20);
    await loadMore.click();
    await expect(rows).toHaveCount(23);
    await expect(loadMore).toHaveCount(0);
  });
});
