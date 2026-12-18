import { dateLocale } from "@/lib/i18n-lang";
/**
 * Talimi runs on Israel time. The calendar is read and written in Jerusalem
 * wall-clock time whatever the device is set to, so a student travelling — or
 * on a laptop stuck in the wrong zone — still sees the schedule everyone else
 * sees. Instants themselves are always stored and sent as UTC.
 */
export const APP_TIME_ZONE = "Asia/Jerusalem";

const partsFormatter = new Intl.DateTimeFormat("en-US", {
  timeZone: APP_TIME_ZONE,
  hour12: false,
  year: "numeric",
  month: "2-digit",
  day: "2-digit",
  hour: "2-digit",
  minute: "2-digit",
  second: "2-digit",
});

type ZonedParts = {
  year: number;
  month: number;
  day: number;
  hour: number;
  minute: number;
  second: number;
};

/** The wall-clock reading an instant has in Jerusalem. */
export function zonedParts(date: Date): ZonedParts {
  const parts: Record<string, string> = {};
  for (const part of partsFormatter.formatToParts(date)) {
    if (part.type !== "literal") parts[part.type] = part.value;
  }

  return {
    year: Number(parts.year),
    month: Number(parts.month),
    day: Number(parts.day),
    // A midnight reading comes back as "24" from some engines.
    hour: Number(parts.hour) % 24,
    minute: Number(parts.minute),
    second: Number(parts.second),
  };
}

/** `YYYY-MM-DD` for an instant, in Jerusalem. */
export function zonedDateString(date: Date) {
  const { year, month, day } = zonedParts(date);
  return `${year}-${String(month).padStart(2, "0")}-${String(day).padStart(2, "0")}`;
}

/** `HH:mm` for an instant, in Jerusalem. */
export function zonedTimeString(date: Date) {
  const { hour, minute } = zonedParts(date);
  return `${String(hour).padStart(2, "0")}:${String(minute).padStart(2, "0")}`;
}

/** Hours past midnight in Jerusalem, with minutes as a fraction — for grid rows. */
export function zonedHourFraction(date: Date) {
  const { hour, minute } = zonedParts(date);
  return hour + minute / 60;
}

/** How far Jerusalem is from UTC at a given instant, in milliseconds. */
function offsetMs(date: Date) {
  const { year, month, day, hour, minute, second } = zonedParts(date);
  return Date.UTC(year, month - 1, day, hour, minute, second) - date.getTime();
}

/**
 * Turns a Jerusalem wall-clock reading into the instant it refers to.
 *
 * The offset depends on the instant we are still solving for, so the first
 * guess is refined once. That second pass is what keeps the hour correct on the
 * two days a year the clocks move.
 */
export function zonedToInstant(dateString: string, timeString = "00:00") {
  const naive = new Date(
    `${dateString}T${timeString.length === 5 ? `${timeString}:00` : timeString}Z`,
  );
  if (Number.isNaN(naive.getTime())) return null;

  let instant = new Date(naive.getTime() - offsetMs(naive));
  instant = new Date(naive.getTime() - offsetMs(instant));

  return instant;
}

/** Midnight in Jerusalem on the day an instant falls. */
export function zonedStartOfDay(date: Date) {
  return zonedToInstant(zonedDateString(date), "00:00") ?? date;
}

/** Sunday of the Jerusalem week an instant falls in (weeks run Sunday to Saturday). */
export function zonedStartOfWeek(date: Date) {
  const midnight = zonedStartOfDay(date);
  const { year, month, day } = zonedParts(midnight);
  // getUTCDay on a UTC-noon anchor avoids any edge from the offset itself.
  const weekday = new Date(Date.UTC(year, month - 1, day, 12)).getUTCDay();
  const back = weekday;

  return (
    zonedToInstant(
      zonedDateString(new Date(midnight.getTime() + 12 * 3_600_000 - back * 86_400_000)),
      "00:00",
    ) ?? midnight
  );
}

/**
 * Same Jerusalem wall-clock time of day, `days` calendar days later.
 *
 * The date is moved on the calendar (not by 24-hour blocks): on the 25-hour day
 * the clocks go back, midnight + 24h is still that same date at 23:00, which
 * used to make the week grid show the Sunday twice.
 */
export function addZonedDays(date: Date, days: number) {
  const { year, month, day, hour, minute } = zonedParts(date);
  const moved = new Date(Date.UTC(year, month - 1, day + days, 12));
  const dateString = moved.toISOString().slice(0, 10);

  return (
    zonedToInstant(
      dateString,
      `${String(hour).padStart(2, "0")}:${String(minute).padStart(2, "0")}`,
    ) ?? new Date(date.getTime() + days * 86_400_000)
  );
}

/** Formats an instant for display, always in Jerusalem. */
export function formatZoned(date: Date, options: Intl.DateTimeFormatOptions, locale?: string) {
  return date.toLocaleString(locale ?? dateLocale(), { ...options, timeZone: APP_TIME_ZONE });
}

/** Localised city names for the zones the provider can pick (PROVIDER-SE-1). The IANA id stays the stored value. */
const ZONE_CITY: Record<string, { en: string; ar: string; he: string }> = {
  "Asia/Jerusalem": { en: "Jerusalem", ar: "القدس", he: "ירושלים" },
  "Asia/Hebron": { en: "Hebron", ar: "الخليل", he: "חברון" },
  "Asia/Amman": { en: "Amman", ar: "عمّان", he: "עמאן" },
  "Asia/Beirut": { en: "Beirut", ar: "بيروت", he: "ביירות" },
  "Asia/Dubai": { en: "Dubai", ar: "دبي", he: "דובאי" },
  "Asia/Riyadh": { en: "Riyadh", ar: "الرياض", he: "ריאד" },
  "Europe/London": { en: "London", ar: "لندن", he: "לונדון" },
  "Europe/Paris": { en: "Paris", ar: "باريس", he: "פריז" },
  "Europe/Berlin": { en: "Berlin", ar: "برلين", he: "ברלין" },
  "Europe/Istanbul": { en: "Istanbul", ar: "إسطنبول", he: "איסטנבול" },
  "America/New_York": { en: "New York", ar: "نيويورك", he: "ניו יורק" },
  "America/Chicago": { en: "Chicago", ar: "شيكاغو", he: "שיקגו" },
  "America/Los_Angeles": { en: "Los Angeles", ar: "لوس أنجلوس", he: "לוס אנג׳לס" },
  UTC: { en: "UTC", ar: "التوقيت العالمي", he: "UTC" },
};

/** "Jerusalem (GMT+2)" / "ירושלים (GMT+2)" / "القدس (GMT+2)". The offset follows DST for the given date. */
export function zoneLabel(zone: string, lang: "en" | "ar" | "he", at: Date = new Date()): string {
  const known = ZONE_CITY[zone];
  const city = known ? known[lang] : (zone.split("/").pop() ?? zone).replace(/_/g, " ");
  let offset = "";
  try {
    offset =
      new Intl.DateTimeFormat("en-US", { timeZone: zone, timeZoneName: "shortOffset" })
        .formatToParts(at)
        .find((p) => p.type === "timeZoneName")?.value ?? "";
  } catch {
    offset = "";
  }
  // Isolate the Latin offset so it does not flip next to Hebrew/Arabic text.
  return offset ? `${city} (\u2066${offset}\u2069)` : city;
}
