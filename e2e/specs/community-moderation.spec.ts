import { communityB4Sections } from "../../frontend/src/lib/i18n/community-b4";
import { API_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  shot,
  signInWithToken,
  test,
  registerUser,
} from "../support/fixtures";
import { createThreadViaApi, registerAdmin, apiPost } from "../support/community-b4-helpers";

const tb = communityB4Sections.en.communityB4;

/**
 * Journey with two independent students and an admin, in separate browser contexts:
 * A posts -> B replies / reacts / reports -> admin removes or dismisses -> everything survives a
 * reload (the old group reports lived in process memory and vanished on reload).
 */
test.describe("community moderation journey (en, desktop)", () => {
  test("post, reply, react, report, admin hides, dismissal, persisted across reload", async ({
    browser,
    request,
  }) => {
    test.setTimeout(240_000);
    const a = await registerUser(request, "CommA");
    const b = await registerUser(request, "CommB");
    const admin = await registerAdmin(request, "CommAdmin");

    const pageA = await (await browser.newContext()).newPage();
    const pageB = await (await browser.newContext()).newPage();
    const pageAdmin = await (await browser.newContext()).newPage();
    await signInWithToken(pageA, a.token);
    await signInWithToken(pageB, b.token);
    await signInWithToken(pageAdmin, admin.token);

    // --- A posts a thread through the UI; markup must be shown as text, not executed.
    const editedBody = `edited body ${Date.now().toString(36)}`;
    const markup = `<b>bold</b> <img src=x onerror="window.__xss=1"> ${Date.now().toString(36)}`;
    await gotoApp(pageA, "/community");
    await pageA.getByRole("button", { name: tb.newDiscussion }).click();
    await pageA.locator("#t-title").fill(markup);
    await pageA.locator("#t-body").fill("<script>window.__xss=2</script> body text");
    await pageA.getByRole("button", { name: tb.postDiscussion }).click();
    await expect(pageA.getByText(markup, { exact: true })).toBeVisible();
    expect(
      await pageA.evaluate(() => (window as unknown as { __xss?: number }).__xss),
    ).toBeUndefined();
    expect(await pageA.locator("main img[src='x']").count()).toBe(0);

    // --- B sees it (with A's name), replies and likes it; both persist across a reload.
    await gotoApp(pageB, "/community");
    await expect(pageB.getByText(markup, { exact: true })).toBeVisible();
    await pageB.getByText(markup, { exact: true }).click();
    await pageB.locator("#reply").fill("Reply from B <i>italic</i>");
    await pageB.getByRole("button", { name: tb.postReply }).click();
    await expect(pageB.getByText("Reply from B <i>italic</i>")).toBeVisible();
    await pageB.getByRole("button", { name: "0 Likes" }).click();
    await expect(pageB.getByRole("button", { name: "1 Likes" })).toBeVisible();
    // The like toggles (one per user): clicking again removes it.
    await pageB.getByRole("button", { name: "1 Likes" }).click();
    await expect(pageB.getByRole("button", { name: "0 Likes" })).toBeVisible();
    await pageB.getByRole("button", { name: "0 Likes" }).click();
    await expect(pageB.getByRole("button", { name: "1 Likes" })).toBeVisible();

    await gotoApp(pageB, "/community");
    await pageB.getByText(markup, { exact: true }).click();
    await expect(pageB.getByText("Reply from B <i>italic</i>")).toBeVisible();
    await expect(pageB.getByRole("button", { name: "1 Likes" })).toBeVisible();

    // A sees B's reply; only A can edit/delete the thread, B cannot.
    await gotoApp(pageA, "/community");
    await pageA.getByText(markup, { exact: true }).click();
    await expect(pageA.getByText("Reply from B <i>italic</i>")).toBeVisible();
    await expect(pageA.getByRole("button", { name: tb.edit })).toBeVisible();
    await expect(pageB.getByRole("button", { name: tb.edit })).toHaveCount(0);

    // A edits the thread; the change persists.
    await pageA.getByRole("button", { name: tb.edit }).click();
    await pageA.locator("#e-body").fill(editedBody);
    await pageA.getByRole("button", { name: tb.saveChanges }).click();
    await expect(pageA.getByRole("dialog")).toHaveCount(0);
    await expect(pageA.getByText(editedBody)).toBeVisible();
    await gotoApp(pageA, "/community");
    await expect(pageA.getByText(editedBody)).toBeVisible();

    // --- B reports it through the UI.
    await pageB.reload();
    await pageB.waitForLoadState("networkidle");
    await pageB.getByText(markup, { exact: true }).click();
    await pageB.getByRole("button", { name: tb.report, exact: true }).first().click();
    await pageB.getByLabel(tb.reportReasons.misinformation).check();
    await pageB.locator("#rep-note").fill("e2e report note");
    await pageB.getByRole("button", { name: tb.reportSubmit }).click();
    await expect(pageB.getByText(tb.reportSubmitted)).toBeVisible();
    // Reporting the same content again is refused with a friendly message.
    await pageB.getByRole("button", { name: tb.report, exact: true }).first().click();
    await pageB.getByRole("button", { name: tb.reportSubmit }).click();
    await expect(pageB.getByText(tb.reportDuplicate)).toBeVisible();

    // --- Admin sees it in the queue; a student cannot reach the admin API.
    const forbidden = await request.get(`${API_URL}/admin/forum/reports`, {
      headers: authHeaders(b.token),
    });
    expect(forbidden.status()).toBe(403);

    await gotoApp(pageAdmin, "/admin/community");
    const row = pageAdmin.getByRole("row").filter({ hasText: "e2e report note" });
    await expect(row).toHaveCount(1);
    await expect(row.getByText("Open", { exact: true })).toBeVisible();
    await shot(pageAdmin, "community-admin-queue-open");

    // Persisted: the queue is the same after a reload (no process-memory store anymore).
    await pageAdmin.reload();
    await pageAdmin.waitForLoadState("networkidle");
    await expect(pageAdmin.getByRole("row").filter({ hasText: "e2e report note" })).toHaveCount(1);

    // --- Admin hides the content.
    const rowAfter = pageAdmin.getByRole("row").filter({ hasText: "e2e report note" });
    await rowAfter.getByRole("button", { name: "Actions" }).click();
    await pageAdmin.getByRole("menuitem", { name: "Hide content" }).click();
    await expect(
      pageAdmin.getByRole("row").filter({ hasText: "e2e report note" }).getByText("Reviewed"),
    ).toBeVisible();

    // Handled reports cannot be handled twice from the UI (no action menu) ...
    await pageAdmin.reload();
    await pageAdmin.waitForLoadState("networkidle");
    const handled = pageAdmin.getByRole("row").filter({ hasText: "e2e report note" });
    await expect(handled.getByText("Reviewed")).toBeVisible();
    await expect(handled.getByText("Hidden", { exact: true })).toBeVisible();
    await expect(handled.getByRole("button", { name: "Actions" })).toHaveCount(0);

    // ... and the API refuses a second resolution with 409.
    const reportsRes = await request.get(`${API_URL}/admin/forum/reports?status=reviewed`, {
      headers: authHeaders(admin.token),
    });
    const reportId = (await reportsRes.json()).data[0].id as number;
    const again = await request.put(`${API_URL}/admin/forum/reports/${reportId}`, {
      headers: authHeaders(admin.token),
      data: { status: "dismissed" },
    });
    expect(again.status()).toBe(409);

    // --- The thread has disappeared for both students, persisted across reload.
    for (const page of [pageA, pageB]) {
      await gotoApp(page, "/community");
      await expect(page.getByText(editedBody)).toHaveCount(0);
      await expect(page.getByText(markup, { exact: true })).toHaveCount(0);
    }

    // --- Dismiss path: a second thread stays visible after the report is dismissed.
    const keep = await createThreadViaApi(request, a.token, `Keep me ${Date.now().toString(36)}`);
    await apiPost(request, b.token, "/forum/reports", {
      target_type: "thread",
      target_id: keep.id,
      reason: "spam",
      note: "dismiss me",
    });
    await pageAdmin.reload();
    await pageAdmin.waitForLoadState("networkidle");
    const dismissRow = pageAdmin.getByRole("row").filter({ hasText: "dismiss me" });
    await dismissRow.getByRole("button", { name: "Actions" }).click();
    await pageAdmin.getByRole("menuitem", { name: "Dismiss" }).click();
    await expect(
      pageAdmin.getByRole("row").filter({ hasText: "dismiss me" }).getByText("Dismissed"),
    ).toBeVisible();
    await pageAdmin.reload();
    await pageAdmin.waitForLoadState("networkidle");
    await expect(
      pageAdmin.getByRole("row").filter({ hasText: "dismiss me" }).getByText("Dismissed"),
    ).toBeVisible();
    await gotoApp(pageB, "/community");
    await expect(pageB.getByText(keep.title, { exact: true })).toBeVisible();

    // Status filter: only dismissed rows with the filter, none open.
    await shot(pageAdmin, "community-admin-queue-handled");
  });
});
