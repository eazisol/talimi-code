import { useCallback, useEffect, useState } from "react";
import { Link } from "@tanstack/react-router";
import { toast } from "sonner";
import { CalendarClock, ChevronDown, ChevronUp, Loader2, Video } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { ApiError } from "@/lib/api";
import { dateLocale } from "@/lib/i18n-lang";
import { fill, tx, useAppT } from "@/lib/i18n-app";
import { meetingsApi, type MeetingDto } from "@/lib/meetings-api";
import { ZoomRecordingPanel } from "@/components/app/ZoomRecordingPanel";
import { ZoomSummaryPanel } from "@/components/app/ZoomSummaryPanel";
import { ChatMeetingRating } from "@/components/app/ChatMeetingRating";

const LIVE = ["requested", "scheduled", "ready", "in_progress"];

function when(iso: string | null, tz: string) {
  if (!iso) return "";
  try {
    return new Intl.DateTimeFormat(dateLocale(), {
      dateStyle: "medium",
      timeStyle: "short",
      timeZone: tz || undefined,
    }).format(new Date(iso));
  } catch {
    return new Date(iso).toLocaleString(dateLocale());
  }
}

/** Opens a link in a new tab; the tab is opened first so a popup blocker does not eat it. */
function openTab(load: () => Promise<string>) {
  const tab = window.open("", "_blank");
  return load()
    .then((url) => {
      if (tab) {
        tab.opener = null;
        tab.location.href = url;
      } else {
        window.location.href = url;
      }
    })
    .catch((error) => {
      tab?.close();
      throw error;
    });
}

/**
 * A Zoom video meeting as a card inside the chat, for both sides. It never holds a join or host link: pressing Join or Start asks
 * the server (which checks who you are and whether the meeting is open) and opens the answer.
 */
