import { useEffect, useState } from "react";
import { Link } from "@tanstack/react-router";
import { Card } from "@/components/ui/card";
import { Video, MessageSquare, Clock, CalendarDays } from "lucide-react";
import { AVATAR_TINTS, sessionsApi, type SessionDto } from "@/lib/sessions-api";
import type { CalendarItem } from "@/lib/google-api";
import { fill, useAppT, type AppDict } from "@/lib/i18n-app";
import {
  addZonedDays,
  formatZoned,
  zonedDateString,
  zonedHourFraction,
  zonedStartOfWeek,
  zonedToInstant,
} from "@/lib/timezone";

const DEFAULT_START_HOUR = 8;
const DEFAULT_END_HOUR = 20; // exclusive
const rowHeight = 56;

function fmtHour(t: AppDict, h: number) {
  const suffix = h >= 12 ? t.calendar.pm : t.calendar.am;
  const hour = h % 12 === 0 ? 12 : h % 12;
  return `${hour} ${suffix}`;
}

/**
 * The moment a click landed on: the cell's hour in Jerusalem, snapped to the
 * nearer half hour. The grid is drawn in Israel time, so the instant it hands
 * back has to be built from that wall clock rather than the device's.
 */
function slotStart(day: Date, hour: number, offsetY?: number) {
  const minutes = (offsetY ?? 0) >= rowHeight / 2 ? 30 : 0;
  const time = `${String(hour).padStart(2, "0")}:${String(minutes).padStart(2, "0")}`;

  return zonedToInstant(zonedDateString(day), time) ?? day;
}

function slotLabel(day: Date, hour: number) {
  return formatZoned(slotStart(day, hour), {
    weekday: "long",
    month: "short",
    day: "numeric",
    hour: "numeric",
    minute: "2-digit",
  });
}

type Segment = {
  item: CalendarItem;
  dayIdx: number;
  startHour: number;
  duration: number;
  color: string;
};

/**
 * Side-by-side lanes for blocks that overlap in time on the same day, so two
 * events at 10:00 are both readable instead of one hiding the other.
 */
function layoutLanes(segments: Segment[]): (Segment & { lane: number; lanes: number })[] {
  const out: (Segment & { lane: number; lanes: number })[] = [];
  const dayIndexes = Array.from(new Set(segments.map((p) => p.dayIdx)));

  for (const dayIdx of dayIndexes) {
    const day = segments
      .filter((p) => p.dayIdx === dayIdx)
      .sort((x, y) => x.startHour - y.startHour || y.duration - x.duration);
    let cluster: (Segment & { lane: number; lanes: number })[] = [];
    let clusterEnd = -1;
    const laneEnds: number[] = [];

    const flush = () => {
      for (const member of cluster) member.lanes = laneEnds.length;
      out.push(...cluster);
      cluster = [];
      laneEnds.length = 0;
    };

    for (const seg of day) {
      if (cluster.length > 0 && seg.startHour >= clusterEnd) flush();
      let lane = laneEnds.findIndex((end) => end <= seg.startHour);
      if (lane === -1) lane = laneEnds.length;
      laneEnds[lane] = seg.startHour + seg.duration;
      clusterEnd = Math.max(clusterEnd, seg.startHour + seg.duration);
      if (cluster.length === 0) clusterEnd = seg.startHour + seg.duration;
      cluster.push({ ...seg, lane, lanes: 1 });
    }
    flush();
  }

  return out;
}

