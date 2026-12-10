import { useCallback, useEffect, useState } from "react";
import { toast } from "sonner";
import { Circle, Download, Loader2, Play } from "lucide-react";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api";
import { fill, tx, useAppT } from "@/lib/i18n-app";
import { meetingsApi, type MeetingDto, type RecordingState } from "@/lib/meetings-api";

/**
 * Recording consent, state and sharing for one meeting card. Nothing is recorded unless the student allows it; a recording is private
 * until the provider shares it; files are opened through Talimi (a short-lived link), never through a Zoom address.
 */
export function ZoomRecordingPanel({
  meeting,
  isProvider,
}: {
  meeting: MeetingDto;
  isProvider: boolean;
}) {
  const { t } = useAppT();
  const z = t.zoomMeetings;
  const r = z.recording;
  const [state, setState] = useState<RecordingState | null>(null);
  const [busy, setBusy] = useState<string | null>(null);

  const relevant = ["scheduled", "ready", "in_progress", "completed"].includes(meeting.status);

  const load = useCallback(() => {
    meetingsApi
      .recording(meeting.id)
      .then(setState)
      .catch(() => undefined);
  }, [meeting.id]);

  useEffect(() => {
    if (!relevant) return;
    load();
  }, [relevant, load, meeting.status]);

  // While Zoom prepares the file, look again from time to time.
  useEffect(() => {
    if (state?.status !== "processing" && state?.status !== "recording") return;
    const timer = window.setInterval(load, 60000);
    return () => window.clearInterval(timer);
  }, [state?.status, load]);

  async function act(name: string, work: () => Promise<RecordingState | void>, ok?: string) {
    if (busy) return;
    setBusy(name);
    try {
      const next = await work();
      if (next) setState(next);
      if (ok) toast.success(ok);
    } catch (cause) {
      const code = cause instanceof ApiError ? cause.code : undefined;
      toast.error(
        (code && z.errors[code]) || (cause instanceof ApiError ? tx(cause.message) : z.failed),
      );
    } finally {
      setBusy(null);
    }
  }

  async function open(fileId: number, download: boolean) {
    await act(download ? `dl-${fileId}` : `play-${fileId}`, async () => {
      const { url } = await meetingsApi.recordingLink(meeting.id, fileId, download);
      window.open(url, "_blank", "noopener");
    });
  }

  if (!relevant || !state) return null;
  const preStart = ["scheduled", "ready"].includes(meeting.status);
  const media = state.files.filter((f) => f.media);

  let body: React.ReactNode = null;
  if (state.consent === "requested") {
    body = isProvider ? (
      <p>{r.asked}</p>
    ) : (
      <div className="space-y-2">
        <p>{fill(r.requested, { name: meeting.provider_name ?? "" })}</p>
        <div className="flex gap-2">
          <Button
            size="sm"
            variant="hero"
            disabled={busy !== null}
            data-testid="recording-allow"
            onClick={() =>
              void act(
                "grant",
                () => meetingsApi.answerRecordingConsent(meeting.id, "grant"),
                r.done,
              )
            }
          >
            {r.allow}
          </Button>
          <Button
            size="sm"
            variant="outline"
            disabled={busy !== null}
            onClick={() =>
              void act("deny", () => meetingsApi.answerRecordingConsent(meeting.id, "deny"), r.done)
            }
          >
            {r.decline}
          </Button>
        </div>
      </div>
    );
  } else if (
    state.consent === "granted" &&
    state.status !== "available" &&
    state.status !== "blocked" &&
    state.status !== "removed"
  ) {
    body = (
      <div className="space-y-2">
        <p className="flex items-center gap-1 font-medium">
          <Circle className="h-3 w-3 fill-red-500 text-red-500" aria-hidden />
          {state.status === "processing" ? r.processing : isProvider ? r.granted : r.grantedStudent}
        </p>
        {!isProvider && (
          <Button
            size="sm"
            variant="ghost"
            disabled={busy !== null}
            onClick={() =>
              void act(
                "withdraw",
                () => meetingsApi.answerRecordingConsent(meeting.id, "withdraw"),
                r.done,
              )
            }
          >
            {r.withdraw}
          </Button>
        )}
      </div>
    );
  } else if (state.consent === "denied" || state.consent === "withdrawn") {
    body = <p>{r.denied}</p>;
  } else if (state.status === "available") {
    body = (
      <div className="space-y-2">
        <p>{isProvider ? r.available : r.availableStudent}</p>
        {media.map((f) => (
          <div key={f.id} className="flex flex-wrap items-center gap-2">
            <span className="text-muted-foreground">{f.type}</span>
            <Button
              size="sm"
              variant="outline"
              disabled={busy !== null}
              data-testid="recording-play"
              onClick={() => void open(f.id, false)}
            >
              <Play className="me-1 h-3 w-3" /> {r.play}
            </Button>
            <Button
              size="sm"
              variant="ghost"
              disabled={busy !== null}
              onClick={() => void open(f.id, true)}
            >
              <Download className="me-1 h-3 w-3" /> {r.download}
            </Button>
          </div>
        ))}
        {isProvider && (
          <div className="flex flex-wrap items-center gap-2">
            {state.shared ? (
              <>
                <span className="text-muted-foreground">{r.shared}</span>
                <Button
                  size="sm"
                  variant="outline"
                  disabled={busy !== null}
                  onClick={() =>
                    void act("revoke", () => meetingsApi.revokeRecording(meeting.id), r.done)
                  }
                >
                  {r.revoke}
                </Button>
              </>
            ) : (
              <Button
                size="sm"
                variant="outline"
                disabled={busy !== null}
                data-testid="recording-share"
                onClick={() =>
                  void act("share", () => meetingsApi.shareRecording(meeting.id), r.done)
                }
              >
                {r.share}
              </Button>
            )}
          </div>
        )}
        {isProvider && state.external_share_warning && (
          <p className="text-xs text-amber-600">{r.externalShare}</p>
        )}
      </div>
    );
  } else if (state.status === "blocked") {
    body = isProvider ? <p className="text-amber-600">{r.blocked}</p> : null;
  } else if (state.status === "removed") {
    body = <p>{r.removed}</p>;
  } else if (isProvider && preStart && state.enabled) {
    body = (
      <Button
        size="sm"
        variant="outline"
        disabled={busy !== null}
        data-testid="recording-ask"
        onClick={() =>
          void act("ask", () => meetingsApi.requestRecordingConsent(meeting.id), r.askedToast)
        }
      >
        {busy === "ask" ? <Loader2 className="me-1 h-3 w-3 animate-spin" /> : null}
        {r.ask}
      </Button>
    );
  }
  if (!body) return null;

  return (
    <div
      className="mt-3 rounded-lg border border-border/60 bg-secondary/40 p-3 text-xs"
      data-testid="zoom-recording-panel"
    >
      <p className="mb-1 font-semibold">{r.title}</p>
      {body}
    </div>
  );
}
