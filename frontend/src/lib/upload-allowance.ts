import { dateLocale } from "@/lib/i18n-lang";
import { fill, useAppT } from "@/lib/i18n-app";

export type UploadUsage = {
  mode?: "weekly" | "monthly";
  uploads_used: number;
  uploads_limit: number | null;
  remaining?: number | null;
  period_start?: string;
  renews_at?: string | null;
  timezone?: string;
  max_lecture_minutes?: number | null;
};

/** What the dashboard, subscription page and recording page show about the student's upload allowance. */
export function useUploadAllowance(usage: UploadUsage | null | undefined) {
  const { t } = useAppT();
  const q = t.uploadQuota;

  if (!usage) {
    return { available: false as const, text: q.unavailable };
  }

  const weekly = usage.mode === "weekly";
  const limit =
    usage.uploads_limit !== null && usage.uploads_limit >= 0 ? usage.uploads_limit : null;
  const used = usage.uploads_used;
  // The API reports "unlimited" as a huge remaining number; never show that.
  const left = limit === null ? null : Math.max(0, limit - used);
  const percent = limit ? Math.min(100, Math.round((used / limit) * 100)) : 0;

  const renewsDate = usage.renews_at
    ? new Intl.DateTimeFormat(dateLocale(), {
        dateStyle: "medium",
        timeZone: usage.timezone || undefined,
      }).format(new Date(usage.renews_at))
    : null;

  const text =
    limit === null
      ? fill(q.unlimited, { used })
      : fill(weekly ? q.weeklyUsed : q.monthlyUsed, { used, limit });

  const remainingText =
    left === null
      ? null
      : left === 0
        ? q.noneLeft
        : left === 1
          ? q.remainingOne
          : fill(q.remaining, { count: left });

  return {
    available: true as const,
    weekly,
    heading: weekly ? q.weeklyHeading : q.monthlyHeading,
    text,
    used,
    limit,
    left,
    percent,
    remainingText,
    renewsText: renewsDate ? fill(q.renewsOn, { date: renewsDate }) : null,
    exhaustedText:
      left === 0 && limit !== null && renewsDate
        ? fill(q.exhausted, { limit, date: renewsDate })
        : null,
    maxLengthText:
      usage.max_lecture_minutes && usage.max_lecture_minutes > 0
        ? fill(q.maxLength, { minutes: usage.max_lecture_minutes })
        : null,
  };
}
