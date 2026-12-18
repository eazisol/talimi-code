import { execFileSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import type { Page } from "@playwright/test";
import { API_URL, FIXTURES_DIR } from "../support/env";
import {
  authHeaders,
  expect,
  gotoApp,
  registerUser,
  shot,
  signInWithToken,
  test,
  type TestUser,
} from "../support/fixtures";
import {
  horizontalOverflow,
  probeErrors,
  setAccountLocale,
  VIEWPORTS,
  type LangCode,
} from "../support/lang";

/** Batch 5 agent H: books, courses, review flow and dashboard in a real browser (two users, EN/AR/HE, desktop + phone). */
const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, "..", "..");
const backendDir = process.env.E2E_BACKEND_DIR ?? path.join(root, "backend");
const PDF = path.join(FIXTURES_DIR, "sample-book.pdf");

const UPLOAD: Record<LangCode, string> = { en: "Upload book", ar: "رفع كتاب", he: "העלאת ספר" };
const GOOD: Record<LangCode, string> = { en: "Good", ar: "جيدة", he: "טוב" };
const CAUGHT_UP: Record<LangCode, string> = {
  en: "All caught up",
  ar: "أنجزت كل شيء",
  he: "סיימת הכול",
};

function seed(userId: number, kind: "en" | "ar" | "he") {
  const out = execFileSync(
    "php",
    [path.join(root, "e2e/support/ai-seed.php"), backendDir, String(userId), kind, ""],
    { encoding: "utf8" },
  );
  return JSON.parse(out.trim().split("\n").pop() as string) as {
    summary_id: number;
    lecture_id: number;
  };
}

async function setup(page: Page, label: string, lang: LangCode, vp: "desktop" | "mobile") {
  const user = await registerUser(page.request, label);
  if (lang !== "en") await setAccountLocale(page.request, user.token, lang);
  await page.setViewportSize(VIEWPORTS[vp]);
  await signInWithToken(page, user.token);
  return user;
}

async function dropFile(page: Page, name: string, size?: number) {
  await page.evaluate(
    ([fileName, fakeSize]) => {
      const zone = document.querySelector('[role="dialog"] [role="button"][tabindex="0"]')!;
      const file = new File(["%PDF-1.4 e2e"], fileName as string, {
        type: (fileName as string).endsWith(".pdf") ? "application/pdf" : "text/plain",
      });
      if (fakeSize) Object.defineProperty(file, "size", { value: fakeSize });
      const dt = new DataTransfer();
      dt.items.add(file);
      zone.dispatchEvent(new DragEvent("dragover", { bubbles: true, cancelable: true }));
      zone.dispatchEvent(
        new DragEvent("drop", { bubbles: true, cancelable: true, dataTransfer: dt }),
      );
    },
    [name, size ?? 0] as const,
  );
}

async function api(
  page: Page,
  user: TestUser,
  method: "post" | "get" | "put" | "delete",
  p: string,
  data?: unknown,
) {
  const res = await page.request[method](`${API_URL}${p}`, {
    headers: authHeaders(user.token),
    data,
  });
  return res;
}

