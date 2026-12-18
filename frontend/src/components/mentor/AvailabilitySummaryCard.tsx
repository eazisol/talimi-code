import { useQuery } from "@tanstack/react-query";
import { CalendarClock, CalendarOff } from "lucide-react";

import { Card } from "@/components/ui/card";
import { mentorApi } from "@/lib/mentor-api";
import { useAppT } from "@/lib/i18n-app";
import { formatDateOnly } from "@/lib/i18n-lang";

const TEXT = {
  en: { title: "Weekly availability", none: "No availability set yet.", blocked: "Days off", zone: "Times shown in" },
  ar: { title: "الأوقات المتاحة أسبوعيًا", none: "لم تُحدَّد أوقات متاحة بعد.", blocked: "أيام الإجازة", zone: "الأوقات بتوقيت" },
  he: { title: "זמינות שבועית", none: "טרם הוגדרה זמינות.", blocked: "ימי חופש", zone: "השעות לפי אזור" },
} as const;

/** PROVIDER-X-6: the public-profile preview shows the same weekly hours and days off the provider edits in Settings. */
export function AvailabilitySummaryCard({ timezone }: { timezone?: string | null }) {
  const { t, lang } = useAppT();
  const x = TEXT[lang as keyof typeof TEXT] ?? TEXT.en;
  const days = t.mentorB5.availability.weekdays;
  const q = useQuery({ queryKey: ["mentor", "my-availability"], queryFn: mentorApi.myAvailability });
  const rules = q.data?.data ?? [];
  const today = new Date().toISOString().slice(0, 10);
  const off = (q.data?.exceptions ?? []).filter((e) => e.is_blocked && String(e.date).slice(0, 10) >= today);
  const hhmm = (v: string) => v.slice(0, 5);
  return (
    <Card className="mt-6 border-border/70 p-5 shadow-soft" data-testid="public-availability">
      <h3 className="flex items-center gap-2 font-bold">
        <CalendarClock className="h-4 w-4 text-primary" /> {x.title}
      </h3>
      {rules.length === 0 ? (
        <p className="mt-3 text-sm text-muted-foreground">{x.none}</p>
      ) : (
        <ul className="mt-3 space-y-1.5 text-sm">
          {[...rules]
            .sort((a, b) => a.weekday - b.weekday || a.start_time.localeCompare(b.start_time))
            .map((r) => (
              <li key={r.id} className="flex items-center justify-between gap-3">
                <span className="font-medium">{days[r.weekday]}</span>
                <span dir="ltr" className="text-muted-foreground">
                  {hhmm(r.start_time)}–{hhmm(r.end_time)}
                </span>
              </li>
            ))}
        </ul>
      )}
      {timezone ? <p className="mt-2 text-xs text-muted-foreground">{x.zone}: {timezone}</p> : null}
      {off.length > 0 && (
        <div className="mt-4">
          <p className="flex items-center gap-1.5 text-sm font-semibold">
            <CalendarOff className="h-4 w-4" /> {x.blocked}
          </p>
          <p className="mt-1 text-xs text-muted-foreground">
            {off.slice(0, 12).map((e) => formatDateOnly(String(e.date).slice(0, 10))).join(" · ")}
          </p>
        </div>
      )}
    </Card>
  );
}
