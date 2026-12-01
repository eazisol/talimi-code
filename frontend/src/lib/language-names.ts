/** Human-readable language name for a code ("ar" -> "Arabic"); free text the provider typed is returned unchanged. */
export function languageName(value: string, locale: string): string {
  const raw = value.trim();
  if (!raw) return raw;
  if (!/^[a-z]{2,3}(-[A-Za-z]{2,4})?$/i.test(raw)) return raw;
  try {
    return new Intl.DisplayNames([locale], { type: "language" }).of(raw) ?? raw;
  } catch {
    return raw;
  }
}

/** "Asia/Jerusalem (GMT+2)" with the offset that applies right now, not a hard-coded one. */
export function timezoneLabel(zone: string, locale: string): string {
  try {
    const offset = new Intl.DateTimeFormat(locale, { timeZone: zone, timeZoneName: "shortOffset" })
      .formatToParts(new Date())
      .find((part) => part.type === "timeZoneName")?.value;
    return offset ? `${zone} (${offset})` : zone;
  } catch {
    return zone;
  }
}