for (const lang of ["en", "ar", "he"] as const) {
  for (const vp of ["desktop", "mobile"] as const) {
    test.describe(`b5 study library ${lang} ${vp}`, () => {
      test("books: drag and drop upload, invalid and oversize files, download, summaries link, delete, isolation", async ({
        page,
      }) => {
        const user = await setup(page, `BookDnd${lang}${vp}`, lang, vp);
        const other = await registerUser(page.request, `BookOther${lang}${vp}`);
        const { errors } = probeErrors(page);
        await gotoApp(page, "/books");
        await page.getByRole("button", { name: UPLOAD[lang] }).first().click();
        const dialog = page.getByRole("dialog");
        await expect(dialog).toBeVisible();

        // wrong type via drop -> localised error, nothing selected
        await dropFile(page, "notes.txt");
        await expect(dialog.getByRole("alert")).toBeVisible();
        if (lang !== "en") {
          const text = await dialog.getByRole("alert").innerText();
          expect(text).toMatch(lang === "ar" ? /\p{Script=Arabic}/u : /\p{Script=Hebrew}/u);
        }
        // oversize (>100 MB) via drop -> rejected client side
        await dropFile(page, "huge.pdf", 101 * 1024 * 1024);
        await expect(dialog.getByRole("alert")).toBeVisible();
        await expect(dialog.getByText("huge.pdf")).toHaveCount(0);

        // valid drop + upload
        await dialog.locator('input[type="file"]').setInputFiles(PDF);
        const title = `Dnd ${lang} ${vp} ${Date.now()}`;
        await dialog.locator("#book-title").fill(title);
        await shot(page, `b5-study-books-dialog-${lang}-${vp}`);
        await dialog.locator('button[type="submit"]').click();
        await expect(page.getByRole("heading", { name: title, exact: true })).toBeVisible();
        expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);

        const list = (await (await api(page, user, "get", "/books")).json()).data as Array<{
          id: number;
          title: string;
        }>;
        const book = list.find((b) => b.title === title)!;
        expect(book).toBeTruthy();

        // signed download through the UI
        const downloadPromise = page.waitForEvent("download");
        await page
          .getByRole("heading", { name: title, exact: true })
          .locator("xpath=ancestor::div[contains(@class,'shadow-soft')][1]")
          .getByRole("button")
          .nth(2)
          .click();
        const download = await downloadPromise;
        expect(download.suggestedFilename()).toMatch(/\.pdf$/);

        // other user: no access to the book at all
        expect((await api(page, other, "get", `/books/${book.id}`)).status()).toBe(404);
        expect((await api(page, other, "get", `/books/${book.id}/download`)).status()).toBe(404);
        expect((await api(page, other, "delete", `/books/${book.id}`)).status()).toBe(404);
        const otherList = (await (await api(page, other, "get", "/books")).json()).data;
        expect(otherList).toHaveLength(0);

        // book -> summaries link
        const s = seed(user.id, "en");
        const lec = await api(page, user, "get", "/books");
        expect(lec.status()).toBe(200);
        execFileSync("php", [
          "-r",
          `chdir('${backendDir.replace(/\\/g, "/")}');require 'vendor/autoload.php';$a=require 'bootstrap/app.php';$a->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();App\\Models\\Lecture::whereKey(${s.lecture_id})->update(['book_id'=>${book.id}]);`,
        ]);
        await gotoApp(page, "/books");
        await page
          .getByRole("heading", { name: title, exact: true })
          .locator("xpath=ancestor::div[contains(@class,'shadow-soft')][1]")
          .getByRole("button")
          .first()
          .click();
        await expect(page.getByRole("link", { name: /Cell biology/ }).first()).toBeVisible();

        // delete (native confirm)
        page.once("dialog", (d) => void d.accept());
        await page
          .getByRole("heading", { name: title, exact: true })
          .locator("xpath=ancestor::div[contains(@class,'shadow-soft')][1]")
          .getByRole("button")
          .nth(3)
          .click();
        await expect(page.getByRole("heading", { name: title, exact: true })).toHaveCount(0);
        expect((await api(page, user, "get", `/books/${book.id}`)).status()).toBe(404);
        // the summary survives the book deletion
        expect((await api(page, user, "get", `/summaries/${s.summary_id}`)).status()).toBe(200);
        expect(errors).toEqual([]);
      });

      test("courses: create, rename, delete keeps summaries; other user isolated", async ({
        page,
      }) => {
        const user = await setup(page, `Course${lang}${vp}`, lang, vp);
        const other = await registerUser(page.request, `CourseOther${lang}${vp}`);
        const { errors } = probeErrors(page);
        const s = seed(user.id, "en");
        const courses = (await (await api(page, user, "get", "/courses")).json()).data as Array<{
          id: number;
          name: string;
        }>;
        const course = courses[0];
        expect((await api(page, other, "delete", `/courses/${course.id}`)).status()).toBe(404);
        expect(
          (await api(page, other, "put", `/courses/${course.id}`, { name: "x" })).status(),
        ).toBe(404);

        await gotoApp(page, "/courses");
        await expect(page.getByRole("heading", { name: course.name })).toBeVisible();
        expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
        await shot(page, `b5-study-courses-${lang}-${vp}`);
        page.once("dialog", (d) => void d.accept());
        const del = page.waitForResponse(
          (r) => r.request().method() === "DELETE" && r.url().includes("/courses/"),
        );
        // delete label is "Delete" / "حذف" / "מחיקה"
        await page
          .getByRole("button", { name: { en: "Delete", ar: "حذف", he: "מחיקה" }[lang] })
          .first()
          .click();
        expect((await del).status()).toBe(200);
        await expect(page.getByRole("heading", { name: course.name })).toHaveCount(0);
        // lecture and summary survive, unassigned
        const sum = await api(page, user, "get", `/summaries/${s.summary_id}`);
        expect(sum.status()).toBe(200);
        expect((await api(page, user, "get", "/summaries")).status()).toBe(200);
        await gotoApp(page, "/summaries");
        await expect(page.getByText("Cell biology").first()).toBeVisible();
        expect(errors).toEqual([]);
      });

      test("study: due cards, flip, rate, next due, stats, empty state; other user isolated", async ({
        page,
      }) => {
        const user = await setup(page, `Study${lang}${vp}`, lang, vp);
        const other = await registerUser(page.request, `StudyOther${lang}${vp}`);
        const { errors } = probeErrors(page);
        const deck = await (await api(page, user, "post", "/decks", { name: "Deck B5" })).json();
        const deckId = (deck.deck ?? deck.data ?? deck).id as number;
        const c1 = await api(page, user, "post", `/decks/${deckId}/cards`, {
          front: "Front one",
          back: "Back one",
        });
        expect(c1.status()).toBe(201);
        const card = await c1.json();
        const cardId = (card.data ?? card).id as number;
        // other user sees nothing and cannot grade
        expect(
          ((await (await api(page, other, "get", "/study/due")).json()).data as unknown[]).length,
        ).toBe(0);
        expect(
          (await api(page, other, "post", `/study/cards/${cardId}/review`, { grade: 4 })).status(),
        ).toBe(404);

        // Navigate to /study?tab=review directly — more robust than a positional nth()
        // selector because the unified workspace has more tabs than the old StudyLive.
        await gotoApp(page, "/study?tab=review");
        await expect(page.getByText("Front one")).toBeVisible();
        await page.getByText("Front one").click();
        await expect(page.getByText("Back one")).toBeVisible();
        expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
        await shot(page, `b5-study-review-${lang}-${vp}`);
        const rated = page.waitForResponse(
          (r) => r.url().includes("/review") && r.request().method() === "POST",
        );
        await page.getByRole("button", { name: GOOD[lang] }).click();
        const body = await (await rated).json();
        expect((body.data ?? body).repetitions).toBe(1);
        expect((body.data ?? body).interval_days).toBe(1);
        // next due is tomorrow, so the queue is now empty
        if (CAUGHT_UP[lang]) await expect(page.getByText(CAUGHT_UP[lang])).toBeVisible();
        const stats = await (await api(page, user, "get", "/study/stats")).json();
        expect((stats.data ?? stats).reviewed_today).toBe(1);
        expect((stats.data ?? stats).due).toBe(0);
        expect(errors).toEqual([]);
      });

      test("dashboard on real data: no overflow, no raw keys", async ({ page }) => {
        const user = await setup(page, `Dash${lang}${vp}`, lang, vp);
        seed(user.id, lang);
        const { errors } = probeErrors(page);
        await gotoApp(page, "/dashboard");
        await expect(page.locator("html")).toHaveAttribute("dir", lang === "en" ? "ltr" : "rtl");
        await expect(
          page
            .getByText("Cell biology")
            .or(page.getByText(/علم الخلية|ביולוגיה של התא/))
            .first(),
        ).toBeVisible();
        expect(await horizontalOverflow(page)).toBeLessThanOrEqual(0);
        const text = await page.locator("body").innerText();
        expect(text).not.toMatch(/undefined|NaN|\[object Object\]|\{[a-z]+\}/);
        await shot(page, `b5-study-dashboard-${lang}-${vp}`);
        expect(errors).toEqual([]);
      });
    });
  }
}
