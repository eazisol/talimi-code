import { loadAppDict, type AppDictAny } from "../support/app-dict";
import { createThreadViaApi } from "../support/community-b4-helpers";
import { expect, gotoApp, signInWithToken, test, uniqueSuffix } from "../support/fixtures";
import { apiAs, expectJson, futureSlot, unwrap, type Json } from "../support/flow-helpers";
import { setAccountLocale } from "../support/lang";
import { createAdmin, createMentor, createStudent, freshToken, phpEval } from "../support/roles";
import { startSessionNow } from "../support/sessions-b4-helpers";

/**
 * Batch 7: nothing in the UI may present invented data or a control that does nothing.
 *  - the seeded /communities/<group> pages and the /feedback sample page are gone (404);
 *  - the student profile no longer shows the hardcoded "4.9 · 23 sessions taught" card or a dead switch;
 *  - the admin reviews action menu has no "View"/"Edit" items that silently published a review;
 *  - a forum-thread hit in the global search opens the real /community page on that thread;
 *  - the global search icon sits on the start side (right in Arabic).
 */
let dict: Record<"en" | "ar" | "he", AppDictAny>;
test.beforeAll(async () => {
  dict = await loadAppDict();
});

test.use({ viewport: { width: 1280, height: 800 } });

test.describe("b7 no fake UI (desktop)", () => {
  test("removed fake routes render the real not-found page, not seeded content", async ({
    page,
    request,
  }) => {
    const student = await createStudent(request, "B7Gone");
    await signInWithToken(page, student.token);
    for (const route of ["/communities/cs-algorithms", "/communities/biology-tau", "/feedback"]) {
      await gotoApp(page, route);
      await expect(page.getByText(dict.en.errorPages.notFoundTitle).first(), route).toBeVisible();
      const text = await page.locator("body").innerText();
      for (const fake of [
        "Reem A.",
        "Dr. Sarah Lin",
        "CS Algorithms Circle",
        "Biology @ Tel Aviv University",
        "Pre-Med Support",
      ]) {
        expect(text, `${route} must not show "${fake}"`).not.toContain(fake);
      }
    }

    // The sitemap no longer lists them either.
    await gotoApp(page, "/flow");
    await expect(page.locator('a[href^="/communities"]')).toHaveCount(0);
    await expect(page.locator('a[href="/feedback"]')).toHaveCount(0);
  });

  test("student profile shows no invented provider stats, dead switch or inaccessible link", async ({
    page,
    request,
  }) => {
    const student = await createStudent(request, "B7Profile");
    // Level 3 is the only level that renders the "provider mode" card.
    phpEval(`App\\Models\\User::whereKey($args['id'])->update(['level' => 3]); echo json_encode(true);`, {
      id: student.id,
    });
    await signInWithToken(page, student.token);
    await gotoApp(page, "/profile");

    await expect(page.getByRole("heading", { name: dict.en.profile.providerMode })).toBeVisible();
    const text = await page.locator("main").innerText();
    // Former fake card showed "4.9 · 23 sessions taught" and an Available/Paused switch.
    expect(text).not.toContain("4.9 ·");
    expect(text).not.toContain(
      dict.en.profile.sessionsTaught.replace("{count}", "23").trim(),
    );
    await expect(page.getByRole("switch")).toHaveCount(0);
    await expect(page.locator('a[href="/mentor"]')).toHaveCount(0);
    await expect(page.getByText(dict.en.profile.openProviderDashboard)).toHaveCount(0);
  });

  test("admin reviews: no View/Edit actions, and opening the menu never changes a status", async ({
    page,
    request,
  }) => {
    const admin = await createAdmin(request, "B7Rev");
    const mentor = await createMentor(request, { label: "B7RevMentor" });
    const student = await createStudent(request, "B7RevStudent");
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
    const text = `B7 review ${uniqueSuffix()}`;
    await expectJson(
      await s.post(`/sessions/${booked.id}/review`, { rating: 4, comment: text }),
      201,
    );

    const adm = apiAs(request, admin.token);
    const statusOf = async () =>
      (
        (await expectJson(await adm.get(`/admin/reviews?q=${encodeURIComponent(text)}`), 200))
          .data as Json[]
      )[0]?.status;

    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin/reviews");
    await page.getByPlaceholder(dict.en.adminReviews.searchPlaceholder).fill(text);
    const card = page.locator("div.p-4", { hasText: text }).first();
    await expect(card).toBeVisible();

    // Put it in a known non-published state through the real moderation action.
    await card.getByRole("button", { name: dict.en.adminReviews.flag }).click();
    await expect.poll(statusOf).toBe("Flagged");

    await card.getByRole("button", { name: dict.en.adminActions.actions }).click();
    const items = page.getByRole("menuitem");
    await expect(items.filter({ hasText: dict.en.adminActions.archive })).toHaveCount(1);
    await expect(items.filter({ hasText: dict.en.adminActions.delete })).toHaveCount(1);
    await expect(items.filter({ hasText: dict.en.adminActions.view })).toHaveCount(0);
    await expect(items.filter({ hasText: dict.en.adminActions.edit })).toHaveCount(0);
    await page.keyboard.press("Escape");
    // Nothing changed behind the user's back.
    expect(await statusOf()).toBe("Flagged");
  });

  test("global search: a forum-thread hit opens the real community page on that thread", async ({
    page,
    request,
  }) => {
    const student = await createStudent(request, "B7Search");
    const tag = uniqueSuffix();
    const title = `Zebra${tag} study tips`;
    const thread = await createThreadViaApi(request, student.token, title);

    await signInWithToken(page, student.token);
    await gotoApp(page, "/dashboard");
    const input = page.getByRole("combobox").first();
    await input.fill(`Zebra${tag}`);
    const hit = page.getByRole("option").filter({ hasText: title });
    await expect(hit).toBeVisible();
    await hit.click();

    await expect(page).toHaveURL(new RegExp(`/community\\?thread=${thread.id}$`));
    // The real forum thread detail, not a seeded group page.
    await expect(page.getByRole("heading", { name: title })).toBeVisible();
    await expect(page.getByText(dict.en.errorPages.notFoundTitle)).toHaveCount(0);
  });

  test("global search icon sits on the start side: left in English, right in Arabic", async ({
    page,
    request,
  }) => {
    const student = await createStudent(request, "B7Rtl");
    await setAccountLocale(request, student.token, "ar");
    await signInWithToken(page, student.token);
    await gotoApp(page, "/dashboard");
    await expect(page.locator("html")).toHaveAttribute("dir", "rtl");

    // Icon and input share a `relative` parent; compare centres inside that box.
    const iconSide = async () =>
      page.locator("header .relative").filter({ has: page.getByRole("combobox") }).first().evaluate((root) => {
        const input = root.querySelector('input[role="combobox"]') as HTMLElement | null;
        const icon = root.querySelector("svg") as SVGElement | null;
        if (!input || !icon) throw new Error("search input/icon missing");
        const ib = input.getBoundingClientRect();
        const sb = icon.getBoundingClientRect();
        return sb.left + sb.width / 2 > ib.left + ib.width / 2 ? "right" : "left";
      });
    await expect.poll(iconSide).toBe("right");

    await setAccountLocale(request, student.token, "en");
    await gotoApp(page, "/dashboard");
    await expect(page.locator("html")).toHaveAttribute("dir", "ltr");
    await expect.poll(iconSide).toBe("left");
  });
});
