import { API_URL, BASE_URL } from "../support/env";
import { expect, gotoApp, signInWithToken, test, uniqueSuffix } from "../support/fixtures";
import { apiAs, expectJson, type Json } from "../support/flow-helpers";
import {
  LANGS,
  VIEWPORTS,
  expectHealthyPage,
  horizontalOverflow,
  probeErrors,
  setAccountLocale,
} from "../support/lang";
import { createAdmin, createStudent } from "../support/roles";

/**
 * Flow f: Forum post -> report by another user -> admin moderation (remove / dismiss / ban)
 * -> state persisted after reload.
 */

async function postThread(api: ReturnType<typeof apiAs>, title: string) {
  const body = await expectJson(
    await api.post("/forum/threads", { title, category: "qa", body: `Body for ${title}` }),
    201,
  );
  return Number(body.thread.id);
}

async function threadTitles(api: ReturnType<typeof apiAs>, q: string) {
  const body = await expectJson(
    await api.get(`/forum/threads?q=${encodeURIComponent(q)}&per_page=50`),
    200,
  );
  return JSON.stringify(body);
}

test.describe("forum post -> report -> moderation", () => {
  test("hide: reported thread disappears for everyone and stays gone", async ({ request }) => {
    const author = await createStudent(request, "FmAuthor");
    const reporter = await createStudent(request, "FmReporter");
    const bystander = await createStudent(request, "FmBystander");
    const admin = await createAdmin(request, "FmAdmin");
    const [a, r, b, adm] = [author, reporter, bystander, admin].map((u) => apiAs(request, u.token));
    const title = `Moderate me ${uniqueSuffix()}`;
    const threadId = await postThread(a, title);

    expect(await threadTitles(b, title)).toContain(title);

    // Report validation, then a real report.
    expect(
      (
        await r.post("/forum/reports", {
          target_type: "thread",
          target_id: threadId,
          reason: "not-a-reason",
        })
      ).status(),
    ).toBe(422);
    expect(
      (
        await r.post("/forum/reports", { target_type: "user", target_id: threadId, reason: "spam" })
      ).status(),
    ).toBe(422);
    expect(
      (
        await apiAs(request, null).post("/forum/reports", {
          target_type: "thread",
          target_id: threadId,
          reason: "spam",
        })
      ).status(),
    ).toBe(401);
    const report = await expectJson(
      await r.post("/forum/reports", {
        target_type: "thread",
        target_id: threadId,
        target_title: title,
        reason: "spam",
        note: "looks like spam",
      }),
      201,
    );
    const reportId = Number(report.report.id);

    // Only the admin sees the queue; it carries the reporter and the target.
    expect((await r.get("/admin/forum/reports")).status()).toBe(403);
    expect(
      (
        await a.put(`/admin/forum/reports/${reportId}`, { status: "reviewed", action: "hide" })
      ).status(),
    ).toBe(403);
    const queue = await expectJson(await adm.get("/admin/forum/reports?status=open"), 200);
    const row = (queue.data as Json[]).find((x) => Number(x.id) === reportId);
    expect(row, "report in the admin queue").toBeTruthy();
    expect(row!.reported_by).toBe(reporter.name);
    expect(Number(row!.target_id)).toBe(threadId);

    // Admin removes the thread.
    expect((await adm.put(`/admin/forum/reports/${reportId}`, { status: "bogus" })).status()).toBe(
      422,
    );
    const done = await expectJson(
      await adm.put(`/admin/forum/reports/${reportId}`, { status: "reviewed", action: "hide" }),
      200,
    );
    expect(done.data.status).toBe("reviewed");

    // Persisted: a fresh read for every user, and the report keeps its outcome.
    for (const who of [a, r, b]) {
      expect(await threadTitles(who, title), "hidden thread is not listed").not.toContain(title);
      expect((await who.get(`/forum/threads/${threadId}`)).status()).toBe(404);
    }
    const reviewed = await expectJson(await adm.get("/admin/forum/reports?status=reviewed"), 200);
    expect((reviewed.data as Json[]).find((x) => Number(x.id) === reportId)?.action).not.toBe(
      "none",
    );
    const open = await expectJson(await adm.get("/admin/forum/reports?status=open"), 200);
    expect((open.data as Json[]).map((x) => Number(x.id))).not.toContain(reportId);
    // Replying to a hidden thread is impossible.
    expect(
      (await b.post(`/forum/threads/${threadId}/replies`, { body: "late reply" })).status(),
    ).toBe(404);
  });

  test("dismiss keeps content; reply removal keeps the thread; ban suspends the author", async ({
    request,
  }) => {
    const author = await createStudent(request, "FmDAuthor");
    const reporter = await createStudent(request, "FmDReporter");
    const adminUser = await createAdmin(request, "FmDAdmin");
    const [a, r, adm] = [author, reporter, adminUser].map((u) => apiAs(request, u.token));
    const title = `Dismiss me ${uniqueSuffix()}`;
    const threadId = await postThread(a, title);
    const replyBody = await expectJson(
      await r.post(`/forum/threads/${threadId}/replies`, { body: "a questionable reply" }),
      201,
    );
    const replyId = Number(replyBody.reply.id);

    // Dismiss.
    const rep1 = Number(
      (
        await expectJson(
          await r.post("/forum/reports", {
            target_type: "thread",
            target_id: threadId,
            reason: "other",
          }),
          201,
        )
      ).report.id,
    );
    await expectJson(await adm.put(`/admin/forum/reports/${rep1}`, { status: "dismissed" }), 200);
    expect(await threadTitles(r, title)).toContain(title);
    const dismissed = await expectJson(await adm.get("/admin/forum/reports?status=dismissed"), 200);
    expect((dismissed.data as Json[]).map((x) => Number(x.id))).toContain(rep1);

    // Remove only the reply.
    const rep2 = Number(
      (
        await expectJson(
          await a.post("/forum/reports", {
            target_type: "reply",
            target_id: replyId,
            reason: "harassment",
          }),
          201,
        )
      ).report.id,
    );
    await expectJson(
      await adm.put(`/admin/forum/reports/${rep2}`, { status: "reviewed", action: "delete" }),
      200,
    );
    const thread = await expectJson(await a.get(`/forum/threads/${threadId}`), 200);
    expect(JSON.stringify(thread)).toContain(title);
    expect(JSON.stringify(thread)).not.toContain("a questionable reply");

    // Ban from a report: the reporter's reply author is suspended and can no longer sign in.
    const rep3 = Number(
      (
        await expectJson(
          await a.post("/forum/reports", {
            target_type: "thread",
            target_id: threadId,
            reason: "hate",
          }),
          201,
        )
      ).report.id,
    );
    await expectJson(
      await adm.put(`/admin/forum/reports/${rep3}`, { status: "reviewed", action: "ban" }),
      200,
    );
    const login = await request.post(`${API_URL}/auth/login`, {
      headers: { Accept: "application/json" },
      data: { email: author.email, password: author.password },
    });
    expect(login.status()).toBe(403);
    expect((await login.json()).code).toBe("ACCOUNT_SUSPENDED");
  });

  test("an administrator can never be banned from a report", async ({ request }) => {
    const adminAuthor = await createAdmin(request, "FmAdminAuthor");
    const reporter = await createStudent(request, "FmAReporter");
    const adm = apiAs(request, adminAuthor.token);
    const threadId = await postThread(adm, `Admin post ${uniqueSuffix()}`);
    const rep = Number(
      (
        await expectJson(
          await apiAs(request, reporter.token).post("/forum/reports", {
            target_type: "thread",
            target_id: threadId,
            reason: "spam",
          }),
          201,
        )
      ).report.id,
    );
    expect(
      (
        await adm.put(`/admin/forum/reports/${rep}`, { status: "reviewed", action: "ban" })
      ).status(),
    ).toBe(422);
  });

  test("reporting content that does not exist is rejected", async ({ request }) => {
    // Fixed in batch 4: report targets must exist and be published (404 otherwise).
    const reporter = await createStudent(request, "FmGhost");
    const res = await apiAs(request, reporter.token).post("/forum/reports", {
      target_type: "thread",
      target_id: 98765432,
      reason: "spam",
    });
    // Confirmed product gap if this is 201: orphan reports clutter the admin queue.
    expect([404, 422], `ghost report accepted with ${res.status()}`).toContain(res.status());
  });
});

