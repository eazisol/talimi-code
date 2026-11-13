import { communityB4Sections } from "../../frontend/src/lib/i18n/community-b4";
import { socialSections } from "../../frontend/src/lib/i18n/social";
import { API_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  registerUser,
  shot,
  signInWithToken,
  test,
} from "../support/fixtures";
import { horizontalOverflow, LANGS, setAccountLocale } from "../support/lang";
import {
  apiPost,
  createThreadViaApi,
  registerAdmin,
  registerMentor,
} from "../support/community-b4-helpers";

/**
 * AR / HE (RTL) on a phone viewport: forum strings come from the dictionary (no English left),
 * the Mentor badge shows only for approved mentors in list, detail and replies, and a report on a
 * community group page is persisted and shows up in the admin queue after a reload.
 */
for (const { code: lang, dir } of LANGS.filter((l) => l.code !== "en")) {
  const tb = communityB4Sections[lang].communityB4;
  const submitLabel = socialSections[lang].communityThread.submitReport;

  test.describe(`community ${lang} (phone)`, () => {
    test.use({
      viewport: { width: 390, height: 844 },
      isMobile: true,
      hasTouch: true,
      locale: lang === "ar" ? "ar" : "he-IL",
    });

    test("forum strings, mentor badge and no overflow", async ({ page, request }) => {
      test.setTimeout(180_000);
      const student = await registerUser(request, `Comm-${lang}`);
      await setAccountLocale(request, student.token, lang);
      const mentor = await registerMentor(request, `Mentor-${lang}`, true);
      const pending = await registerMentor(request, `Pending-${lang}`, false);

      const suffix = Date.now().toString(36);
      const title = `Mentor thread ${suffix}`;
      const thread = await createThreadViaApi(request, mentor.token, title);
      await createThreadViaApi(request, pending.token, `Pending thread ${suffix}`);
      await apiPost(request, mentor.token, `/forum/threads/${thread.id}/replies`, {
        body: "Mentor reply",
      });
      await apiPost(request, pending.token, `/forum/threads/${thread.id}/replies`, {
        body: "Pending reply",
      });

      await signInWithToken(page, student.token);
      await gotoApp(page, "/community");
      await expect(page.locator("html")).toHaveAttribute("dir", dir);
      await expect(page.getByPlaceholder(tb.searchPlaceholder)).toBeVisible();
      await expect(page.getByRole("button", { name: tb.newDiscussion })).toBeVisible();

      // List: exactly one badge (approved mentor); the pending mentor has none.
      const pendingTitle = `Pending thread ${suffix}`;
      const mentorCard = page.locator("div.cursor-pointer").filter({ hasText: title });
      const badges = mentorCard.getByTestId("mentor-badge");
      await expect(badges).toHaveCount(1);
      await expect(
        page
          .locator("div.cursor-pointer")
          .filter({ hasText: pendingTitle })
          .getByTestId("mentor-badge"),
      ).toHaveCount(0);
      await expect(badges.first()).toHaveText(tb.mentorBadge);
      expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
      await shot(page, `community-${lang}-phone-list`);

      // Detail: thread author + approved-mentor reply carry the badge; pending reply does not.
      await page.getByText(title, { exact: true }).click();
      await expect(page.getByText("Mentor reply")).toBeVisible();
      await expect(page.getByTestId("mentor-badge")).toHaveCount(2);
      await expect(page.getByText(tb.backToForum)).toBeVisible();
      await expect(page.getByText(tb.addReply)).toBeVisible();
      await expect(page.getByRole("button", { name: tb.postReply })).toBeVisible();
      expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
      await shot(page, `community-${lang}-phone-detail`);

      // Report dialog is localised.
      await page.getByRole("button", { name: tb.report, exact: true }).first().click();
      await expect(page.getByText(tb.reportPost)).toBeVisible();
      await expect(page.getByLabel(tb.reportReasons.spam)).toBeVisible();
      await expect(page.getByRole("button", { name: tb.reportSubmit })).toBeVisible();
    });

    test("group page report persists and appears in the admin queue", async ({ page, request }) => {
      test.setTimeout(180_000);
      const student = await registerUser(request, `Group-${lang}`);
      await setAccountLocale(request, student.token, lang);
      const admin = await registerAdmin(request, `GroupAdmin-${lang}`);
      await setAccountLocale(request, admin.token, lang);

      await signInWithToken(page, student.token);
      await gotoApp(page, "/communities/biology-tau");
      await page.getByTestId("report-post-p1").click();
      await page.getByLabel(tb.reportReasons.harassment).check();
      await page.locator("#cr-note").fill(`group-report-${lang}`);
      await page.getByRole("dialog").getByRole("button", { name: submitLabel }).click();

      // Persisted server-side (not process memory).
      await expect
        .poll(async () => {
          const res = await request.get(`${API_URL}/admin/forum/reports?type=post`, {
            headers: authHeaders(admin.token),
          });
          const rows = ((await res.json()).data ?? []) as Array<{
            note: string;
            target_ref: string;
          }>;
          return rows.find((r) => r.note === `group-report-${lang}`)?.target_ref;
        })
        .toMatch(/^biology-tau:/);

      // A fresh admin browser session sees it after a hard load.
      const adminPage = await (
        await page
          .context()
          .browser()!
          .newContext({
            viewport: { width: 390, height: 844 },
            isMobile: true,
            locale: lang === "ar" ? "ar" : "he-IL",
          })
      ).newPage();
      await signInWithToken(adminPage, admin.token);
      await gotoApp(adminPage, "/admin/community");
      await expect(adminPage.getByText(`group-report-${lang}`).first()).toBeVisible();
      await expect(adminPage.getByText(/biology-tau:/).first()).toBeVisible();
      expect(await horizontalOverflow(adminPage)).toBeLessThanOrEqual(0);
      await shot(adminPage, `community-${lang}-phone-admin-queue`);
      await adminPage.reload();
      await adminPage.waitForLoadState("networkidle");
      await expect(adminPage.getByText(`group-report-${lang}`).first()).toBeVisible();
    });
  });
}

test.describe("community group report (en)", () => {
  const submitLabel = socialSections.en.communityThread.submitReport;
  test("a group-level report is stored and filterable by type", async ({ page, request }) => {
    const student = await registerUser(request, "GroupEn");
    const admin = await registerAdmin(request, "GroupEnAdmin");
    await signInWithToken(page, student.token);
    await gotoApp(page, "/communities/cs-algorithms");
    await page.getByTestId("report-group").click();
    await page.locator("#cr-note").fill("whole group report");
    await page.getByRole("dialog").getByRole("button", { name: submitLabel }).click();
    await expect
      .poll(async () => {
        const res = await request.get(`${API_URL}/admin/forum/reports?type=group`, {
          headers: authHeaders(admin.token),
        });
        return ((await res.json()).data ?? []).map((r: { target_ref: string }) => r.target_ref);
      })
      .toContain("cs-algorithms");
  });
});
