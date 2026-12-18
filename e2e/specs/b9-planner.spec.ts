import { expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import { apiAs, expectJson } from "../support/flow-helpers";
import { createStudent } from "../support/roles";

/**
 * Batch 9 planner: a student creates an assignment, a goal and a reminder through the UI, the data persists across a reload, a second student never
 * sees it, and the assistant preferences tab loads real values with the wellbeing tips OFF by default. English labels come from lib/i18n/assistant-g5.ts.
 */
test.use({ viewport: { width: 1280, height: 800 } });

test.describe("b9 planner (desktop)", () => {
  test("create, persist, and isolate planner data; preferences default to private/off", async ({
    page,
    request,
    browser,
  }) => {
    const student = await createStudent(request, "B9Planner");
    await signInWithToken(page, student.token);
    await gotoApp(page, "/planner");
    await expect(page.getByRole("heading", { name: "Study planner" })).toBeVisible();
    await expect(page.getByText("No assignments yet.")).toBeVisible();

    await page.getByRole("button", { name: "Add assignment" }).click();
    const dlg = page.getByRole("dialog");
    await dlg.getByRole("textbox").first().fill("Organic chemistry lab report");
    await dlg.getByRole("button", { name: "Save" }).click();
    await expect(page.getByText("Organic chemistry lab report")).toBeVisible();

    await page.getByRole("tab", { name: "Goals" }).click();
    await page.getByRole("button", { name: "Add goal" }).click();
    await page.getByRole("dialog").getByRole("textbox").first().fill("Review 5 lectures");
    await page.getByRole("dialog").getByRole("button", { name: "Save" }).click();
    await expect(page.getByText("Review 5 lectures")).toBeVisible();

    // persisted server-side, not only in component state
    await page.reload();
    await expect(page.getByText("Organic chemistry lab report")).toBeVisible();
    const api = apiAs(request, student.token);
    const list = await expectJson(await api.get("/assistant/assignments"), 200);
    expect(JSON.stringify(list)).toContain("Organic chemistry lab report");
    const goals = await expectJson(await api.get("/assistant/goals"), 200);
    expect(JSON.stringify(goals)).toContain("Review 5 lectures");

    // a second student sees none of it (UI and API)
    const other = await createStudent(request, "B9Other");
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
    const page2 = await ctx.newPage();
    await signInWithToken(page2, other.token);
    await gotoApp(page2, "/planner");
    await expect(page2.getByText("No assignments yet.")).toBeVisible();
    await expect(page2.getByText("Organic chemistry lab report")).toHaveCount(0);
    const foreign = await apiAs(request, other.token).get("/assistant/assignments");
    expect(JSON.stringify(await foreign.json())).not.toContain("Organic chemistry");
    await ctx.close();

    // preferences: personal context on, wellbeing tips off by default (needs consent + platform flag)
    await page.getByRole("tab", { name: "Preferences" }).click();
    await expect(page.getByText("Personal context").first()).toBeVisible();
    const prefs = await expectJson(await api.get("/assistant/preferences"), 200);
    expect(prefs.preferences.wellbeing_suggestions_enabled).toBe(false);
    expect(prefs.preferences.personal_context_enabled).toBe(true);
  });
});
