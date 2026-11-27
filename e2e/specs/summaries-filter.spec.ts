import type { Page } from "@playwright/test";
import {
  createCourseViaApi,
  expect,
  gotoApp,
  registerUser,
  shot,
  signInWithToken,
  test,
  uniqueSuffix,
} from "../support/fixtures";

/** Marks the current document; if a full reload happens the marker is gone. */
async function markDocument(page: Page) {
  await page.evaluate(() => {
    (window as unknown as { __e2eNoReload?: boolean }).__e2eNoReload = true;
  });
}

async function expectSameDocument(page: Page) {
  const marker = await page.evaluate(
    () => (window as unknown as { __e2eNoReload?: boolean }).__e2eNoReload === true,
  );
  expect(marker, "navigation stayed in the SPA (no full page reload)").toBe(true);
}

function navLink(page: Page, label: string) {
  // Desktop sidebar (the mobile sheet uses the same labels).
  return page.locator("aside").first().getByRole("link", { name: label, exact: true });
}

/** The course/folder filter inside the Study workspace's Summaries tab (buttons in the tab panel). */
function studyFilter(page: Page) {
  return page.getByRole("tabpanel");
}

function summariesFilter(page: Page) {
  return page.locator("main aside");
}

test.describe("Flow 4 - new course / folder appears in the Summaries filter", () => {
  test("course created on /courses shows in the Summaries course filter (SPA, no reload)", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "Summaries");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/summaries");
    await expect(summariesFilter(page)).toBeVisible();
    await markDocument(page);

    await navLink(page, "Courses").click();
    await expect(page).toHaveURL(/\/courses$/);
    const name = `E2E Filter Course ${uniqueSuffix()}`;
    await page.getByRole("button", { name: "New course" }).click();
    const dialog = page.getByRole("dialog");
    await dialog.getByPlaceholder("Course name").fill(name);
    await dialog.getByRole("button", { name: "Create" }).click();
    await expect(dialog).toBeHidden();
    await expect(page.getByRole("heading", { name })).toBeVisible();

    await navLink(page, "Study").click();
    await expect(page).toHaveURL(/\/study/); // "Study" is the single sidebar entry for summaries (CM-B2-06)
    await expect(studyFilter(page).getByRole("button", { name })).toBeVisible();
    await expectSameDocument(page);
    await shot(page, "04-summaries-filter-new-course");
  });

  test("folder created on /folders shows under Highlight folders (SPA, no reload)", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "Folders");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/summaries");
    await markDocument(page);

    await gotoFoldersViaSummaries(page);
    const name = `E2E Filter Folder ${uniqueSuffix()}`;
    await page.getByRole("button", { name: "New folder" }).click();
    const dialog = page.getByRole("dialog");
    await dialog.getByPlaceholder("Folder name").fill(name);
    await dialog.getByRole("button", { name: "Create" }).click();
    await expect(dialog).toBeHidden();

    // The Highlight-folders filter lives on the /summaries page (the Study tab filters by course only), and
    // the sidebar now has a single "Study" entry, so return the way the student came: browser Back.
    await page.goBack();
    await expect(page).toHaveURL(/\/summaries$/);
    await expect(summariesFilter(page).getByRole("button", { name })).toBeVisible();
    await expectSameDocument(page);
    await shot(page, "04-summaries-filter-new-folder");
  });

  test("Summaries already open picks up a course created in another tab when refocused", async ({
    page,
    context,
  }) => {
    const user = await registerUser(page.request, "SummariesTab");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/summaries");
    await markDocument(page);

    const name = `E2E Other Tab Course ${uniqueSuffix()}`;
    const other = await context.newPage();
    await createCourseViaApi(other.request, user.token, name);
    await other.close();

    await expect(summariesFilter(page).getByRole("button", { name })).toHaveCount(0);
    await page.bringToFront();
    // Headless Chromium does not always emit focus on bringToFront; send it explicitly.
    await page.evaluate(() => window.dispatchEvent(new Event("focus")));
    await expect(summariesFilter(page).getByRole("button", { name })).toBeVisible();
    await expectSameDocument(page);
  });
});

async function gotoFoldersViaSummaries(page: Page) {
  // "Manage folders" link inside the Summaries filter is the in-app path to /folders.
  await summariesFilter(page)
    .getByRole("link")
    .filter({ hasText: /folders/i })
    .click();
  await expect(page).toHaveURL(/\/folders$/);
}
