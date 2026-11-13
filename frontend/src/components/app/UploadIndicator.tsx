import { Link } from "@tanstack/react-router";
import { CheckCircle2, Loader2, Sparkles, X } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Progress } from "@/components/ui/progress";
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover";
import { dismissUpload, useUploadJobs, type UploadJob } from "@/lib/upload-manager";
import { fill, tx, useAppT, type AppDict } from "@/lib/i18n-app";
import { lectureFailureMessage } from "@/lib/i18n/lecture-errors-b5";

function label(t: AppDict, job: UploadJob) {
  if (job.status === "uploading" && job.stage === "book") return t.uploads.uploadingBook;
  if (job.status === "uploading") return fill(t.uploads.uploading, { percent: job.uploadPercent });
  if (job.status === "processing") return tx(job.hint);
  if (job.status === "ready") return t.uploads.summaryReady;
  if (job.status === "saved-offline") return t.uploads.savedLater;
  if (job.status === "cancelled") return t.uploads.cancelled;
  return (
    lectureFailureMessage(t, job.errorCode) ?? (job.error ? tx(job.error) : t.uploads.uploadFailed)
  );
}

/**
 * Topbar view of the background upload queue, so a lecture that is still going up
 * stays visible (and reachable) from anywhere in the app.
 */
export function UploadIndicator() {
  const { t } = useAppT();
  const jobs = useUploadJobs();
  if (jobs.length === 0) return null;

  const active = jobs.filter((job) => job.status === "uploading" || job.status === "processing");
  const busy = active.length > 0;

  return (
    <Popover>
      <PopoverTrigger asChild>
        <Button
          variant="ghost"
          size="icon"
          className="relative"
          aria-label={
            busy
              ? fill(t.uploads.inProgressAria, { count: active.length })
              : t.uploads.recentUploads
          }
          title={busy ? t.uploads.inProgress : t.uploads.recentUploads}
        >
          {busy ? (
            <Loader2 className="h-5 w-5 animate-spin text-primary" />
          ) : (
            <Sparkles className="h-5 w-5" />
          )}
          {busy && (
            <span className="absolute end-1.5 top-1.5 grid h-4 min-w-4 place-items-center rounded-full bg-primary px-1 text-[9px] font-bold text-primary-foreground">
              {active.length}
            </span>
          )}
        </Button>
      </PopoverTrigger>
      <PopoverContent align="end" className="w-80 p-0">
        <div className="border-b border-border px-4 py-3">
          <p className="text-sm font-semibold">{t.uploads.title}</p>
          <p className="text-xs text-muted-foreground">{t.uploads.body}</p>
        </div>
        <ul className="max-h-80 divide-y divide-border overflow-y-auto">
          {jobs.map((job) => (
            <li key={job.id} className="px-4 py-3">
              <div className="flex items-start gap-2">
                <div className="min-w-0 flex-1">
                  <p className="truncate text-sm font-medium">{job.fileName}</p>
                  <p className="mt-0.5 truncate text-xs text-muted-foreground">{label(t, job)}</p>
                </div>
                {job.status === "ready" ? (
                  <CheckCircle2 className="h-4 w-4 shrink-0 text-success" />
                ) : (
                  <Button
                    variant="ghost"
                    size="icon"
                    className="h-6 w-6 shrink-0"
                    aria-label={t.uploads.dismiss}
                    onClick={() => dismissUpload(job.id)}
                  >
                    <X className="h-3.5 w-3.5" />
                  </Button>
                )}
              </div>
              {(job.status === "uploading" || job.status === "processing") && (
                <Progress
                  value={job.status === "uploading" ? job.uploadPercent : job.processingPercent}
                  className="mt-2 h-1.5"
                />
              )}
              {job.status === "ready" && job.summaryId && (
                <Button asChild variant="soft" size="sm" className="mt-2 w-full">
                  <Link to="/summaries/$id" params={{ id: String(job.summaryId) }}>
                    {t.uploads.openSummary}
                  </Link>
                </Button>
              )}
            </li>
          ))}
        </ul>
      </PopoverContent>
    </Popover>
  );
}
