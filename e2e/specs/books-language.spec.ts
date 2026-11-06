import path from "node:path";
import type { Locator, Page } from "@playwright/test";
import {
  authHeaders,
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

type Lang = "en" | "ar" | "he";
type Strings = {
  upload: string;
  edit: string;
  save: string;
  notSet: string;
  other: string;
  typeLanguage: string;
  languageInvalid: string;
  languages: Record<"en" | "he" | "ar" | "fr" | "es", string>;
  placeholder: string;
};

const STRINGS: Record<Lang, Strings> = {
  en: {
    upload: "Upload book",
    edit: "Edit",
    save: "Save",
    notSet: "Not set",
    other: "Other…",
    typeLanguage: "Type the book's language, or pick one from the list.",
    languageInvalid: "The language can only contain letters, spaces and hyphens.",
    languages: { en: "English", he: "Hebrew", ar: "Arabic", fr: "French", es: "Spanish" },
    placeholder: "Type the language, e.g. Turkish",
  },
  ar: {
    upload: "رفع كتاب",
    edit: "تعديل",
    save: "حفظ",
    notSet: "غير محددة",
    other: "أخرى…",
    typeLanguage: "اكتب لغة الكتاب، أو اختر واحدة من القائمة.",
    languageInvalid: "يجب أن تتكوّن اللغة من حروف ومسافات وواصلات فقط.",
    languages: {
      en: "الإنجليزية",
      he: "العبرية",
      ar: "العربية",
      fr: "الفرنسية",
      es: "الإسبانية",
    },
    placeholder: "اكتب اللغة، مثل: التركية",
  },
  he: {
    upload: "העלאת ספר",
    edit: "עריכה",
    save: "שמירה",
    notSet: "לא צוינה",
    other: "אחר…",
    typeLanguage: "הקלידו את שפת הספר, או בחרו אחת מהרשימה.",
    languageInvalid: "שם השפה יכול לכלול רק אותיות, רווחים ומקפים.",
    languages: { en: "אנגלית", he: "עברית", ar: "ערבית", fr: "צרפתית", es: "ספרדית" },
    placeholder: "הקלידו את השפה, לדוגמה: טורקית",
  },
};

const CODES = ["en", "he", "ar", "fr", "es"] as const;

type ApiBook = { id: number; title: string; author: string | null; language: string | null };

/** The account locale wins over localStorage (LocaleSync), so save it on the account too. */
async function setLang(page: Page, lang: Lang, token: string) {
  const saved = await page.request.put(`${API_URL}/profile`, {
    headers: authHeaders(token),
    data: { locale: lang },
  });
  expect(saved.status(), await saved.text()).toBe(200);
  await page.addInitScript((value) => {
    try {
      window.localStorage.setItem("talimi-lang", value);
    } catch {
      /* storage unavailable */
    }
  }, lang);
}

async function apiBooks(page: Page, token: string): Promise<ApiBook[]> {
  const res = await page.request.get(`${API_URL}/books`, { headers: authHeaders(token) });
  expect(res.status()).toBe(200);
  return (await res.json()).data as ApiBook[];
}

async function overflow(page: Page) {
  return page.evaluate(
    () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
  );
}

async function openUpload(page: Page, s: Strings) {
  await page.getByRole("button", { name: s.upload }).first().click();
  const dialog = page.getByRole("dialog");
  await expect(dialog).toBeVisible();
  return dialog;
}

async function pick(dialog: Locator, name: string) {
  await dialog.getByRole("radio", { name, exact: true }).click();
}

async function upload(
  page: Page,
  s: Strings,
  title: string,
  language: { pill: string; typed?: string },
) {
  const dialog = await openUpload(page, s);
  await dialog.locator('input[type="file"]').setInputFiles(PDF_PATH);
  await dialog.locator("#book-title").fill(title);
  await pick(dialog, language.pill);
  if (language.typed !== undefined)
    await dialog.getByPlaceholder(s.placeholder).fill(language.typed);
  await dialog.locator('button[type="submit"]').click();
  await expect(dialog).toBeHidden();
  return page.locator("h2", { hasText: title });
}

function cardOf(page: Page, title: string) {
  return page
    .locator("div.p-5", { has: page.locator("h2", { hasText: title }) })
    .filter({ has: page.getByRole("button") })
    .first();
}

async function openEdit(page: Page, s: Strings, title: string) {
  await cardOf(page, title).getByRole("button", { name: s.edit, exact: true }).click();
  const dialog = page.getByRole("dialog");
  await expect(dialog).toBeVisible();
  return dialog;
}

for (const lang of ["en", "ar", "he"] as const) {
  const s = STRINGS[lang];
  const rtl = lang !== "en";

  test.describe(`Books language - ${lang.toUpperCase()}`, () => {
    test(`upload: pills, translated badges, Other validation, typed names persist (${lang})`, async ({
      page,
    }) => {
      const user = await registerUser(page.request, `BookLang${lang}`);
      await setLang(page, lang, user.token);
      await signInWithToken(page, user.token);
      await gotoApp(page, "/books");
      await expect(page.locator("html")).toHaveAttribute("dir", rtl ? "rtl" : "ltr");

      // Dialog: every pill is a named radio, Not set is the default.
      const dialog = await openUpload(page, s);
      await expect(dialog.getByRole("radiogroup")).toBeVisible();
      await expect(dialog.getByRole("radio", { name: s.notSet, exact: true })).toHaveAttribute(
        "aria-checked",
        "true",
      );
      for (const code of CODES) {
        await pick(dialog, s.languages[code]);
        await expect(
          dialog.getByRole("radio", { name: s.languages[code], exact: true }),
        ).toHaveAttribute("aria-checked", "true");
        await expect(dialog.getByPlaceholder(s.placeholder)).toHaveCount(0);
      }
      await pick(dialog, s.other);
      await expect(dialog.getByPlaceholder(s.placeholder)).toBeVisible();
      await expect(dialog.getByPlaceholder(s.placeholder)).toBeFocused();
      await shot(page, `books-language-${lang}-upload-other`);

      // Other + empty text is blocked with the error, nothing is uploaded.
      await dialog.locator('input[type="file"]').setInputFiles(PDF_PATH);
      await dialog.locator("#book-title").fill(`E2E Blocked ${uniqueSuffix()}`);
      await dialog.locator('button[type="submit"]').click();
      await expect(dialog.getByRole("alert")).toHaveText(s.typeLanguage);
      await expect(dialog).toBeVisible();
      // Whitespace-only is treated as empty too.
      await dialog.getByPlaceholder(s.placeholder).fill("   ");
      await dialog.locator('button[type="submit"]').click();
      await expect(dialog.getByRole("alert")).toHaveText(s.typeLanguage);
      expect(await apiBooks(page, user.token)).toHaveLength(0);
      await page.keyboard.press("Escape");
      await expect(dialog).toBeHidden();

      // Each known code uploads and shows the translated name in the active UI language.
      for (const code of CODES) {
        const title = `E2E ${code} ${uniqueSuffix()}`;
        await upload(page, s, title, { pill: s.languages[code] });
        const card = cardOf(page, title);
        await expect(card.getByText(s.languages[code], { exact: true })).toBeVisible();
      }
      // Stored value is the code, not the translated label.
      expect((await apiBooks(page, user.token)).map((b) => b.language).sort()).toEqual(
        [...CODES].sort(),
      );

      // Typed names (Latin and non-Latin) are stored verbatim and shown as typed.
      const typed = ["Klingon", "ქართული"];
      for (const name of typed) {
        const title = `E2E typed ${uniqueSuffix()}`;
        await upload(page, s, title, { pill: s.other, typed: `  ${name}  ` });
        await expect(cardOf(page, title).getByText(name, { exact: true })).toBeVisible();
      }
      // Digits are not allowed in a typed name: a clear message, nothing uploaded.
      const bad = await openUpload(page, s);
      await bad.locator('input[type="file"]').setInputFiles(PDF_PATH);
      await bad.locator("#book-title").fill(`E2E digits ${uniqueSuffix()}`);
      await pick(bad, s.other);
      await bad.getByPlaceholder(s.placeholder).fill("Klingon 2");
      await bad.locator('button[type="submit"]').click();
      await expect(bad.getByRole("alert")).toHaveText(s.languageInvalid);
      await page.keyboard.press("Escape");
      await expect(bad).toBeHidden();

      // A book without a language shows no language badge.
      const plain = `E2E plain ${uniqueSuffix()}`;
      await upload(page, s, plain, { pill: s.notSet });
      await expect(cardOf(page, plain).locator("svg.lucide-languages")).toHaveCount(0);
      await shot(page, `books-language-${lang}-cards`);

      // Persisted after reload, with the same labels.
      await gotoApp(page, "/books");
      for (const name of typed) await expect(page.getByText(name, { exact: true })).toBeVisible();
      await expect(page.getByText(s.languages.fr, { exact: true })).toBeVisible();
      const stored = await apiBooks(page, user.token);
      expect(stored.map((b) => b.language)).toEqual(expect.arrayContaining(typed));
      expect(stored.find((b) => b.title === plain)?.language).toBeNull();
    });

    test(`edit dialog: preselection, change, Other, clear, title/author (${lang})`, async ({
      page,
    }) => {
      const user = await registerUser(page.request, `BookEdit${lang}`);
      await setLang(page, lang, user.token);
      await signInWithToken(page, user.token);
      await gotoApp(page, "/books");

      const title = `E2E edit ${uniqueSuffix()}`;
      await upload(page, s, title, { pill: s.languages.fr });

      // Known code is preselected.
      let dialog = await openEdit(page, s, title);
      await expect(
        dialog.getByRole("radio", { name: s.languages.fr, exact: true }),
      ).toHaveAttribute("aria-checked", "true");
      await expect(dialog.locator("#edit-book-title")).toHaveValue(title);
      await shot(page, `books-language-${lang}-edit-dialog`);

      // Change to another known code: badge updates in place (no reload).
      await pick(dialog, s.languages.es);
      await dialog.getByRole("button", { name: s.save, exact: true }).click();
      await expect(dialog).toBeHidden();
      await expect(cardOf(page, title).getByText(s.languages.es, { exact: true })).toBeVisible();
      await expect(cardOf(page, title).getByText(s.languages.fr, { exact: true })).toHaveCount(0);
      expect((await apiBooks(page, user.token))[0].language).toBe("es");

      // Switch to Other with a typed name, plus title/author edits.
      dialog = await openEdit(page, s, title);
      await pick(dialog, s.other);
      await dialog.getByPlaceholder(s.placeholder).fill("ქართული");
      await dialog.locator("#edit-book-author").fill("Edited Author");
      await dialog.locator("#edit-book-title").fill(`${title} v2`);
      await dialog.getByRole("button", { name: s.save, exact: true }).click();
      await expect(dialog).toBeHidden();
      const card = cardOf(page, `${title} v2`);
      await expect(card.getByText("ქართული", { exact: true })).toBeVisible();
      await expect(card.getByText("Edited Author")).toBeVisible();
      let api = (await apiBooks(page, user.token))[0];
      expect([api.language, api.author, api.title]).toEqual([
        "ქართული",
        "Edited Author",
        `${title} v2`,
      ]);

      // Typed name reopens as Other with the text prefilled.
      dialog = await openEdit(page, s, `${title} v2`);
      await expect(dialog.getByRole("radio", { name: s.other, exact: true })).toHaveAttribute(
        "aria-checked",
        "true",
      );
      await expect(dialog.getByPlaceholder(s.placeholder)).toHaveValue("ქართული");

      // Other with an emptied box is blocked.
      await dialog.getByPlaceholder(s.placeholder).fill("");
      await dialog.getByRole("button", { name: s.save, exact: true }).click();
      await expect(dialog.getByRole("alert")).toHaveText(s.typeLanguage);
      await expect(dialog).toBeVisible();

      // Clear back to Not set; badge disappears, API returns null.
      await pick(dialog, s.notSet);
      await expect(dialog.getByPlaceholder(s.placeholder)).toHaveCount(0);
      await dialog.getByRole("button", { name: s.save, exact: true }).click();
      await expect(dialog).toBeHidden();
      await expect(cardOf(page, `${title} v2`).locator("svg.lucide-languages")).toHaveCount(0);
      api = (await apiBooks(page, user.token))[0];
      expect(api.language).toBeNull();

      // Not set preselected after reload.
      await gotoApp(page, "/books");
      dialog = await openEdit(page, s, `${title} v2`);
      await expect(dialog.getByRole("radio", { name: s.notSet, exact: true })).toHaveAttribute(
        "aria-checked",
        "true",
      );
    });

    test(`layout: dialogs and cards fit at 1280 and 390 px (${lang})`, async ({ page }) => {
      const user = await registerUser(page.request, `BookLayout${lang}`);
      await setLang(page, lang, user.token);
      await signInWithToken(page, user.token);
      const title = `E2E layout ${uniqueSuffix()} with a rather long book title to test wrapping`;
      for (const size of [
        { width: 1280, height: 800 },
        { width: 390, height: 844 },
      ]) {
        await page.setViewportSize(size);
        await gotoApp(page, "/books");
        if (size.width === 1280 && !(await page.locator("h2", { hasText: title }).count())) {
          await upload(page, s, title, { pill: s.other, typed: "Very long language name here" });
        }
        await expect(page.locator("html")).toHaveAttribute("dir", rtl ? "rtl" : "ltr");
        expect(await overflow(page), `page overflow ${size.width}`).toBeLessThanOrEqual(0);

        // The header "Upload book" action is sm+ only, so the upload dialog is checked on desktop.
        if (size.width >= 640) {
          const dialog = await openUpload(page, s);
          await pick(dialog, s.other);
          expect((await dialog.boundingBox())!.x).toBeGreaterThanOrEqual(0);
          expect(
            await dialog.evaluate((el) => el.scrollWidth - el.clientWidth),
          ).toBeLessThanOrEqual(0);
          await shot(page, `books-language-${lang}-dialog-${size.width}`);
          await page.keyboard.press("Escape");
          await expect(dialog).toBeHidden();
        }

        // Edit dialog and card.
        const edit = await openEdit(page, s, title);
        expect(await edit.evaluate((el) => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(0);
        const eb = (await edit.boundingBox())!;
        expect(eb.x).toBeGreaterThanOrEqual(0);
        expect(eb.x + eb.width).toBeLessThanOrEqual(size.width + 0.5);
        // The typed-name field's icon sits at the start edge (right in RTL).
        const field = edit.getByPlaceholder(s.placeholder);
        await expect(field).toHaveValue("Very long language name here");
        const fb = (await field.boundingBox())!;
        const ib = (await edit.locator("svg.lucide-pen-line").boundingBox())!;
        if (rtl) expect(ib.x).toBeGreaterThan(fb.x + fb.width / 2);
        else expect(ib.x).toBeLessThan(fb.x + fb.width / 2);
        await shot(page, `books-language-${lang}-edit-${size.width}`);
        await page.keyboard.press("Escape");
        const card = cardOf(page, title);
        const cb = (await card.boundingBox())!;
        expect(cb.x + cb.width).toBeLessThanOrEqual(size.width + 0.5);
        for (const badge of await card.locator("[class*='rounded-full']").all()) {
          const bb = (await badge.boundingBox())!;
          expect(bb.x).toBeGreaterThanOrEqual(cb.x - 0.5);
          expect(bb.x + bb.width).toBeLessThanOrEqual(cb.x + cb.width + 0.5);
        }
        await shot(page, `books-language-${lang}-card-${size.width}`);
      }
    });
  });
}

test.describe("Books language - keyboard, limits, errors, isolation", () => {
  test("pill buttons work with the keyboard and have accessible names", async ({ page }) => {
    const s = STRINGS.en;
    const user = await registerUser(page.request, "BookKeys");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/books");
    const dialog = await openUpload(page, s);

    const french = dialog.getByRole("radio", { name: "French", exact: true });
    await french.focus();
    await expect(french).toBeFocused();
    await page.keyboard.press("Space");
    await expect(french).toHaveAttribute("aria-checked", "true");
    const arabic = dialog.getByRole("radio", { name: "Arabic", exact: true });
    await arabic.focus();
    await page.keyboard.press("Enter");
    await expect(arabic).toHaveAttribute("aria-checked", "true");
    await expect(french).toHaveAttribute("aria-checked", "false");

    // Tab reaches the pills in order, and Other moves focus into its text field.
    await dialog.getByRole("radio", { name: "Spanish", exact: true }).focus();
    await page.keyboard.press("Tab");
    const otherPill = dialog.getByRole("radio", { name: "Other…", exact: true });
    await expect(otherPill).toBeFocused();
    await page.keyboard.press("Enter");
    await expect(dialog.getByPlaceholder(s.placeholder)).toBeFocused();
    await expect(dialog.getByRole("radiogroup", { name: "Book language" })).toBeVisible();
  });

  test("64-character limit: input is capped, API rejects 65 and bare 'other'", async ({ page }) => {
    const s = STRINGS.en;
    const user = await registerUser(page.request, "BookLimit");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/books");

    const long = "x".repeat(70);
    const title = `E2E limit ${uniqueSuffix()}`;
    await upload(page, s, title, { pill: s.other, typed: long });
    const book = (await apiBooks(page, user.token)).find((b) => b.title === title)!;
    expect(book.language).toBe("x".repeat(64));

    const patch = (language: string | null) =>
      page.request.patch(`${API_URL}/books/${book.id}`, {
        headers: authHeaders(user.token),
        data: { language },
      });
    const tooLong = await patch("y".repeat(65));
    expect(tooLong.status()).toBe(422);
    expect(Object.keys((await tooLong.json()).errors)).toContain("language");
    const bare = await patch("other");
    expect(bare.status()).toBe(422);
    expect((await patch("auto")).status()).toBe(200);
    expect((await apiBooks(page, user.token)).find((b) => b.id === book.id)?.language).toBeNull();
  });

  test("server 422 and 500 messages surface in the edit dialog; dialog stays usable", async ({
    page,
  }) => {
    const s = STRINGS.en;
    const user = await registerUser(page.request, "BookErrors");
    await signInWithToken(page, user.token);
    await gotoApp(page, "/books");
    const title = `E2E err ${uniqueSuffix()}`;
    await upload(page, s, title, { pill: s.languages.en });

    let mode: "422" | "500" | "ok" = "422";
    await page.route(/\/api\/v1\/books\/\d+$/, async (route) => {
      if (route.request().method() !== "PATCH" || mode === "ok") return route.fallback();
      if (mode === "422") {
        return route.fulfill({
          status: 422,
          contentType: "application/json",
          headers: { "access-control-allow-origin": "*" },
          body: JSON.stringify({
            message: "The language field must not be greater than 64 characters.",
            errors: { language: ["The language field must not be greater than 64 characters."] },
          }),
        });
      }
      return route.fulfill({
        status: 500,
        contentType: "application/json",
        headers: { "access-control-allow-origin": "*" },
        body: JSON.stringify({ message: "Server Error" }),
      });
    });

    const dialog = await openEdit(page, s, title);
    await pick(dialog, "French");
    await dialog.getByRole("button", { name: "Save", exact: true }).click();
    await expect(dialog.getByRole("alert")).toContainText("must not be greater than 64");
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole("button", { name: "Save", exact: true })).toBeEnabled();
    await shot(page, "books-language-en-edit-422");

    mode = "500";
    await dialog.getByRole("button", { name: "Save", exact: true }).click();
    await expect(dialog.getByRole("alert")).toBeVisible();
    note("books-edit-500-message", (await dialog.getByRole("alert").innerText()).trim());

    // Retry succeeds without closing the dialog first.
    mode = "ok";
    await dialog.getByRole("button", { name: "Save", exact: true }).click();
    await expect(dialog).toBeHidden();
    await expect(cardOf(page, title).getByText("French", { exact: true })).toBeVisible();
  });

  test("other users' books never show, and cannot be edited", async ({ page, context }) => {
    const s = STRINGS.en;
    const a = await registerUser(page.request, "BookOwnerA");
    const b = await registerUser(page.request, "BookOwnerB");
    await signInWithToken(page, a.token);
    await gotoApp(page, "/books");
    const aTitle = `E2E A-only ${uniqueSuffix()}`;
    await upload(page, s, aTitle, { pill: s.languages.he });
    const aBook = (await apiBooks(page, a.token)).find((x) => x.title === aTitle)!;

    // B cannot PATCH A's book.
    const patch = await page.request.patch(`${API_URL}/books/${aBook.id}`, {
      headers: authHeaders(b.token),
      data: { language: "fr" },
    });
    expect([403, 404]).toContain(patch.status());
    expect((await apiBooks(page, a.token)).find((x) => x.id === aBook.id)?.language).toBe("he");

    // B's page does not show A's book or its language badge.
    const pageB = await context.newPage();
    await signInWithToken(pageB, b.token);
    await gotoApp(pageB, "/books");
    await expect(pageB.getByText("No books uploaded yet.")).toBeVisible();
    await expect(pageB.getByText(aTitle)).toHaveCount(0);
    expect(await apiBooks(page, b.token)).toHaveLength(0);
  });
});
