import { dateLocale } from "@/lib/i18n-lang";
import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { CalendarCheck, CalendarX, Loader2, RefreshCw } from "lucide-react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { ApiError } from "@/lib/api";
import { calendarApi, connectGoogleCalendar } from "@/lib/google-api";
import { fill, useAppT, type AppDict, errorMessage } from "@/lib/i18n-app";

function syncedLabel(t: AppDict, iso: string | null) {
  if (!iso) return t.googleCalendar.notSynced;
  const diff = Date.now() - new Date(iso).getTime();
  const minute = 60_000;
  if (diff < minute) return t.googleCalendar.syncedJustNow;
  if (diff < 60 * minute)
    return fill(t.googleCalendar.syncedMinutes, { count: Math.floor(diff / minute) });
  if (diff < 24 * 60 * minute)
    return fill(t.googleCalendar.syncedHours, { count: Math.floor(diff / (60 * minute)) });
  return fill(t.googleCalendar.syncedOn, {
    date: new Date(iso).toLocaleDateString(dateLocale(), { month: "short", day: "numeric" }),
  });
}

function countLabel(t: AppDict, kind: "session" | "busy", count: number) {
  const one = kind === "session" ? t.googleCalendar.sessionOne : t.googleCalendar.busyOne;
  const many = kind === "session" ? t.googleCalendar.sessionMany : t.googleCalendar.busyMany;
  return fill(count === 1 ? one : many, { count });
}

/**
 * Connect / sync control for the two-way Google Calendar integration.
 * `role` only changes the wording — mentors care about busy times being
 * respected, students about their bookings showing up.
 */
export function GoogleCalendarCard({
  role = "student",
  showDescription = true,
}: {
  role?: "student" | "mentor";
  showDescription?: boolean;
}) {
  const queryClient = useQueryClient();
  const { t } = useAppT();
  const [connecting, setConnecting] = useState(false);

  const { data, isLoading } = useQuery({
    queryKey: ["calendar", "status"],
    queryFn: calendarApi.status,
  });

  const invalidate = () => {
    void queryClient.invalidateQueries({ queryKey: ["calendar", "status"] });
  };

  const sync = useMutation({
    mutationFn: calendarApi.sync,
    onSuccess: (result) => {
      const { pushed, removed, busy, queued } = result.result;

      // A big calendar is finished on the queue rather than holding the request open.
      if (queued) {
        toast.success(t.googleCalendar.syncQueued, {
          description: t.googleCalendar.syncQueuedBody,
        });
      } else {
        toast.success(t.googleCalendar.synced, {
          description: fill(t.googleCalendar.syncDescription, {
            sessions: countLabel(t, "session", pushed),
            removed,
            busy: countLabel(t, "busy", busy),
          }),
        });
      }
      invalidate();
    },
    onError: (cause) => {
      // The Google grant is gone, so re-read the status and let the card offer
      // "Connect" instead of pretending it is still linked.
      if (cause instanceof ApiError && cause.code === "GOOGLE_CALENDAR_REAUTH_REQUIRED") {
        invalidate();
      }
      toast.error(errorMessage(cause, t.googleCalendar.syncFailed));
    },
  });

  async function connect() {
    setConnecting(true);
    try {
      await connectGoogleCalendar();
      toast.success(t.googleCalendar.connected, { description: t.googleCalendar.connectedBody });
      invalidate();
    } catch (cause) {
      toast.error(errorMessage(cause, t.googleCalendar.connectFailed));
    } finally {
      setConnecting(false);
    }
  }

  if (isLoading) {
    return (
      <Card className="mb-5 grid place-items-center border-border/70 p-6 text-muted-foreground shadow-soft">
        <Loader2 className="h-5 w-5 animate-spin" />
      </Card>
    );
  }

  const connected = data?.connected ?? false;
  const months = data?.window.months_behind ?? 1;
  const ahead = data?.window.months_ahead ?? 1;

  return (
    <Card className="mb-5 flex flex-col gap-4 border-border/70 p-5 shadow-soft sm:flex-row sm:items-center">
      <div
        className={`grid h-11 w-11 shrink-0 place-items-center rounded-xl ${
          connected ? "bg-primary text-primary-foreground" : "bg-secondary text-muted-foreground"
        }`}
      >
        {connected ? <CalendarCheck className="h-5 w-5" /> : <CalendarX className="h-5 w-5" />}
      </div>

      <div className="min-w-0 flex-1">
        <div className="flex flex-wrap items-center gap-2">
          <h3 className="font-semibold">{t.googleCalendar.title}</h3>
          <Badge
            variant={connected ? "default" : "secondary"}
            data-testid="gcal-status"
            data-connected={connected}
          >
            {connected ? t.googleCalendar.statusConnected : t.googleCalendar.statusNotConnected}
          </Badge>
          {connected && (
            <span className="text-xs text-muted-foreground">
              {syncedLabel(t, data?.last_synced_at ?? null)}
            </span>
          )}
          {connected && data?.email && (
            <span className="text-xs text-muted-foreground" data-testid="google-account-email">
              {fill(t.calendarB4.connectedAs, { email: data.email })}
            </span>
          )}
        </div>

        {showDescription && (
          <p className="mt-1 text-sm text-muted-foreground">
            {connected ? (
              <>
                {fill(t.googleCalendar.syncWindow, { behind: months, ahead })}{" "}
                {role === "mentor" ? t.googleCalendar.mentorNote : t.googleCalendar.studentNote}
              </>
            ) : role === "mentor" ? (
              t.googleCalendar.connectPromptMentor
            ) : (
              t.googleCalendar.connectPrompt
            )}
          </p>
        )}

        {connected && (
          <Button
            variant="outline"
            size="sm"
            className="mt-2 h-7 gap-1.5 self-start text-xs"
            disabled={sync.isPending}
            data-testid="gcal-sync"
            onClick={() => sync.mutate()}
          >
            {sync.isPending ? (
              <Loader2 className="h-3 w-3 animate-spin" />
            ) : (
              <RefreshCw className="h-3 w-3" />
            )}
            {t.googleCalendar.syncNow}
          </Button>
        )}
      </div>

      <div className="flex shrink-0 flex-wrap gap-2">
        {!connected && (
          <Button
            variant="brand"
            size="sm"
            className="gap-1.5"
            disabled={connecting}
            data-testid="gcal-connect"
            onClick={() => void connect()}
          >
            {connecting && <Loader2 className="h-4 w-4 animate-spin" />}
            {t.googleCalendar.connect}
          </Button>
        )}
      </div>
    </Card>
  );
}
