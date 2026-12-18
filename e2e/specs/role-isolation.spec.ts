import { expect, gotoApp, signInWithToken, test } from "../support/fixtures";
import { createAdmin, createMentor, createStudent } from "../support/roles";
import { VIEWPORTS } from "../support/lang";
import { canOpen, rolesAllowedFor } from "../../frontend/src/lib/role-access";

/**
 * Each role stays in its own part of the app: no foreign menu items, no foreign routes.
 * Found on staging: a mentor who clicked "Community" landed in the student shell with the whole
 * student menu (Recordings, Summaries, My Books, ...).
 */

const STUDENT_MENU = ["Recordings", "My Books", "Study Tools", "Planner", "Google Drive", "Subscription"];
const MENTOR_MENU = ["Earnings", "Students", "Public profile"];
const ADMIN_MENU = ["Users", "Orders", "Processing", "Colleges", "Majors", "Blog"];

async function sidebarTexts(page: import("@playwright/test").Page) {
  const nav = page.locator("aside").first();
  await expect(nav).toBeVisible();
  return (await nav.innerText()).split("\n").map((t) => t.trim());
}

test.describe("role access policy (pure)", () => {
  test("every path belongs to exactly the roles it should", () => {
    expect(rolesAllowedFor("/admin/users")).toEqual(["admin"]);
    expect(rolesAllowedFor("/mentor/earnings")).toEqual(["mentor"]);
    expect(rolesAllowedFor("/mentors")).toEqual(["student"]);
    expect(rolesAllowedFor("/summaries/12")).toEqual(["student"]);
    expect(rolesAllowedFor("/community")).toEqual(["student", "mentor"]);
    expect(rolesAllowedFor("/notifications")).toEqual(["student", "mentor", "admin"]);
    expect(rolesAllowedFor("/pricing")).toBeNull();
    expect(rolesAllowedFor("/share/abc")).toBeNull();
    expect(rolesAllowedFor("/login")).toBeNull();

    expect(canOpen("mentor", "/summaries")).toBe(false);
    expect(canOpen("admin", "/dashboard")).toBe(false);
    expect(canOpen("admin", "/mentor")).toBe(false);
    expect(canOpen("student", "/mentor/earnings")).toBe(false);
    expect(canOpen("student", "/admin")).toBe(false);
    expect(canOpen("mentor", "/community")).toBe(true);
    expect(canOpen("admin", "/community")).toBe(false);
    expect(canOpen(null, "/dashboard")).toBe(false);
  });
});

test.describe("role isolation in the browser", () => {
  test.use({ viewport: VIEWPORTS.desktop });

  test("a mentor who opens Community keeps the mentor menu and cannot open learning pages", async ({
    page,
    request,
  }) => {
    // Every page load makes several API calls and the API allows 60 a minute per user, so a long run
    // of quick navigations can be throttled; the app waits out Retry-After, hence the long timeouts.
    test.setTimeout(240_000);
    const mentor = await createMentor(request, "RoleMentor");
    await signInWithToken(page, mentor.token);
    await gotoApp(page, "/mentor");

    await page.locator("aside").getByRole("link", { name: "Community", exact: true }).click();
    await expect(page).toHaveURL(/\/community$/);
    const menu = await sidebarTexts(page);
    for (const own of MENTOR_MENU) expect(menu, `mentor menu has ${own}`).toContain(own);
    for (const foreign of STUDENT_MENU) expect(menu, `no student item ${foreign}`).not.toContain(foreign);

    for (const path of ["/dashboard", "/summaries", "/planner", "/mentors", "/admin"]) {
      await page.waitForTimeout(8_000); // stay under the 60 requests/minute API limit
      await gotoApp(page, path);
      await expect(page, `${path} sends a mentor home`).toHaveURL(/\/mentor$/, { timeout: 60_000 });
    }
    // no "switch to learning" shortcut either
    await expect(page.getByRole("link", { name: /switch to learning/i })).toHaveCount(0);
  });

  test("a student never opens mentor or admin pages and sees no foreign menu", async ({
    page,
    request,
  }) => {
    test.setTimeout(240_000);
    const student = await createStudent(request, "RoleStudent");
    await signInWithToken(page, student.token);
    await gotoApp(page, "/community");
    const menu = await sidebarTexts(page);
    // "Study" is the single entry that replaced Summaries / My Books / WhatsApp (CM-B2-06)
    for (const own of ["Recordings", "Study", "Planner"]) expect(menu).toContain(own);
    for (const foreign of [...MENTOR_MENU, ...ADMIN_MENU]) expect(menu).not.toContain(foreign);

    for (const path of ["/mentor", "/mentor/earnings", "/mentor/sessions", "/admin", "/admin/users"]) {
      await page.waitForTimeout(8_000); // stay under the 60 requests/minute API limit
      await gotoApp(page, path);
      await expect(page, `${path} sends a student home`).toHaveURL(/\/dashboard$/, { timeout: 60_000 });
    }
    await expect(page.getByRole("link", { name: /switch to providing/i })).toHaveCount(0);
  });

  test("an admin never opens student or mentor pages", async ({ page, request }) => {
    test.setTimeout(240_000);
    const admin = await createAdmin(request, "RoleAdmin");
    await signInWithToken(page, admin.token);
    await gotoApp(page, "/admin");
    const menu = await sidebarTexts(page);
    for (const own of ADMIN_MENU) expect(menu).toContain(own);
    for (const foreign of [...STUDENT_MENU, ...MENTOR_MENU]) expect(menu).not.toContain(foreign);

    for (const path of ["/dashboard", "/community", "/mentor", "/mentors"]) {
      await page.waitForTimeout(8_000); // stay under the 60 requests/minute API limit
      await gotoApp(page, path);
      await expect(page, `${path} sends an admin home`).toHaveURL(/\/admin$/, { timeout: 60_000 });
    }
    // the inbox is the one page every role shares, rendered inside the admin shell
    await gotoApp(page, "/notifications");
    await expect(page).toHaveURL(/\/notifications$/);
    expect(await sidebarTexts(page)).toContain("Users");
  });

  test("the API refuses the same crossings", async ({ request }) => {
    const student = await createStudent(request, "ApiStudent");
    const mentor = await createMentor(request, "ApiMentor");
    const admin = await createAdmin(request, "ApiAdmin");
    const get = (path: string, token: string) =>
      request.get(`${process.env.E2E_API_URL ?? "http://127.0.0.1:8300/api/v1"}${path}`, {
        headers: { Authorization: `Bearer ${token}`, Accept: "application/json" },
      });

    expect((await get("/lectures", student.token)).status()).toBe(200);
    expect((await get("/lectures", mentor.token)).status()).toBe(403);
    expect((await get("/lectures", admin.token)).status()).toBe(403);
    expect((await get("/mentor/earnings", student.token)).status()).toBe(403);
    expect((await get("/mentor/earnings", admin.token)).status()).toBe(403);
    expect((await get("/admin/users", student.token)).status()).toBe(403);
    expect((await get("/admin/users", mentor.token)).status()).toBe(403);
  });
});
