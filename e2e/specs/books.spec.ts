import { readFileSync } from "node:fs";
import path from "node:path";
import {
  authHeaders,
  createCourseViaApi,
  expect,
  gotoApp,
  note,
  registerUser,
  shot,
  signInWithToken,
  test,
  uniqueSuffix,
} from "../support/fixtures";
import { API_URL, FIXTURES_DIR } from "../support/env";

const PDF_PATH = path.join(FIXTURES_DIR, "sample-book.pdf");

test.describe("Flow 3 - book upload and course ownership", () => {
  test("upload a PDF through the Books UI", async ({ page }) => {
    const user = await registerUser(page.request, "BooksUi");
    const course = await createCourseViaApi(
      page.request,
      user.token,
      `E2E Book Course ${uniqueSuffix()}`,
    );
    await signInWithToken(page, user.token);

    await gotoApp(page, "/books");
    await page.getByRole("button", { name: "Upload book" }).first().click();
    const dialog = page.getByRole("dialog");
    await expect(dialog).toBeVisible();

    // The Books dialog offers title / author / file only - there is no course picker.
    const coursePickers = await dialog.getByRole("combobox").count();
    note(
      "books-ui-course-picker",
      coursePickers ? "present" : "absent (book is saved without a course)",
    );

    const title = `E2E Book ${uniqueSuffix()}`;
    await dialog.locator('input[type="file"]').setInputFiles(PDF_PATH);
    await expect(dialog.getByText("sample-book.pdf")).toBeVisible();
    await dialog.locator("#book-title").fill(title);
    await shot(page, "03-book-upload-dialog");
    await dialog.getByRole("button", { name: "Upload book" }).click();

    await expect(page.getByText("Book uploaded.")).toBeVisible();
    await expect(dialog).toBeHidden();
    const card = page.locator("h2", { hasText: title });
    await expect(card).toBeVisible();
    await shot(page, "03-book-uploaded");

    const list = await page.request.get(`${API_URL}/books`, { headers: authHeaders(user.token) });
    expect(list.status()).toBe(200);
    const books = (await list.json()).data as Array<{ title: string; course_id: number | null }>;
    const saved = books.find((book) => book.title === title);
    expect(saved, "uploaded book is returned by GET /books").toBeTruthy();
    note(
      "books-ui-course-id",
      `course_id after UI upload = ${saved?.course_id ?? "null"} (own course ${course.id} exists)`,
    );
  });

  test("book attaches to own course; another user's course_id is rejected with 422", async ({
    page,
  }) => {
    const userA = await registerUser(page.request, "OwnerA");
    const userB = await registerUser(page.request, "OwnerB");
    const courseA = await createCourseViaApi(
      page.request,
      userA.token,
      `E2E A Course ${uniqueSuffix()}`,
    );
    const courseB = await createCourseViaApi(
      page.request,
      userB.token,
      `E2E B Course ${uniqueSuffix()}`,
    );
    const pdf = readFileSync(PDF_PATH);

    const upload = (courseId: number | string, title: string) =>
      page.request.post(`${API_URL}/books`, {
        headers: authHeaders(userA.token),
        multipart: {
          title,
          course_id: String(courseId),
          file: { name: "sample-book.pdf", mimeType: "application/pdf", buffer: pdf },
        },
      });

    // Own course: accepted and linked.
    const ownTitle = `E2E Own Course Book ${uniqueSuffix()}`;
    const own = await upload(courseA.id, ownTitle);
    expect(own.status(), await own.text()).toBe(201);
    const ownBook = (await own.json()).book;
    // course_id comes back as a string from this endpoint (e.g. "9"), so compare loosely.
    expect(String(ownBook.course_id)).toBe(String(courseA.id));
    note("books-api-course-id-type", typeof ownBook.course_id);
    expect(ownBook.course?.name).toBe(courseA.name);

    // Another user's course: 422 on course_id, nothing stored.
    const foreign = await upload(courseB.id, `E2E Foreign Course Book ${uniqueSuffix()}`);
    expect(foreign.status()).toBe(422);
    const foreignBody = await foreign.json();
    expect(Object.keys(foreignBody.errors ?? {})).toContain("course_id");

    // Non-existent course fails identically (no existence leak).
    const missing = await upload(99_999_999, `E2E Missing Course Book ${uniqueSuffix()}`);
    expect(missing.status()).toBe(422);
    expect((await missing.json()).errors.course_id).toEqual(foreignBody.errors.course_id);

    const listA = await page.request.get(`${API_URL}/books`, { headers: authHeaders(userA.token) });
    const titlesA = ((await listA.json()).data as Array<{ title: string }>).map((b) => b.title);
    expect(titlesA).toContain(ownTitle);
    expect(
      titlesA.filter((t) => t.startsWith("E2E Foreign") || t.startsWith("E2E Missing")),
    ).toEqual([]);

    // The browser shows the own-course book under its course badge.
    await signInWithToken(page, userA.token);
    await gotoApp(page, "/books");
    const card = page.locator("div", { has: page.locator("h2", { hasText: ownTitle }) }).last();
    await expect(card.getByText(courseA.name)).toBeVisible();
    await shot(page, "03-book-own-course-badge");
  });
});
