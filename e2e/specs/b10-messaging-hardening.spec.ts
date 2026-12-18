// e2e-phase: base
import { API_URL } from "../support/env";
import { authHeaders, expect, test } from "../support/fixtures";
import { createMentor, createStudent } from "../support/roles";
import { closeOpenedContexts, openAs } from "../support/b5-mentor-helpers";

/** Batch 10 (Agent 2): double-send guard, initial list failure + Retry, input limit, numeric directory search. */
test.afterEach(() => closeOpenedContexts());

async function seed(request: import("@playwright/test").APIRequestContext) {
  const mentor = await createMentor(request, { label: "HardenMentor" });
  const student = await createStudent(request, "HardenStudent");
  const start = await request.post(`${API_URL}/conversations`, {
    headers: authHeaders(student.token),
    data: { mentor: mentor.slug, body: "Hello there" },
  });
  expect(start.status(), await start.text()).toBe(201);
  return { mentor, student };
}

test("fast double Enter posts the message once; input is capped at 5000", async ({ browser, request }) => {
  const { mentor, student } = await seed(request);
  const page = await openAs(browser, student, { lang: "en", viewport: { width: 1280, height: 800 }, request });
  let posts = 0;
  await page.route("**/conversations/*/messages", async (route) => {
    if (route.request().method() === "POST") {
      posts += 1;
      await new Promise((r) => setTimeout(r, 400));
    }
    await route.continue();
  });
  await page.goto("/messages");
  await page.getByText(mentor.name).first().click();
  const box = page.locator("main input").last();
  await expect(box).toHaveAttribute("maxlength", "5000");
  await box.fill("double-enter-once");
  await box.press("Enter");
  await box.press("Enter");
  await page.keyboard.press("Enter");
  await expect(page.locator("p.whitespace-pre-wrap", { hasText: "double-enter-once" })).toHaveCount(1);
  await page.waitForTimeout(800);
  expect(posts).toBe(1);
});

test("initial conversation-list failure shows Retry and recovers", async ({ browser, request }) => {
  const { student } = await seed(request);
  const page = await openAs(browser, student, { lang: "en", viewport: { width: 1280, height: 800 }, request });
  let fail = true;
  await page.route(/\/conversations(\?.*)?$/, async (route) => {
    if (fail && route.request().method() === "GET") return route.fulfill({ status: 500, json: { message: "boom" } });
    return route.continue();
  });
  await page.goto("/messages");
  const retry = page.getByRole("button", { name: "Try again" });
  await expect(retry).toBeVisible();
  fail = false;
  await retry.click();
  await expect(page.getByText("HardenMentor").first()).toBeVisible();
});

test("numeric directory search /mentors?q=2024 does not crash", async ({ browser, request }) => {
  const student = await createStudent(request, "NumSearch");
  const page = await openAs(browser, student, { lang: "en", viewport: { width: 1280, height: 800 }, request });
  const errors: string[] = [];
  page.on("pageerror", (e) => errors.push(e.message));
  await page.goto("/mentors?q=2024");
  await expect(page.locator("main")).toBeVisible();
  await expect(page.getByText(/something went wrong|unexpected error/i)).toHaveCount(0);
  expect(errors).toEqual([]);
});
