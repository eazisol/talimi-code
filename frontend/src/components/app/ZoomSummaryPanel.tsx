import { useCallback, useEffect, useState } from "react";
import { toast } from "sonner";
import { Loader2, Sparkles } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Textarea } from "@/components/ui/textarea";
import { ApiError } from "@/lib/api";
import { tx, useAppT } from "@/lib/i18n-app";
import { meetingsApi, type MeetingDto, type SummaryState } from "@/lib/meetings-api";

/**
 * The AI summary of an authorized meeting recording. The provider creates it, sees the progress, reviews/edits it and shares it
 * (independently of the recording); the student sees it only while it is shared.
 */
export function ZoomSummaryPanel({
  meeting,
  isProvider,
}: {
  meeting: MeetingDto;
  isProvider: boolean;
}) {
  const { t } = useAppT();
  const z = t.zoomMeetings;
  const s = z.summary;
  const [state, setState] = useState<SummaryState | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [editing, setEditing] = useState(false);
  const [draft, setDraft] = useState("");

  const load = useCallback(() => {
    meetingsApi
      .summary(meeting.id)
      .then(setState)
      .catch(() => undefined);
  }, [meeting.id]);

  useEffect(() => {
    if (meeting.status === "completed" || meeting.status === "in_progress") load();
  }, [meeting.status, load]);

  // Follow the progress while it is being built.
  useEffect(() => {
    if (state?.status !== "queued" && state?.status !== "processing") return;
    const timer = window.setInterval(load, 4000);
    return () => window.clearInterval(timer);
  }, [state?.status, load]);

  async function act(name: string, work: () => Promise<SummaryState>, ok?: string) {
    if (busy) return;
    setBusy(name);
    try {
      setState(await work());
      if (ok) toast.success(ok);
    } catch (cause) {
      const code = cause instanceof ApiError ? cause.code : undefined;
      toast.error(
        (code && z.errors[code]) || (cause instanceof ApiError ? tx(cause.message) : s.failed),
      );
    } finally {
      setBusy(null);
    }
  }

  if (!state) return null;
  if (!isProvider && state.status !== "ready") return null;
  if (isProvider && state.status === "none" && !state.can_generate) return null;

  let body: React.ReactNode = null;
  if (state.status === "none") {
    body = (
      <Button
        size="sm"
        variant="outline"
        disabled={busy !== null}
        data-testid="summary-generate"
        onClick={() => void act("gen", () => meetingsApi.generateSummary(meeting.id))}
      >
        <Sparkles className="me-1 h-3 w-3" /> {s.generate}
      </Button>
    );
  } else if (state.status === "queued" || state.status === "processing") {
    body = (
      <p className="flex items-center gap-2" role="status">
        <Loader2 className="h-3 w-3 animate-spin" aria-hidden />
        {state.stage ? s[state.stage] : s.queued}
      </p>
    );
  } else if (state.status === "quota") {
    body = (
      <div className="space-y-2">
        <p className="text-amber-600">{s.quota}</p>
        <Button
          size="sm"
          variant="outline"
          disabled={busy !== null}
          onClick={() => void act("gen", () => meetingsApi.generateSummary(meeting.id))}
        >
          {s.retry}
        </Button>
      </div>
    );
  } else if (state.status === "failed") {
    body = (
      <div className="space-y-2">
        <p className="text-destructive">
          {(state.error_code && s.reasons[state.error_code]) || s.failed}
        </p>
        <Button
          size="sm"
          variant="outline"
          disabled={busy !== null}
          onClick={() => void act("gen", () => meetingsApi.generateSummary(meeting.id))}
        >
          {s.retry}
        </Button>
      </div>
    );
  } else if (state.status === "ready") {
    body = (
      <div className="space-y-2">
        <p className="text-muted-foreground">{isProvider ? s.ready : s.readyStudent}</p>
        {editing ? (
          <>
            <Textarea
              value={draft}
              rows={8}
              maxLength={20000}
              dir="auto"
              onChange={(e) => setDraft(e.target.value)}
            />
            <div className="flex gap-2">
              <Button
                size="sm"
                disabled={busy !== null || draft.trim().length < 10}
                onClick={() =>
                  void act(
                    "save",
                    async () => {
                      const next = await meetingsApi.editSummary(meeting.id, draft);
                      setEditing(false);
                      return next;
                    },
                    s.saved,
                  )
                }
              >
                {s.save}
              </Button>
              <Button size="sm" variant="ghost" onClick={() => setEditing(false)}>
                {s.cancel}
              </Button>
            </div>
          </>
        ) : (
          <p
            className="whitespace-pre-wrap rounded-md bg-background p-2"
            dir="auto"
            data-testid="summary-text"
          >
            {state.summary_text}
          </p>
        )}
        {isProvider && !editing && (
          <div className="flex flex-wrap items-center gap-2">
            <Button
              size="sm"
              variant="ghost"
              onClick={() => {
                setDraft(state.summary_text ?? "");
                setEditing(true);
              }}
            >
              {s.edit}
            </Button>
            {state.shared ? (
              <>
                <span className="text-muted-foreground">{s.shared}</span>
                <Button
                  size="sm"
                  variant="outline"
                  disabled={busy !== null}
                  onClick={() => void act("revoke", () => meetingsApi.revokeSummary(meeting.id))}
                >
                  {s.revoke}
                </Button>
              </>
            ) : (
              <Button
                size="sm"
                variant="outline"
                disabled={busy !== null}
                data-testid="summary-share"
                onClick={() => void act("share", () => meetingsApi.shareSummary(meeting.id))}
              >
                {s.share}
              </Button>
            )}
            {!state.edited && (
              <Button
                size="sm"
                variant="ghost"
                disabled={busy !== null}
                onClick={() => void act("gen", () => meetingsApi.generateSummary(meeting.id, true))}
              >
                {s.regenerate}
              </Button>
            )}
          </div>
        )}
      </div>
    );
  }
  if (!body) return null;

  return (
    <div
      className="mt-3 rounded-lg border border-border/60 bg-secondary/40 p-3 text-xs"
      data-testid="zoom-summary-panel"
    >
      <p className="mb-1 font-semibold">{s.title}</p>
      {body}
    </div>
  );
}
