import type { APIRequestContext, ConsoleMessage, Page } from "@playwright/test";
import { API_URL } from "./env";
import { authHeaders, expect, registerUser, uniqueSuffix, type TestUser } from "./fixtures";
import { findResetLink, mailLogOffset } from "./mail-log";

export type LangCode = "en" | "ar" | "he";

export const LANGS: Array<{ code: LangCode; native: string; dir: "ltr" | "rtl" }> = [
  { code: "en", native: "English", dir: "ltr" },
  { code: "ar", native: "العربية", dir: "rtl" },
  { code: "he", native: "עברית", dir: "rtl" },
];

export const VIEWPORTS = {
  desktop: { width: 1280, height: 800 },
  mobile: { width: 390, height: 844 },
} as const;
export type ViewportName = keyof typeof VIEWPORTS;

export const LANG_STORAGE_KEY = "talimi-lang";

const SCRIPT_RE: Record<LangCode, RegExp> = {
  en: /\p{Script=Latin}/u,
  ar: /\p{Script=Arabic}/u,
  he: /\p{Script=Hebrew}/u,
};

/** Guest language: persisted exactly where the app's switcher persists it (localStorage). */
export async function setGuestLang(page: Page, lang: LangCode) {
  await page.addInitScript(
    ([key, value]) => {
      try {
        window.localStorage.setItem(key, value);
      } catch {
        // storage unavailable
      }
    },
    [LANG_STORAGE_KEY, lang] as const,
  );
}

/** Account language: saved on the profile (what the switcher does for signed-in users). */
export async function setAccountLocale(request: APIRequestContext, token: string, lang: LangCode) {
  const response = await request.put(`${API_URL}/profile`, {
    headers: authHeaders(token),
    data: { locale: lang },
  });
  expect(response.status(), await response.text()).toBe(200);
}

export async function readAccountLocale(request: APIRequestContext, token: string) {
  const res = await request.get(`${API_URL}/auth/me`, { headers: authHeaders(token) });
  const body = await res.json();
  return (body.user ?? body.data ?? body).locale as string;
}

/**
 * Picks a language in the globe menu. The trigger is found by the native name of the current
 * language (stable, unlike its translated aria-label). On a phone the in-app switcher lives
 * in the menu sheet, so pass `viaSheet`.
 */
export async function chooseLanguage(page: Page, lang: LangCode, viaSheet = false) {
  const native = LANGS.find((l) => l.code === lang)!.native;
  const trigger = /^(English|العربية|עברית)$/;
  if (viaSheet) {
    await page.locator('header button[class*="lg:hidden"]').last().click();
    await page.getByRole("dialog").getByRole("button").filter({ hasText: trigger }).click();
  } else {
    await page.getByRole("button").filter({ hasText: trigger }).first().click();
  }
  await page.getByRole("menuitem", { name: native }).click();
  await expect(page.locator("html")).toHaveAttribute("lang", lang);
}

/** Collects uncaught page errors and console errors, minus explicitly justified noise. */
export function probeErrors(page: Page) {
  const errors: string[] = [];
  const ignored: string[] = [];
  const isNoise = (text: string) =>
    // The browser's own log line for any 4xx/5xx fetch. Expected on guest pages (401 /auth/me)
    // and in the error-state tests; API failures are asserted separately where they matter.
    /^Failed to load resource/.test(text) ||
    // Laravel Reverb / WebSocket is deliberately not running in this environment.
    /WebSocket connection to|ws:\/\/|wss:\/\//.test(text);
  page.on("pageerror", (error) => errors.push(`pageerror: ${error.message}`));
  page.on("response", (response) => {
    if (response.url().startsWith(API_URL) && response.status() === 429) {
      console.log(`[rate-limited] ${response.request().method()} ${response.url()}`);
    }
  });
  page.on("console", (message: ConsoleMessage) => {
    if (message.type() !== "error") return;
    const text = message.text();
    (isNoise(text) ? ignored : errors).push(`console: ${text}`);
  });
  return { errors, ignored };
}

const RAW_PATTERNS: Array<[string, RegExp]> = [
  ["dotted translation key", /\b[a-z][a-zA-Z]*\.[a-z]+[A-Z][a-zA-Z]+\b/],
  ["unfilled placeholder", /\{[a-zA-Z_]+\}|\{\{|\}\}/],
  ["undefined", /\bundefined\b/],
  ["[object Object]", /\[object Object\]/],
  ["NaN", /\bNaN\b/],
];