test.describe("community + admin UI", () => {
  for (const lang of LANGS) {
    test(`${lang.code}: thread visible, removed thread gone after reload (desktop + phone)`, async ({
      page,
      request,
      browser,
    }) => {
      const author = await createStudent(request, `FmUi-${lang.code}`);
      const viewer = await createStudent(request, `FmUiViewer-${lang.code}`);
      const adminUser = await createAdmin(request, `FmUiAdmin-${lang.code}`);
      await setAccountLocale(request, viewer.token, lang.code);
      const title = `UI thread ${lang.code} ${uniqueSuffix()}`;
      const threadId = await postThread(apiAs(request, author.token), title);
      const probe = probeErrors(page);

      await signInWithToken(page, viewer.token);
      for (const [name, size] of Object.entries(VIEWPORTS)) {
        await page.setViewportSize(size);
        await gotoApp(page, "/community");
        await expect(page.getByText(title).first()).toBeVisible();
        await expect(page.locator("html")).toHaveAttribute("dir", lang.dir);
        expect(await horizontalOverflow(page), `${lang.code}/${name} overflow`).toBeLessThanOrEqual(
          0,
        );
      }

      // Admin removes it through a report (separate browser context = independent session).
      const reportId = Number(
        (
          await expectJson(
            await apiAs(request, viewer.token).post("/forum/reports", {
              target_type: "thread",
              target_id: threadId,
              target_title: title,
              reason: "spam",
            }),
            201,
          )
        ).report.id,
      );
      const ctx = await browser.newContext({ baseURL: BASE_URL, viewport: VIEWPORTS.desktop });
      const adminPage = await ctx.newPage();
      await signInWithToken(adminPage, adminUser.token);
      await gotoApp(adminPage, "/admin/community");
      await expect(adminPage.getByText(title).first()).toBeVisible();
      await expectJson(
        await apiAs(request, adminUser.token).put(`/admin/forum/reports/${reportId}`, {
          status: "reviewed",
          action: "hide",
        }),
        200,
      );
      await ctx.close();

      await page.reload();
      await page.waitForLoadState("networkidle");
      await expect(page.getByText(title)).toHaveCount(0);
      await expectHealthyPage(page, lang.code, `community ${lang.code}`, probe.errors);
    });
  }
});