export function SessionCalendar({
  weekStart,
  dayCount = 7,
  sessions = [],
  items,
  onSelectItem,
  onSelectSlot,
}: {
  weekStart: Date;
  /** How many days the grid spans — 7 for a week, more for a custom range. */
  dayCount?: number;
  sessions?: SessionDto[];
  items?: CalendarItem[];
  /** Makes blocks clickable, e.g. to open an event the student added. */
  onSelectItem?: (item: CalendarItem) => void;
  /** Makes empty time cells clickable, handing back the moment that was clicked. */
  onSelectSlot?: (start: Date) => void;
}) {
  const { t } = useAppT();
  const days = Array.from({ length: dayCount }).map((_, i) => addZonedDays(weekStart, i));
  const gridColumns = `64px repeat(${dayCount}, 1fr)`;
  const minWidth = 64 + dayCount * 115;

  const calendarItems: CalendarItem[] =
    items ??
    sessions.map((session) => ({
      id: `session-${session.id}`,
      source: "session",
      title: session.topic || t.calendar.session,
      starts_at: session.scheduled_at,
      ends_at: new Date(
        new Date(session.scheduled_at).getTime() + (session.duration_minutes || 60) * 60_000,
      ).toISOString(),
      is_all_day: false,
      status: session.status,
      session_type: session.type,
      counterpart_name: session.mentor?.name ?? session.student?.name ?? null,
    }));

  const colorFor = (item: CalendarItem, i: number) =>
    item.source === "google"
      ? "bg-muted-foreground"
      : item.source === "event"
        ? "bg-gradient-brand"
        : AVATAR_TINTS[i % AVATAR_TINTS.length];

  // One block per item per visible day: an item that crosses midnight (or an
  // all-day event that covers several days) is drawn on every day it touches,
  // and is clamped to the day so it can never spill out of its column.
  const segments = calendarItems.flatMap((item, i) => {
    const start = new Date(item.starts_at);
    const end = new Date(item.ends_at);
    const lastInstant = end.getTime() > start.getTime() ? new Date(end.getTime() - 1000) : start;

    return days.flatMap((day, dayIdx) => {
      const dayKey = zonedDateString(day);

      if (item.is_all_day) {
        if (dayKey < zonedDateString(start) || dayKey > zonedDateString(lastInstant)) return [];
        return [
          { item, dayIdx, startHour: DEFAULT_START_HOUR, duration: 0.75, color: colorFor(item, i) },
        ];
      }

      const nextDay = addZonedDays(day, 1);
      const overlaps =
        start.getTime() < nextDay.getTime() && lastInstant.getTime() >= day.getTime();
      if (!overlaps) return [];

      const startHour = start.getTime() < day.getTime() ? 0 : zonedHourFraction(start);
      const endHour = end.getTime() >= nextDay.getTime() ? 24 : zonedHourFraction(end);
      const duration = Math.min(Math.max(0.5, endHour - startHour), Math.max(0.25, 24 - startHour));

      return [{ item, dayIdx, startHour, duration, color: colorFor(item, i) }];
    });
  });

  // Widen the visible hour range so no session is ever hidden.
  const minHour = Math.min(DEFAULT_START_HOUR, ...segments.map((p) => Math.floor(p.startHour)));
  const maxHour = Math.max(
    DEFAULT_END_HOUR,
    ...segments.map((p) => Math.ceil(p.startHour + p.duration)),
  );
  const HOURS: number[] = [];
  for (let h = minHour; h < maxHour; h++) HOURS.push(h);

  const placed = layoutLanes(segments);
  const today = zonedDateString(new Date());

  return (
    <Card className="overflow-x-auto border-border/70 p-0 shadow-soft">
      <div style={{ minWidth }}>
        <div
          className="grid border-b border-border/70"
          style={{ gridTemplateColumns: gridColumns }}
        >
          <div />
          {days.map((d) => (
            <div
              key={d.toISOString()}
              data-testid="calendar-day-header"
              data-date={zonedDateString(d)}
              aria-current={zonedDateString(d) === today ? "date" : undefined}
              className={`border-s border-border/70 py-3 text-center ${zonedDateString(d) === today ? "bg-primary/5" : ""}`}
            >
              <p className="text-sm font-semibold">{formatZoned(d, { weekday: "short" })}</p>
              <p className="text-xs text-muted-foreground">
                {formatZoned(d, { month: "short", day: "numeric" })}
              </p>
            </div>
          ))}
        </div>
        <div className="grid" style={{ gridTemplateColumns: gridColumns }}>
          <div>
            {HOURS.map((h) => (
              <div
                key={h}
                className="h-14 border-b border-border/50 pe-2 pt-1 text-end text-xs text-muted-foreground"
              >
                {fmtHour(t, h)}
              </div>
            ))}
          </div>
          {days.map((day, dayIdx) => (
            <div
              key={dayIdx}
              className={`relative border-s border-border/70 ${zonedDateString(day) === today ? "bg-primary/5" : ""}`}
            >
              {HOURS.map((h) => (
                <div
                  key={h}
                  role={onSelectSlot ? "button" : undefined}
                  tabIndex={onSelectSlot ? 0 : undefined}
                  aria-label={
                    onSelectSlot
                      ? fill(t.calendar.addEventAt, { when: slotLabel(day, h) })
                      : undefined
                  }
                  // The click's position inside the cell picks the half hour, so
                  // dropping an event at half past does not need a second edit.
                  onClick={
                    onSelectSlot
                      ? (clickEvent) =>
                          onSelectSlot(slotStart(day, h, clickEvent.nativeEvent.offsetY))
                      : undefined
                  }
                  onKeyDown={
                    onSelectSlot
                      ? (keyEvent) => {
                          if (keyEvent.key === "Enter" || keyEvent.key === " ") {
                            keyEvent.preventDefault();
                            onSelectSlot(slotStart(day, h));
                          }
                        }
                      : undefined
                  }
                  className={`h-14 border-b border-border/50 ${
                    onSelectSlot
                      ? "cursor-pointer transition-colors hover:bg-secondary/70 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-ring"
                      : ""
                  }`}
                />
              ))}
              {placed
                .filter((p) => p.dayIdx === dayIdx)
                .map(({ item, startHour, duration, color, lane, lanes }) => {
                  const clickable = Boolean(onSelectItem) && item.source === "event";

                  return (
                    <div
                      key={`${item.id}-${dayIdx}`}
                      data-testid="calendar-block"
                      data-source={item.source}
                      role={clickable ? "button" : undefined}
                      tabIndex={clickable ? 0 : undefined}
                      onClick={clickable ? () => onSelectItem?.(item) : undefined}
                      onKeyDown={
                        clickable
                          ? (keyEvent) => {
                              if (keyEvent.key === "Enter" || keyEvent.key === " ") {
                                keyEvent.preventDefault();
                                onSelectItem?.(item);
                              }
                            }
                          : undefined
                      }
                      className={`absolute overflow-hidden rounded-lg ${color} p-2 text-primary-foreground shadow-soft ${
                        clickable
                          ? "cursor-pointer transition-transform hover:scale-[1.02] focus:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                          : ""
                      }`}
                      style={{
                        top: (startHour - minHour) * rowHeight + 2,
                        height: duration * rowHeight - 6,
                        insetInlineStart: `calc(${lane} * 100% / ${lanes} + 4px)`,
                        width: `calc(100% / ${lanes} - 8px)`,
                      }}
                    >
                      <div className="flex items-center gap-1 text-[11px] font-semibold">
                        {item.source === "event" ? (
                          <CalendarDays className="h-3 w-3" />
                        ) : item.session_type === "zoom" ? (
                          <Video className="h-3 w-3" />
                        ) : item.session_type === "chat" ? (
                          <MessageSquare className="h-3 w-3" />
                        ) : (
                          <Clock className="h-3 w-3" />
                        )}
                        <span className="truncate">{item.title}</span>
                      </div>
                      {item.counterpart_name && (
                        <p className="truncate text-[10px] opacity-90">{item.counterpart_name}</p>
                      )}
                      <p className="mt-0.5 inline-flex items-center gap-1 text-[10px] opacity-90">
                        <Clock className="h-2.5 w-2.5" />
                        {item.is_all_day
                          ? t.calendar.allDay
                          : formatZoned(new Date(item.starts_at), {
                              hour: "numeric",
                              minute: "2-digit",
                            })}
                      </p>
                    </div>
                  );
                })}
            </div>
          ))}
        </div>
      </div>
    </Card>
  );
}

/** Self-loading week view of the student's upcoming sessions. */
export function UpcomingSessionsCalendar() {
  const { t } = useAppT();
  const [sessions, setSessions] = useState<SessionDto[]>([]);

  useEffect(() => {
    let active = true;
    sessionsApi
      .list({ scope: "student", upcoming: true })
      .then((data) => {
        if (active) setSessions(data);
      })
      .catch(() => {
        if (active) setSessions([]);
      });
    return () => {
      active = false;
    };
  }, []);

  const weekStart = zonedStartOfWeek(new Date());

  if (sessions.length === 0) {
    return (
      <Card className="flex flex-col items-center gap-2 border-dashed p-8 text-center">
        <CalendarDays className="h-6 w-6 text-primary" />
        <p className="text-sm font-semibold">{t.student.noSessionsTitle}</p>
        <p className="max-w-md text-sm text-muted-foreground">
          {t.student.noSessionsBody}{" "}
          <Link to="/calendar" className="font-medium text-primary hover:underline">
            {t.student.connectCalendar}
          </Link>{" "}
          {t.student.noSessionsTail}
        </p>
      </Card>
    );
  }

  return <SessionCalendar weekStart={weekStart} sessions={sessions} />;
}