export async function bodyText(page: Page) {
  return page.evaluate(() => document.body.innerText);
}

export function rawLeaks(text: string) {
  return RAW_PATTERNS.filter(([, re]) => re.test(text)).map(([name]) => name);
}

export async function horizontalOverflow(page: Page) {
  return page.evaluate(() => {
    const doc = document.documentElement;
    return Math.max(doc.scrollWidth, document.body.scrollWidth) - window.innerWidth;
  });
}

/** Share of letters in the page text that are in the language's own script (0..1). */
export async function scriptShare(page: Page, lang: LangCode, selector = "body") {
  const text = await page.locator(selector).first().innerText();
  const letters = Array.from(text).filter((ch) => /\p{L}/u.test(ch));
  if (!letters.length) return 0;
  const own = letters.filter((ch) => SCRIPT_RE[lang].test(ch)).length;
  return own / letters.length;
}

/** Structural per-page assertions shared by the whole matrix (soft: every violation is reported). */
export async function expectHealthyPage(
  page: Page,
  lang: LangCode,
  label: string,
  errors: string[],
) {
  const dir = LANGS.find((l) => l.code === lang)!.dir;
  await expect.soft(page.locator("html"), `${label}: <html lang>`).toHaveAttribute("lang", lang);
  await expect.soft(page.locator("html"), `${label}: <html dir>`).toHaveAttribute("dir", dir);
  expect
    .soft(await horizontalOverflow(page), `${label}: horizontal overflow (px)`)
    .toBeLessThanOrEqual(0);
  expect.soft(rawLeaks(await bodyText(page)), `${label}: raw keys / placeholders`).toEqual([]);
  await expect
    .soft(page.getByText("This page didn't load"), `${label}: error boundary`)
    .toHaveCount(0);
  expect.soft(errors, `${label}: page/console errors`).toEqual([]);
}

/** Per-language fixture data, created once per run and reused across viewports. */
export type LangData = {
  user: TestUser;
  course: { id: number; name: string };
  folder: { id: number; name: string };
  resetUrl: string;
};
const memo = new Map<string, Promise<LangData>>();

/**
 * One account per language x viewport (the API rate-limits each user to 60 requests a minute,
 * and the app is chatty), created once per run.
 */
export function langData(
  request: APIRequestContext,
  lang: LangCode,
  viewport: string = "any",
): Promise<LangData> {
  const key = `${lang}/${viewport}`;
  let entry = memo.get(key);
  if (!entry) {
    entry = (async () => {
      const user = await registerUser(request, `Matrix-${lang}-${viewport}`);
      await setAccountLocale(request, user.token, lang);
      const suffix = uniqueSuffix();
      const courseName = `MX Course ${suffix}`;
      const folderName = `MX Folder ${suffix}`;
      const courseRes = await request.post(`${API_URL}/courses`, {
        headers: authHeaders(user.token),
        data: { name: courseName },
      });
      expect(courseRes.status(), await courseRes.text()).toBe(201);
      const folderRes = await request.post(`${API_URL}/folders`, {
        headers: authHeaders(user.token),
        data: { name: folderName },
      });
      expect(folderRes.status(), await folderRes.text()).toBeLessThan(300);
      const unwrap = async (r: typeof courseRes) => {
        const body = await r.json();
        return body.course ?? body.folder ?? body.data ?? body;
      };
      const course = await unwrap(courseRes);
      const folder = await unwrap(folderRes);
      const resetUrl = await requestResetLink(request, user.email);
      return {
        user,
        course: { id: course.id, name: courseName },
        folder: { id: folder.id, name: folderName },
        resetUrl,
      };
    })();
    memo.set(key, entry);
  }
  return entry;
}

/** Triggers a real reset email (log mailer) and returns the link's path+query. */
export async function requestResetLink(request: APIRequestContext, email: string) {
  const offset = mailLogOffset();
  const res = await request.post(`${API_URL}/auth/forgot-password`, {
    headers: { Accept: "application/json" },
    data: { email },
  });
  expect(res.status(), await res.text()).toBeLessThan(300);
  let link: string | null = null;
  await expect
    .poll(() => (link = findResetLink(email, offset)), { timeout: 15_000 })
    .not.toBeNull();
  const url = new URL(link!);
  return `${url.pathname}${url.search}`;
}
