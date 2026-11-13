import { useCallback, useEffect, useRef, useState } from "react";
import { toast } from "sonner";
import {
  AlertTriangle,
  Clock,
  Loader2,
  PauseCircle,
  PlayCircle,
  RefreshCw,
  Trash2,
} from "lucide-react";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Progress } from "@/components/ui/progress";
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/components/ui/alert-dialog";
import { studentApi, type LectureDto } from "@/lib/student-api";
import { toList } from "@/lib/api";
import { fill, useAppT, type AppDict, errorMessage, tx } from "@/lib/i18n-app";
import { lectureFailureMessage } from "@/lib/i18n/lecture-errors-b5";

const stageLabels = (t: AppDict): Record<string, string> => ({
  transcribing: t.pending.stageTranscribing,
  transcribed: t.pending.stageTranscribed,
  summarizing: t.pending.stageSummarizing,
  summarized: t.pending.stageSummarized,
  flashcards: t.pending.stageFlashcards,
  ready: t.pending.stageReady,
});

/** How the pipeline is really doing, rather than the raw status value. */
const STATE_UI: Record<
  string,
  { label: keyof AppDict["pending"]; tone: string; icon: typeof Clock }
> = {
  running: {
    label: "stateRunning",
    tone: "border-primary/30 bg-primary/10 text-primary",
    icon: Loader2,
  },
  waiting: {
    label: "stateWaiting",
    tone: "border-chart-4/40 bg-chart-4/10 text-chart-4",
    icon: PauseCircle,
  },
  stalled: {
    label: "stateStalled",
    tone: "border-destructive/30 bg-destructive/10 text-destructive",
    icon: AlertTriangle,
  },
  failed: {
    label: "stateFailed",
    tone: "border-destructive/30 bg-destructive/10 text-destructive",
    icon: AlertTriangle,
  },
};

/** A recording is unfinished until it reaches `ready` with a summary attached. */
const isPending = (l: LectureDto) => l.status !== "ready" && !l.summary_id;

/**
 * Recordings that never became summaries. They are invisible on the summaries
 * list (which only returns lectures that have one), so without this a student
 * whose upload failed sees nothing at all.
 */
