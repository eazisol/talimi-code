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
  // English keeps the browser default so the clock cycle (12/24h) is untouched.
  return undefined;
}

/** Like dateLocale() but English follows the administrator's numeric date order. Use for date-only text, never for times. */
export function dateOnlyLocale(): string | undefined {
  return currentLang() === "en" ? englishLocale : dateLocale();
}

/**
 * ONE date style per language for date-only text (client feedback G-6): "Dec 7, 2026" / Arabic and Hebrew
 * equivalents. Accepts an ISO date or datetime. Use instead of raw ISO strings or toLocaleDateString().
 */
export function formatDateOnly(value: string | Date | null | undefined): string {
  if (!value) return "";
  const d = typeof value === "string" ? new Date(/^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T12:00:00` : value) : value;
  if (Number.isNaN(d.getTime())) return typeof value === "string" ? value : "";
  return new Intl.DateTimeFormat(dateLocale(), { year: "numeric", month: "short", day: "numeric" }).format(d);
}

/** English numeric date order from Admin > Platform Settings (localization.date_format); set once the public settings load. */
let englishLocale: string | undefined;
export function setEnglishDateLocale(tag: string | undefined) {
  englishLocale = tag;
}

/** Accessible name of every dialog/drawer close button (PROVIDER-MB-6). */
export function closeLabel(): string {
  const lang = currentLang();
  return lang === "ar" ? "إغلاق" : lang === "he" ? "סגירה" : "Close";
}
