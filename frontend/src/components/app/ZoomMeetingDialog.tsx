import { useEffect, useRef, useState } from "react";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { ApiError } from "@/lib/api";
import { dateLocale } from "@/lib/i18n-lang";
import { fill, tx, useAppT } from "@/lib/i18n-app";
import {
  meetingsApi,
  type CreateMeetingBody,
  type MeetingOptions,
  type MeetingResult,
} from "@/lib/meetings-api";

function newKey() {
  return typeof crypto !== "undefined" && "randomUUID" in crypto
    ? crypto.randomUUID()
    : `${Date.now()}-${Math.random().toString(16).slice(2)}`;
}

type Mode = "instant" | "scheduled" | "booking";

/**
 * The video-camera dialog. A provider creates an instant or scheduled meeting, or one for an accepted booking; a student can only ask
 * for one. The same idempotency key is used for every press of the button, so a double click never creates two meetings.
 */
export function ZoomMeetingDialog({
  conversationId,
  open,
  onOpenChange,
  onCreated,
}: {
  conversationId: number;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onCreated: (result: MeetingResult) => void;
}) {
  const { t } = useAppT();
  const z = t.zoomMeetings;
  const [options, setOptions] = useState<MeetingOptions | null>(null);
  const [loadFailed, setLoadFailed] = useState(false);
  const [mode, setMode] = useState<Mode>("instant");
  const [topic, setTopic] = useState("");
  const [at, setAt] = useState("");
  const [duration, setDuration] = useState(30);
  const [sessionId, setSessionId] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);
  const key = useRef(newKey());
  const busyRef = useRef(false);

  useEffect(() => {
    if (!open) return;
    key.current = newKey();
    setLoadFailed(false);
    setOptions(null);
    let cancelled = false;
    meetingsApi
      .options(conversationId)
      .then((r) => {
        if (cancelled) return;
        setOptions(r);
        setMode(r.role === "provider" ? "instant" : "scheduled");
        setSessionId(r.sessions[0]?.id ?? null);
      })
      .catch(() => !cancelled && setLoadFailed(true));
    return () => {
      cancelled = true;
    };
  }, [open, conversationId]);

  const provider = options?.role === "provider";
  const max = options?.max_duration_minutes ?? 60;

  async function submit() {
    if (busyRef.current || !options?.available) return;
    const body: CreateMeetingBody = {
      topic: topic.trim() || undefined,
      timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
      idempotency_key: key.current,
    };
    if (!provider || mode === "scheduled") {
      if (!at && provider) return;
      if (at) body.scheduled_at = new Date(at).toISOString();
      body.duration_minutes = duration;
      body.mode = "scheduled";
    } else if (mode === "instant") {
      body.mode = "instant";
      body.duration_minutes = duration;
    } else {
      if (!sessionId) return;
      body.session_id = sessionId;
    }
    busyRef.current = true;
    setBusy(true);
    try {
      const result = await meetingsApi.create(conversationId, body);
      toast.success(provider ? (result.duplicate ? z.already : z.created) : z.requested);
      onCreated(result);
      onOpenChange(false);
    } catch (cause) {
      const code = cause instanceof ApiError ? cause.code : undefined;
      toast.error(
        (code && z.errors[code]) || (cause instanceof ApiError ? tx(cause.message) : z.failed),
      );
    } finally {
      busyRef.current = false;
      setBusy(false);
    }
  }

  const tabs: { id: Mode; label: string }[] = [
    { id: "instant", label: z.modeInstant },
    { id: "scheduled", label: z.modeScheduled },
    { id: "booking", label: z.modeBooking },
  ];

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{provider ? z.title : z.requestTitle}</DialogTitle>
          <DialogDescription>{provider ? z.providerIntro : z.studentIntro}</DialogDescription>
        </DialogHeader>

        {loadFailed && <p className="text-sm text-destructive">{z.failed}</p>}
        {options && !options.available && (
          <p
            className="rounded-lg border border-border bg-secondary/50 p-3 text-sm"
            role="status"
            data-testid="zoom-not-configured"
          >
            {z.notConfigured}
          </p>
        )}

        {options?.available && (
          <div className="space-y-3">
            {provider && (
              <div className="flex gap-1 rounded-lg bg-secondary p-1" role="tablist">
                {tabs.map((tab) => (
                  <button
                    key={tab.id}
                    type="button"
                    role="tab"
                    aria-selected={mode === tab.id}
                    onClick={() => setMode(tab.id)}
                    className={`flex-1 rounded-md px-2 py-1.5 text-xs font-medium ${mode === tab.id ? "bg-background shadow-soft" : "text-muted-foreground"}`}
                  >
                    {tab.label}
                  </button>
                ))}
              </div>
            )}

            {mode === "booking" && provider ? (
              <div className="space-y-2">
                <p className="text-xs text-muted-foreground">{z.bookingNote}</p>
                {options.sessions.length === 0 ? (
                  <p className="text-sm text-muted-foreground">{z.noBookings}</p>
                ) : (
                  <select
                    className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                    value={sessionId ?? ""}
                    aria-label={z.pickBooking}
                    onChange={(e) => setSessionId(Number(e.target.value))}
                  >
                    {options.sessions.map((s) => (
                      <option key={s.id} value={s.id}>
                        {new Date(s.scheduled_at).toLocaleString(dateLocale())} ·{" "}
                        {fill(z.minutes, { minutes: s.duration_minutes })}
                        {s.topic ? ` · ${s.topic}` : ""}
                      </option>
                    ))}
                  </select>
                )}
              </div>
            ) : (
              <>
                {(mode === "scheduled" || !provider) && (
                  <label className="block text-sm">
                    <span className="mb-1 block text-muted-foreground">{z.when}</span>
                    <Input
                      type="datetime-local"
                      value={at}
                      onChange={(e) => setAt(e.target.value)}
                    />
                  </label>
                )}
                <label className="block text-sm">
                  <span className="mb-1 block text-muted-foreground">
                    {z.duration} · {fill(z.maxDuration, { minutes: max })}
                  </span>
                  <Input
                    type="number"
                    min={15}
                    max={max}
                    value={duration}
                    onChange={(e) =>
                      setDuration(Math.min(max, Math.max(15, Number(e.target.value) || 30)))
                    }
                  />
                </label>
              </>
            )}

            <label className="block text-sm">
              <span className="mb-1 block text-muted-foreground">{z.topic}</span>
              <Input value={topic} maxLength={160} onChange={(e) => setTopic(e.target.value)} />
            </label>
            <p className="text-xs text-muted-foreground">{z.recordingNote}</p>
          </div>
        )}

        <DialogFooter>
          <Button
            variant="hero"
            disabled={
              busy ||
              !options?.available ||
              (provider && mode === "scheduled" && !at) ||
              (!provider && !at) ||
              (provider && mode === "booking" && !sessionId)
            }
            onClick={() => void submit()}
            data-testid="zoom-create"
          >
            {busy ? <Loader2 className="me-1 h-4 w-4 animate-spin" /> : null}
            {provider ? z.create : z.send}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