export function PendingLectures({ onFinished }: { onFinished?: () => void }) {
  const { t } = useAppT();
  const [lectures, setLectures] = useState<LectureDto[]>([]);
  const [busyId, setBusyId] = useState<string | null>(null);
  const [loaded, setLoaded] = useState(false);
  const [pendingRemoval, setPendingRemoval] = useState<LectureDto | null>(null);
  const [removing, setRemoving] = useState(false);

  // Callers pass an inline arrow, so keep it out of `load`'s dependencies —
  // otherwise `load` changes every render and its effect loops forever.
  const onFinishedRef = useRef(onFinished);
  useEffect(() => {
    onFinishedRef.current = onFinished;
  }, [onFinished]);

  const load = useCallback(async () => {
    try {
      const data = await studentApi.lectures();
      const pending = toList<LectureDto>(data as never).filter(isPending);
      setLectures((previous) => {
        // Something finished while we were polling — let the page refresh its list.
        if (previous.length > pending.length) onFinishedRef.current?.();
        return pending;
      });
    } catch {
      // A failure here must never blank out the summaries page.
      setLectures([]);
    } finally {
      setLoaded(true);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  // Poll while anything is mid-flight so the card clears itself when it lands.
  const hasInFlight = lectures.some(
    (l) => l.processing_state === "running" || l.processing_state === "waiting",
  );
  useEffect(() => {
    if (!hasInFlight) return;
    const timer = setInterval(() => void load(), 10_000);
    return () => clearInterval(timer);
  }, [hasInFlight, load]);

  const retry = async (lecture: LectureDto) => {
    setBusyId(String(lecture.id));
    try {
      await studentApi.retryLecture(lecture.id);
      toast.success(t.pending.restarted);
      await load();
    } catch (cause) {
      toast.error(errorMessage(cause, t.pending.restartFailed));
    } finally {
      setBusyId(null);
    }
  };

  /** Archives the recording server-side, then drops it from this list. */
  const remove = async (lecture: LectureDto) => {
    setRemoving(true);
    try {
      await studentApi.deleteLecture(lecture.id);
      setLectures((current) => current.filter((l) => String(l.id) !== String(lecture.id)));
      setPendingRemoval(null);
      toast.success(t.pending.removed);
      onFinishedRef.current?.();
    } catch (cause) {
      toast.error(errorMessage(cause, t.pending.removeFailed));
    } finally {
      setRemoving(false);
    }
  };

  const removalTitle = pendingRemoval
    ? (pendingRemoval.title ??
      fill(t.pending.lectureFallback, { no: pendingRemoval.lecture_no ?? "" }))
    : "";

  if (!loaded || lectures.length === 0) return null;

  return (
    <section className="mb-6 space-y-2" aria-label={t.pending.ariaLabel}>
      <h2 className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
        {t.pending.heading}
      </h2>

      {lectures.map((lecture) => {
        const state =
          lecture.processing_state ?? (lecture.status === "failed" ? "failed" : "waiting");
        const ui = STATE_UI[state] ?? STATE_UI.waiting;
        const StateIcon = ui.icon;
        const percent = lecture.progress ?? 0;
        const busy = busyId === String(lecture.id);
        const bad = state === "failed" || state === "stalled";

        return (
          <Card key={lecture.id} className="p-4">
            <div className="flex flex-wrap items-center gap-3">
              <span
                className={`grid h-10 w-10 shrink-0 place-items-center rounded-xl ${
                  bad ? "bg-destructive/10 text-destructive" : "bg-secondary text-muted-foreground"
                }`}
              >
                {bad ? <AlertTriangle className="h-5 w-5" /> : <Clock className="h-5 w-5" />}
              </span>

              <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-2">
                  <p className="truncate font-medium">
                    {lecture.title ??
                      fill(t.pending.lectureFallback, { no: lecture.lecture_no ?? "" })}
                  </p>
                  <Badge variant="outline" className={`gap-1 ${ui.tone}`}>
                    <StateIcon className={`h-3 w-3 ${state === "running" ? "animate-spin" : ""}`} />
                    {t.pending[ui.label]}
                  </Badge>
                </div>
                <p className="mt-0.5 line-clamp-2 text-xs text-muted-foreground">
                  {state === "failed"
                    ? lectureFailureMessage(t, lecture.failure_code) ||
                      tx(lecture.failure_reason) ||
                      t.pending.failedBody
                    : state === "stalled"
                      ? t.pending.stalledBody
                      : state === "waiting"
                        ? tx(lecture.progress_hint) || t.pending.queued
                        : (stageLabels(t)[lecture.progress_stage ?? ""] ??
                          (lecture.progress_hint ? tx(lecture.progress_hint) : null) ??
                          t.pending.working)}
                </p>
              </div>

              {lecture.can_retry ? (
                <Button
                  size="sm"
                  variant="hero"
                  className="gap-1.5"
                  onClick={() => retry(lecture)}
                  disabled={busy}
                >
                  {busy ? (
                    <RefreshCw className="h-4 w-4 animate-spin" />
                  ) : (
                    <PlayCircle className="h-4 w-4" />
                  )}
                  {busy ? t.pending.starting : t.pending.continue}
                </Button>
              ) : (
                <span className="text-xs text-muted-foreground">
                  {lecture.retry_blocked_reason ?? t.pending.stillWorking}
                </span>
              )}

              <Button
                size="icon"
                variant="ghost"
                aria-label={t.pending.remove}
                title={t.pending.remove}
                className="shrink-0 text-muted-foreground hover:text-destructive"
                onClick={() => setPendingRemoval(lecture)}
                disabled={busy}
              >
                <Trash2 className="h-4 w-4" />
              </Button>
            </div>

            {state !== "failed" && (
              <div className="mt-3 flex items-center gap-3">
                <Progress value={percent} className="h-1.5 flex-1" />
                <span className="w-9 shrink-0 text-end text-xs tabular-nums text-muted-foreground">
                  {percent}%
                </span>
              </div>
            )}
          </Card>
        );
      })}

      <AlertDialog
        open={pendingRemoval !== null}
        onOpenChange={(open) => {
          if (!open && !removing) setPendingRemoval(null);
        }}
      >
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t.pending.removeTitle}</AlertDialogTitle>
            <AlertDialogDescription>
              {fill(t.pending.removeBody, { title: removalTitle })}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={removing}>{t.pending.removeCancel}</AlertDialogCancel>
            <AlertDialogAction
              disabled={removing}
              onClick={(event) => {
                // Keep the dialog up while the request is in flight.
                event.preventDefault();
                if (pendingRemoval) void remove(pendingRemoval);
              }}
            >
              {removing ? <Loader2 className="h-4 w-4 animate-spin" /> : null}{" "}
              {t.pending.removeConfirm}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </section>
  );
}
