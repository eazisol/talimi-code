import { API_URL } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  registerUser,
  signInWithToken,
  test,
} from "../support/fixtures";

/**
 * Learning journeys audit: a folder whose snippets fail to load must say so (toast), never
 * look like an empty folder. Real API for setup, only the folder detail/items reads are failed.
 */
test.describe("folders - load failure is visible", () => {
  test("opening a folder whose detail and items requests fail shows an error toast", async ({
    page,
  }) => {
    const user = await registerUser(page.request, "FolderErr");
    const created = await page.request.post(`${API_URL}/folders`, {
      headers: authHeaders(user.token),
      data: { name: "Broken folder" },
    });
    expect(created.status(), await created.text()).toBe(201);

    await signInWithToken(page, user.token);
    await page.route(/\/api\/v1\/folders\/\d+(\/items)?(\?.*)?$/, (route) => {
      if (route.request().method() !== "GET") return route.continue();
      return route.fulfill({
        status: 500,
        contentType: "application/json",
        body: JSON.stringify({ message: "Server exploded" }),
      });
    });
    await gotoApp(page, "/folders");
    await page.getByRole("button", { name: /Broken folder/ }).click();
    await expect(page.getByText(/Server exploded|Could not load folders/).first()).toBeVisible();
  });
});
