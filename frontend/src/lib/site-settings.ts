/**
 * Public site settings (Admin > Platform Settings): brand spelling, formats, first-visit language, support details and the
 * editable website text. Loaded once from the public endpoint; every consumer falls back to the built-in wording when a value
 * is empty, so the site never shows a blank or invented text.
 */
import { useQuery } from "@tanstack/react-query";
import { apiRequest } from "@/lib/api";
import type { Lang } from "@/lib/i18n";

type PerLang = Partial<Record<Lang, string>>;

export type SiteSettings = {
  minimum_age?: number;
  support_email?: string;
  rate_chat_meetings?: boolean;
  localization?: {
    brand?: PerLang;
    default_language_mode?: "browser" | Lang;
    date_format?: "dmy" | "ymd" | "mdy";
    currency_symbol_position?: "before" | "after";
  };
  content?: { hero_subtitle?: PerLang; about_text?: PerLang; support_hours?: PerLang };
};

export function fetchSiteSettings() {
  return apiRequest<{ data: SiteSettings } | SiteSettings>("/public-settings", {
    auth: false,
  }).then((r) => ((r as { data?: SiteSettings }).data ?? (r as SiteSettings)) as SiteSettings);
}

export function useSiteSettings(): SiteSettings {
  const { data } = useQuery({
    queryKey: ["public-settings"],
    queryFn: fetchSiteSettings,
    staleTime: 60_000,
  });
  return data ?? {};
}

/** Text the administrator typed for this language, or `undefined` when they left it empty (use the built-in text). */
export function pick(map: PerLang | undefined, lang: Lang): string | undefined {
  const v = map?.[lang]?.trim();
  return v ? v : undefined;
}

export function brandName(s: SiteSettings, lang: Lang): string {
  return pick(s.localization?.brand, lang) ?? s.localization?.brand?.en ?? "Talimi";
}

/** Money text following the administrator's symbol-position setting. */
export function formatMoney(amount: number | string, s: SiteSettings, symbol = "$"): string {
  return s.localization?.currency_symbol_position === "after"
    ? `${amount}\u00A0${symbol}`
    : `${symbol}${amount}`;
}

/** BCP-47 tag for English pages from the administrator's numeric date-format setting. */
export function englishDateLocale(format?: "dmy" | "ymd" | "mdy"): string | undefined {
  if (format === "dmy") return "en-GB";
  if (format === "ymd") return "sv-SE";
  if (format === "mdy") return "en-US";
  return undefined;
}

/** The language a first-time visitor should see, from the administrator's setting and the browser. */
export function firstVisitLang(loc: SiteSettings["localization"]): Lang {
  const m = loc?.default_language_mode ?? "browser";
  if (m === "en" || m === "ar" || m === "he") return m;
  const nav = typeof navigator !== "undefined" ? (navigator.language || "en").toLowerCase() : "en";
  if (nav.startsWith("ar")) return "ar";
  if (nav.startsWith("he") || nav.startsWith("iw")) return "he";
  return "en";
}
