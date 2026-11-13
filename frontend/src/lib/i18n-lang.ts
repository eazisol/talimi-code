import type { Lang } from "@/lib/i18n";

/** localStorage key the language provider persists the choice under. */
export const LANG_STORAGE_KEY = "talimi-lang";

const SUPPORTED: readonly Lang[] = ["en", "ar", "he"];

/** The language the UI is in right now, readable outside React (event handlers, API helpers). */
export function currentLang(): Lang {
  if (typeof window === "undefined") return "en";
  try {
    const stored = window.localStorage.getItem(LANG_STORAGE_KEY) as Lang | null;
    return stored && SUPPORTED.includes(stored) ? stored : "en";
  } catch {
    return "en";
  }
}

/**
 * BCP 47 tag for `toLocale…String` and `Intl` so dates follow the app language, not the
 * browser's. English keeps the browser default; Arabic uses Latin digits like the rest of the UI.
 */
export function dateLocale(): string | undefined {
  const lang = currentLang();
  if (lang === "ar") return "ar-u-nu-latn";
  if (lang === "he") return "he";
  return undefined;
}
