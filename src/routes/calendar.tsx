import { useEffect, useMemo, useState } from "react";
import { createFileRoute, Link } from "@tanstack/react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { SessionCalendar } from "@/components/app/SessionCalendar";
import { GoogleCalendarCard } from "@/components/app/GoogleCalendarCard";
import { ChevronLeft, ChevronRight, CalendarDays, Loader2, Plus, RefreshCw, X } from "lucide-react";
import { ApiError } from "@/lib/api";
import {
  calendarApi,
  connectGoogleCalendar,
  type CalendarEventInput,
  type CalendarItem,
} from "@/lib/google-api";
import { CalendarEventDetails, CalendarEventDialog } from "@/components/app/CalendarEventDialog";
import { fill, useAppT, errorMessage, tx } from "@/lib/i18n-app";
import {
  APP_TIME_ZONE,
  addZonedDays,
  formatZoned,
  zonedDateString,
  zonedStartOfWeek,
  zonedToInstant,
} from "@/lib/timezone";

export const Route = createFileRoute("/calendar")({
  head: () => ({
    meta: [
      { title: "Calendar — Talimi" },
      { name: "description", content: "Your weekly calendar of upcoming sessions with providers." },
      { property: "og:title", content: "Calendar — Talimi" },
      { property: "og:description", content: "See every booked session in one weekly view." },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: CalendarPage,
});

// The whole calendar is drawn in Israel time, so the week it shows and the
// range it asks the API for are Jerusalem days, not the device's.
const startOfWeek = zonedStartOfWeek;
const localDate = zonedDateString;

function CalendarPage() {
  const [offset, setOffset] = useState(0);
  // Custom from/to range (Jerusalem date strings). When set, the grid spans
  // those dates instead of a single week.
  const [rangeFrom, setRangeFrom] = useState<string | null>(null);
  const [rangeTo, setRangeTo] = useState<string | null>(null);
  const [connecting, setConnecting] = useState(false);
  const [eventFormOpen, setEventFormOpen] = useState(false);
  const [editing, setEditing] = useState<CalendarItem | null>(null);
  const [slotStart, setSlotStart] = useState<string | null>(null);
  const [selected, setSelected] = useState<CalendarItem | null>(null);
  const queryClient = useQueryClient();
  const { t } = useAppT();

  const refreshItems = () => {
    void queryClient.invalidateQueries({ queryKey: ["calendar", "items"] });
  };

  /** A save that lands but fails to reach Google is a success with a caveat. */
  const reportSaved = (message: string, warning?: string) => {
    if (warning) toast.warning(message, { description: warning });
    else toast.success(message);
  };

  const saveEvent = useMutation({
    mutationFn: ({ input, id }: { input: CalendarEventInput; id?: number }) =>
      id ? calendarApi.updateEvent(id, input) : calendarApi.createEvent(input),
    onSuccess: (result, variables) => {
      reportSaved(
        variables.id ? t.calendar.eventUpdated : t.calendar.eventAdded,
        result.google_warning,
      );
      setEventFormOpen(false);
      setEditing(null);
      refreshItems();
    },
    onError: (cause) => toast.error(errorMessage(cause, t.calendar.eventSaveFailed)),
  });

  const removeEvent = useMutation({
    mutationFn: (id: number) => calendarApi.deleteEvent(id),
    onSuccess: (result) => {
      reportSaved(t.calendar.eventRemoved, result.google_warning);
      setSelected(null);
      refreshItems();
    },
    onError: (cause) => toast.error(errorMessage(cause, t.calendar.eventRemoveFailed)),
  });

  const { data: calendarStatus } = useQuery({
    queryKey: ["calendar", "status"],
    queryFn: calendarApi.status,
    // Keep the connection state close to live while the page is open.
    refetchInterval: 60_000,
    refetchOnWindowFocus: true,
  });

  const syncCalendar = useMutation({
    mutationFn: calendarApi.sync,
    onSuccess: (data) => {
      const { pushed, removed, busy, queued } = data.result;

      // A time-boxed run hands the remainder to the queue rather than holding
      // the request open long enough for the gateway to time out.
      if (queued) {
        toast.success(t.googleCalendar.syncQueued, {
          description: t.googleCalendar.syncQueuedBody,
        });
      } else {
        toast.success(t.calendar.synced, {
          description: fill(t.googleCalendar.syncDescription, {
            sessions: fill(
              pushed === 1 ? t.googleCalendar.sessionOne : t.googleCalendar.sessionMany,
              { count: pushed },
            ),
            removed,
            busy: fill(busy === 1 ? t.googleCalendar.busyOne : t.googleCalendar.busyMany, {
              count: busy,
            }),
          }),
        });
      }
      void queryClient.invalidateQueries({ queryKey: ["calendar", "status"] });
      void queryClient.invalidateQueries({ queryKey: ["calendar", "items"] });
    },
    onError: (cause) => {
      // The Google grant is gone: refresh the status so the button offers a reconnect.
      if (cause instanceof ApiError && cause.code === "GOOGLE_CALENDAR_REAUTH_REQUIRED") {
        void queryClient.invalidateQueries({ queryKey: ["calendar", "status"] });
      }
      toast.error(errorMessage(cause, t.calendar.syncFailed));
    },
  });

  /** A quiet two-way sync used by the background timer — no toasts. */
  const backgroundSync = useMutation({
    mutationFn: calendarApi.sync,
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["calendar", "status"] });
      void queryClient.invalidateQueries({ queryKey: ["calendar", "items"] });
    },
    onError: () => {
      void queryClient.invalidateQueries({ queryKey: ["calendar", "status"] });
    },
  });

  const lastSyncedAt = calendarStatus?.last_synced_at ?? null;
  const connected = calendarStatus?.connected ?? false;
  const syncAgeMs = lastSyncedAt ? Date.now() - new Date(lastSyncedAt).getTime() : Infinity;
  // Anything older than this is treated as "not synced" and the page asks for a press.
  const STALE_MS = 15 * 60_000;
  const needsSync = !connected || syncAgeMs > STALE_MS;

  // Push and pull every couple of minutes so both calendars stay in step while
  // the page is open, instead of only when someone remembers to press sync.
  const runBackgroundSync = backgroundSync.mutate;
  useEffect(() => {
    if (!connected) return;
    const id = window.setInterval(() => runBackgroundSync(), 120_000);
    return () => window.clearInterval(id);
  }, [connected, runBackgroundSync]);

  async function handleSyncClick() {
    if (calendarStatus?.connected) {
      syncCalendar.mutate();
      return;
    }
    setConnecting(true);
    try {
      await connectGoogleCalendar();
      void queryClient.invalidateQueries({ queryKey: ["calendar", "status"] });
      syncCalendar.mutate();
    } catch (cause) {
      toast.error(errorMessage(cause, t.calendar.connectFailed));
    } finally {
      setConnecting(false);
    }
  }

  const rangeStart = useMemo(
    () => (rangeFrom ? zonedToInstant(rangeFrom, "00:00") : null),
    [rangeFrom],
  );

  // In range mode the grid spans from→to (1–31 days); otherwise it's a week.
  const span = useMemo(() => {
    if (!rangeStart || !rangeTo) return 7;
    const end = zonedToInstant(rangeTo, "00:00");
    if (!end) return 7;
    const days = Math.round((end.getTime() - rangeStart.getTime()) / 86_400_000) + 1;
    return Math.min(31, Math.max(1, days));
  }, [rangeStart, rangeTo]);

  const weekStart = useMemo(
    () => addZonedDays(rangeStart ?? startOfWeek(new Date()), offset * span),
    [rangeStart, offset, span],
  );

  const weekEnd = useMemo(() => addZonedDays(weekStart, span - 1), [weekStart, span]);

  const {
    data: calendarItems = [],
    isLoading: loading,
    error: itemsError,
  } = useQuery({
    queryKey: ["calendar", "items", localDate(weekStart), localDate(weekEnd)],
    queryFn: () => calendarApi.items(localDate(weekStart), localDate(weekEnd)),
    // Near-live view: refresh while open and whenever the tab regains focus.
    refetchInterval: 30_000,
    refetchOnWindowFocus: true,
  });

  const error = itemsError ? errorMessage(itemsError, t.calendar.loadFailed) : "";

  const label = `${formatZoned(weekStart, { month: "short", day: "numeric" })} – ${formatZoned(weekEnd, { month: "short", day: "numeric", year: "numeric" })}`;

  return (
    <AppShell title={t.calendar.pageTitle} activeLabel="Calendar">
      <GoogleCalendarCard role="student" showDescription={false} />

      <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 className="font-display text-2xl font-bold">{t.calendar.itemsTitle}</h2>
          <p className="mt-1 text-muted-foreground">{t.calendar.itemsBodyWithEvents}</p>
          <p className="mt-1 text-xs text-muted-foreground">
            {fill(t.calendar.shownInTimeZone, {
              zone: tx(APP_TIME_ZONE.split("/")[1].replace("_", " ")),
            })}
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-2 text-sm font-medium">
          <Button
            variant="brand"
            size="sm"
            className="h-8 gap-1.5"
            data-testid="calendar-add-event"
            onClick={() => {
              setEditing(null);
              setSlotStart(null);
              setEventFormOpen(true);
            }}
          >
            <Plus className="h-4 w-4" />
            {t.calendar.addEvent}
          </Button>
          <div className="flex items-center gap-1.5">
            <input
              type="date"
              value={rangeFrom ?? ""}
              aria-label={t.calendar.fromDate}
              onChange={(e) => {
                const value = e.target.value || null;
                setRangeFrom(value);
                setOffset(0);
                if (value && rangeTo && rangeTo < value) setRangeTo(value);
              }}
              className="h-8 rounded-md border border-input bg-background px-2 text-sm"
            />
            <span className="text-muted-foreground">–</span>
            <input
              type="date"
              value={rangeTo ?? ""}
              min={rangeFrom ?? undefined}
              aria-label={t.calendar.toDate}
              onChange={(e) => {
                setRangeTo(e.target.value || null);
                setOffset(0);
              }}
              className="h-8 rounded-md border border-input bg-background px-2 text-sm"
            />
            {rangeFrom && (
              <Button
                variant="ghost"
                size="icon"
                className="h-8 w-8"
                aria-label={t.calendar.clearRange}
                title={t.calendar.clearRange}
                onClick={() => {
                  setRangeFrom(null);
                  setRangeTo(null);
                  setOffset(0);
                }}
              >
                <X className="h-4 w-4" />
              </Button>
            )}
          </div>
          <Button
            variant="outline"
            size="icon"
            className="h-8 w-8"
            onClick={() => setOffset((o) => o - 1)}
            aria-label={t.calendar.prevWeek}
          >
            <ChevronLeft className="h-4 w-4 rtl:rotate-180" />
          </Button>
          <span className="inline-flex items-center gap-1.5" data-testid="calendar-range-label">
            <CalendarDays className="h-4 w-4 text-primary" /> {label}
          </span>
          <Button
            variant="outline"
            size="sm"
            className="h-8"
            data-testid="calendar-today"
            onClick={() => {
              setRangeFrom(null);
              setRangeTo(null);
              setOffset(0);
            }}
          >
            {t.calendarB4.today}
          </Button>
          <Button
            variant="outline"
            size="icon"
            className="h-8 w-8"
            onClick={() => setOffset((o) => o + 1)}
            aria-label={t.calendar.nextWeek}
          >
            <ChevronRight className="h-4 w-4 rtl:rotate-180" />
          </Button>
        </div>
      </div>

      {needsSync && (
        // The week grid always shows Talimi's own events and bookings. Google
        // events only appear after a sync, so say so without hiding the grid.
        <Card
          data-testid="calendar-sync-banner"
          className="mb-4 flex flex-col gap-3 border-border/70 p-4 shadow-soft sm:flex-row sm:items-center"
        >
          <CalendarDays className="h-6 w-6 shrink-0 text-primary" />
          <div className="min-w-0 flex-1">
            <h3 className="text-sm font-semibold">{t.calendar.gateTitle}</h3>
            <p className="text-sm text-muted-foreground">
              {connected ? t.calendar.gateBodyStale : t.calendar.gateBodyDisconnected}
            </p>
          </div>
          <Button
            variant="brand"
            size="sm"
            className="gap-1.5"
            disabled={syncCalendar.isPending || connecting}
            onClick={() => void handleSyncClick()}
          >
            {syncCalendar.isPending || connecting ? (
              <Loader2 className="h-4 w-4 animate-spin" />
            ) : (
              <RefreshCw className="h-4 w-4" />
            )}
            {connected ? t.calendar.gateSync : t.calendar.gateConnect}
          </Button>
        </Card>
      )}
      <div data-testid="calendar-grid-area">
        {loading && (
          <div className="grid place-items-center py-16 text-muted-foreground">
            <Loader2 className="h-6 w-6 animate-spin" />
          </div>
        )}
        {!loading && error && (
          <Card className="border-destructive/40 p-6 text-sm text-destructive">{error}</Card>
        )}
        {!loading && !error && (
          <SessionCalendar
            weekStart={weekStart}
            dayCount={span}
            items={calendarItems}
            onSelectItem={setSelected}
            onSelectSlot={(start) => {
              setEditing(null);
              setSlotStart(start.toISOString());
              setEventFormOpen(true);
            }}
          />
        )}
      </div>

      <div className="mt-4 flex justify-end">
        <Button asChild variant="soft" size="sm">
          <Link to="/mentors">{t.calendar.bookSession}</Link>
        </Button>
      </div>

      <CalendarEventDialog
        open={eventFormOpen}
        onOpenChange={(open) => {
          setEventFormOpen(open);
          if (!open) setEditing(null);
        }}
        editing={editing}
        initialStart={slotStart}
        saving={saveEvent.isPending}
        onSave={(input, id) => saveEvent.mutate({ input, id })}
      />

      <CalendarEventDetails
        item={selected}
        deleting={removeEvent.isPending}
        onOpenChange={(open) => {
          if (!open) setSelected(null);
        }}
        onEdit={() => {
          setEditing(selected);
          setSlotStart(null);
          setSelected(null);
          setEventFormOpen(true);
        }}
        onDelete={() => {
          if (selected?.event_id) removeEvent.mutate(selected.event_id);
        }}
      />
    </AppShell>
  );
}