export function ZoomMeetingCard({
  meeting,
  meId,
  onChange,
}: {
  meeting: MeetingDto;
  meId: number | null;
  onChange: (meeting: MeetingDto) => void;
}) {
  const { t } = useAppT();
  const z = t.zoomMeetings;
  const isProvider = meId !== null && meeting.provider_id === meId;
  const [busy, setBusy] = useState<string | null>(null);
  const [rescheduling, setRescheduling] = useState(false);
  const [newTime, setNewTime] = useState("");
  const [history, setHistory] = useState<{ type: string; at: string }[] | null>(null);
  const [showHistory, setShowHistory] = useState(false);

  const live = LIVE.includes(meeting.status);

  // Keep the card fresh (cancelled, rescheduled, started) without a page reload.
  useEffect(() => {
    if (!live) return;
    const timer = window.setInterval(() => {
      meetingsApi
        .show(meeting.id)
        .then((next) => {
          if (JSON.stringify(next) !== JSON.stringify(meeting)) onChange(next);
        })
        .catch(() => undefined);
    }, 30000);
    return () => window.clearInterval(timer);
  }, [live, meeting, onChange]);

  const fail = useCallback(
    (cause: unknown) => {
      const code = cause instanceof ApiError ? cause.code : undefined;
      toast.error(
        (code && z.errors[code]) || (cause instanceof ApiError ? tx(cause.message) : z.failed),
      );
    },
    [z],
  );

  async function run<T>(name: string, work: () => Promise<T>) {
    if (busy) return;
    setBusy(name);
    try {
      return await work();
    } catch (cause) {
      fail(cause);
    } finally {
      setBusy(null);
    }
  }

  const joinable = ["scheduled", "ready", "in_progress"].includes(meeting.status);
  const opensAt = meeting.join_opens_at ? new Date(meeting.join_opens_at) : null;
  const tooEarly = opensAt !== null && opensAt.getTime() > Date.now();
  const canReschedule =
    isProvider &&
    ["scheduled", "ready"].includes(meeting.status) &&
    meeting.kind === "scheduled" &&
    !meeting.session_id;
  const canCancel = joinable && meeting.status !== "in_progress";

  return (
    <div
      className="w-full max-w-sm rounded-2xl border border-border/70 bg-card p-4 text-sm shadow-soft"
      data-testid="zoom-meeting-card"
      data-status={meeting.status}
    >
      <div className="flex items-start gap-3">
        <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-[#2D8CFF] text-white">
          <Video className="h-5 w-5" aria-hidden />
        </span>
        <div className="min-w-0 flex-1">
          <p className="font-semibold">{z.zoom}</p>
          <p className="truncate text-muted-foreground" dir="auto">
            {meeting.topic || (meeting.kind === "instant" ? z.instant : z.title)}
          </p>
        </div>
        <Badge variant="secondary" data-testid="zoom-meeting-status">
          {z.status[meeting.status] ?? meeting.status}
        </Badge>
      </div>

      {meeting.scheduled_at && (
        <p className="mt-3 flex items-center gap-2 text-muted-foreground">
          <CalendarClock className="h-4 w-4 shrink-0" aria-hidden />
          <span>
            {when(meeting.scheduled_at, meeting.timezone)} ·{" "}
            {fill(z.minutes, { minutes: meeting.duration_minutes })}
          </span>
        </p>
      )}

      {meeting.status === "cancelled" && meeting.cancel_reason && (
        <p className="mt-2 text-xs text-muted-foreground" dir="auto">
          {meeting.cancel_reason}
        </p>
      )}

      {joinable && tooEarly && opensAt && (
        <p className="mt-2 text-xs text-muted-foreground">
          {fill(z.joinOpens, {
            time: new Intl.DateTimeFormat(dateLocale(), {
              dateStyle: "short",
              timeStyle: "short",
            }).format(opensAt),
          })}
        </p>
      )}

      <div className="mt-3 flex flex-wrap gap-2">
        {joinable && (
          <Button
            size="sm"
            variant="hero"
            disabled={busy !== null || tooEarly}
            data-testid="zoom-join"
            onClick={() =>
              void run("join", () => openTab(async () => (await meetingsApi.join(meeting.id)).url))
            }
          >
            {busy === "join" ? <Loader2 className="me-1 h-4 w-4 animate-spin" /> : null}
            {z.join}
          </Button>
        )}
        {joinable && isProvider && (
          <Button
            size="sm"
            variant="outline"
            disabled={busy !== null || tooEarly}
            data-testid="zoom-start"
            onClick={() =>
              void run("start", () =>
                openTab(async () => (await meetingsApi.start(meeting.id)).url),
              )
            }
          >
            {busy === "start" ? <Loader2 className="me-1 h-4 w-4 animate-spin" /> : null}
            {z.start}
          </Button>
        )}
        {meeting.status === "requested" && isProvider && (
          <>
            <Button
              size="sm"
              variant="hero"
              disabled={busy !== null}
              data-testid="zoom-approve"
              onClick={() =>
                void run("approve", async () => {
                  const r = await meetingsApi.approve(meeting.id);
                  onChange(r.meeting);
                  toast.success(z.created);
                })
              }
            >
              {z.approve}
            </Button>
            <Button
              size="sm"
              variant="outline"
              disabled={busy !== null}
              onClick={() =>
                void run("decline", async () => {
                  onChange(await meetingsApi.decline(meeting.id));
                  toast.success(z.declinedToast);
                })
              }
            >
              {z.decline}
            </Button>
          </>
        )}
        {meeting.status === "requested" && !isProvider && (
          <Button
            size="sm"
            variant="outline"
            disabled={busy !== null}
            onClick={() =>
              void run("cancel", async () => {
                onChange(await meetingsApi.cancel(meeting.id));
                toast.success(z.cancelled);
              })
            }
          >
            {z.cancel}
          </Button>
        )}
        {canReschedule && (
          <Button size="sm" variant="ghost" onClick={() => setRescheduling((v) => !v)}>
            {z.reschedule}
          </Button>
        )}
        {canCancel && (
          <Button
            size="sm"
            variant="ghost"
            disabled={busy !== null}
            data-testid="zoom-cancel"
            onClick={() => {
              if (!window.confirm(z.cancelConfirm)) return;
              void run("cancel", async () => {
                onChange(await meetingsApi.cancel(meeting.id));
                toast.success(z.cancelled);
              });
            }}
          >
            {z.cancel}
          </Button>
        )}
      </div>

      {rescheduling && (
        <div className="mt-3 flex items-center gap-2">
          <Input
            type="datetime-local"
            value={newTime}
            onChange={(e) => setNewTime(e.target.value)}
          />
          <Button
            size="sm"
            disabled={!newTime || busy !== null}
            onClick={() =>
              void run("reschedule", async () => {
                onChange(await meetingsApi.reschedule(meeting.id, new Date(newTime).toISOString()));
                setRescheduling(false);
                toast.success(z.rescheduled);
              })
            }
          >
            {z.save}
          </Button>
        </div>
      )}

      {meeting.status === "completed" && meeting.session_id && (
        <Link
          to={isProvider ? "/mentor" : "/dashboard"}
          className="mt-3 inline-block text-xs font-medium text-primary underline underline-offset-2"
          data-testid="zoom-rate-link"
        >
          {z.rate}
        </Link>
      )}

      <ChatMeetingRating meeting={meeting} isProvider={isProvider} />

      <ZoomRecordingPanel meeting={meeting} isProvider={isProvider} />
      <ZoomSummaryPanel meeting={meeting} isProvider={isProvider} />

      <button
        type="button"
        className="mt-3 flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground"
        onClick={() => {
          setShowHistory((v) => !v);
          if (!history)
            void meetingsApi
              .history(meeting.id)
              .then(setHistory)
              .catch(() => undefined);
        }}
      >
        {showHistory ? <ChevronUp className="h-3 w-3" /> : <ChevronDown className="h-3 w-3" />}
        {showHistory ? z.hideHistory : z.history}
      </button>
      {showHistory && history && (
        <ul className="mt-2 space-y-1 text-xs text-muted-foreground">
          {history.map((h, i) => (
            <li key={`${h.type}-${i}`}>
              {z.events[h.type] ?? h.type} · {when(h.at, meeting.timezone)}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
