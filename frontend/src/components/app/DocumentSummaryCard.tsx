import { useEffect, useRef, useState } from "react";
import { useNavigate } from "@tanstack/react-router";
import { FileText, Loader2, Sparkles, StickyNote, Upload } from "lucide-react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { studentApi } from "@/lib/student-api";
import { fill, tx, useAppT } from "@/lib/i18n-app";
import { lectureFailureMessage } from "@/lib/i18n/lecture-errors-b5";
import { announceStudentDataChange } from "@/lib/student-refresh";

type Source = "pdf" | "text" | "manual";

const MAX_PDF = 50 * 1024 * 1024;
const MAX_TEXT = 2 * 1024 * 1024;
const MAX_NOTES = 150_000;
const POLL_MS = 3000;
const GIVE_UP_MS = 6 * 60 * 1000;

/**
 * "Summarise a document or notes": a PDF, a .txt/.md file or pasted notes become a summary through the
 * same pipeline as a recording (POST /documents, then the lecture is polled until its summary exists).
 * The course comes from the course picker on the Record page; the language is detected by the AI.
 */
export function DocumentSummaryCard({ courseId }: { courseId: string }) {
  const { t } = useAppT();
  const d = t.documentSummary;
  const navigate = useNavigate();
  const [source, setSource] = useState<Source>("pdf");
  const [file, setFile] = useState<File | null>(null);
  const [notes, setNotes] = useState("");
  const [title, setTitle] = useState("");
  const [busy, setBusy] = useState(false);
  const [stage, setStage] = useState("");
  const timer = useRef<number | null>(null);
  const cancelled = useRef(false);

  useEffect(() => {
    cancelled.current = false;
    return () => {
      cancelled.current = true;
      if (timer.current) window.clearTimeout(timer.current);
    };
  }, []);

  function chooseFile(next: File | null) {
    if (!next) return setFile(null);
    const name = next.name.toLowerCase();
    if (source === "pdf") {
      if (!(next.type === "application/pdf" || name.endsWith(".pdf")))
        return toast.error(d.wrongPdf);
      if (next.size > MAX_PDF) return toast.error(d.tooBigPdf);
    } else {
      if (!(name.endsWith(".txt") || name.endsWith(".md"))) return toast.error(d.wrongText);
      if (next.size > MAX_TEXT) return toast.error(d.tooBigText);
    }
    setFile(next);
  }

  function stageLabel(status?: string) {
    if (status === "summarizing") return d.stageSummarizing;
    if (status === "transcribing") return d.stageReading;
    return d.stageQueued;
  }

  async function submit() {
    if (source !== "manual" && !file) return toast.error(d.needFile);
    if (source === "manual" && !notes.trim()) return toast.error(d.needNotes);
    setBusy(true);
    setStage(d.stageQueued);
    try {
      const lecture = await studentApi.uploadDocument({
        sourceType: source,
        file: source === "manual" ? undefined : (file ?? undefined),
        body: source === "manual" ? notes : undefined,
        title: title.trim() || undefined,
        courseId: courseId || undefined,
      });
      announceStudentDataChange();
      toast.success(d.started);
      const startedAt = Date.now();

      const poll = async () => {
        if (cancelled.current) return;
        try {
          const current = await studentApi.lecture(lecture.id);
          if (current.status === "ready" && current.summary_id) {
            setBusy(false);
            setFile(null);
            setNotes("");
            void navigate({ to: "/summaries/$id", params: { id: String(current.summary_id) } });
            return;
          }
          if (current.status === "failed") {
            setBusy(false);
            toast.error(
              lectureFailureMessage(t, current.failure_code) ??
                tx(current.failure_reason ?? "") ??
                d.failed,
            );
            return;
          }
          setStage(stageLabel(current.status));
        } catch {
          // a hiccup in one poll is not a failure: keep going until the time limit
        }
        if (Date.now() - startedAt > GIVE_UP_MS) {
          setBusy(false);
          toast.message(d.timedOut);
          return;
        }
        timer.current = window.setTimeout(() => void poll(), POLL_MS);
      };
      timer.current = window.setTimeout(() => void poll(), POLL_MS);
    } catch (cause) {
      setBusy(false);
      const message = cause instanceof Error ? tx(cause.message) : "";
      toast.error(message || d.failed);
    }
  }

  const sources: Array<{ id: Source; label: string; icon: typeof FileText }> = [
    { id: "pdf", label: d.sourcePdf, icon: FileText },
    { id: "text", label: d.sourceText, icon: Upload },
    { id: "manual", label: d.sourceManual, icon: StickyNote },
  ];

  return (
    <Card className="border-border/70 p-6 shadow-card" data-testid="document-summary-card">
      <h3 className="font-display text-lg font-bold">{d.heading}</h3>
      <p className="mt-1 text-sm text-muted-foreground">{d.intro}</p>

      <div className="mt-4 flex flex-wrap gap-2" role="radiogroup" aria-label={d.heading}>
        {sources.map(({ id, label, icon: Icon }) => (
          <Button
            key={id}
            type="button"
            role="radio"
            aria-checked={source === id}
            variant={source === id ? "default" : "outline"}
            size="sm"
            disabled={busy}
            data-testid={`document-source-${id}`}
            onClick={() => {
              setSource(id);
              setFile(null);
            }}
          >
            <Icon className="h-4 w-4" /> {label}
          </Button>
        ))}
      </div>

      <div className="mt-4 space-y-4">
        <div>
          <label className="mb-1 block text-sm font-medium" htmlFor="doc-title">
            {d.titleLabel}
          </label>
          <Input
            id="doc-title"
            value={title}
            maxLength={255}
            disabled={busy}
            placeholder={d.titlePlaceholder}
            onChange={(event) => setTitle(event.target.value)}
          />
        </div>

        {source === "manual" ? (
          <div>
            <label className="mb-1 block text-sm font-medium" htmlFor="doc-notes">
              {d.notesLabel}
            </label>
            <Textarea
              id="doc-notes"
              rows={8}
              value={notes}
              maxLength={MAX_NOTES}
              disabled={busy}
              placeholder={d.notesPlaceholder}
              onChange={(event) => setNotes(event.target.value)}
            />
            <p className="mt-1 text-xs text-muted-foreground">
              {fill(d.charsLeft, { count: (MAX_NOTES - notes.length).toLocaleString() })}
            </p>
          </div>
        ) : (
          <div>
            <label
              htmlFor="doc-file"
              className="flex cursor-pointer flex-col items-center gap-2 rounded-xl border-2 border-dashed border-border p-6 text-center text-sm text-muted-foreground hover:border-primary/50"
            >
              <Upload className="h-6 w-6 text-primary" />
              {source === "pdf" ? d.pickPdf : d.pickText}
              {file ? (
                <span className="font-medium text-foreground">
                  {fill(d.chosen, { name: file.name })}
                </span>
              ) : null}
            </label>
            <input
              id="doc-file"
              data-testid="document-file-input"
              type="file"
              className="sr-only"
              disabled={busy}
              accept={
                source === "pdf" ? ".pdf,application/pdf" : ".txt,.md,text/plain,text/markdown"
              }
              onChange={(event) => {
                chooseFile(event.target.files?.[0] ?? null);
                event.target.value = "";
              }}
            />
          </div>
        )}
      </div>

      <p className="mt-3 text-xs text-muted-foreground">{d.courseHint}</p>

      <Button
        className="mt-4"
        variant="hero"
        disabled={busy}
        data-testid="document-submit"
        onClick={() => void submit()}
      >
        {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <Sparkles className="h-4 w-4" />}
        {busy ? stage || d.working : d.submit}
      </Button>
    </Card>
  );
}
