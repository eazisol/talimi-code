import { createFileRoute } from "@tanstack/react-router";
import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { AppShell } from "@/components/app/AppShell";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Progress } from "@/components/ui/progress";
import { Tabs, TabsList, TabsTrigger } from "@/components/ui/tabs";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import {
  AlertTriangle,
  CheckCircle2,
  Loader2,
  PauseCircle,
  PlayCircle,
  RefreshCw,
  Search,
  ServerCog,
} from "lucide-react";
import {
  fetchUnprocessedLectures,
  retryLectureProcessing,
  type UnprocessedLecture,
} from "@/lib/admin-api";
import { errorMessage } from "@/lib/api";
import { fill, useAppT, type AppDict } from "@/lib/i18n-app";

export const Route = createFileRoute("/admin/processing")({
  head: () => ({
    meta: [
      { title: "Processing — Admin — Talimi" },
      {
        name: "description",
        content: "Lectures that never produced a summary, with live progress and queue health.",
      },
    ],
  }),
  component: ProcessingAdmin,
});

type ProcessingKey = keyof AppDict["adminProcessing"];

// Labels are dictionary keys, resolved with `t` at render time.
const STATE_UI: Record<string, { label: ProcessingKey; tone: string; icon: typeof Loader2 }> = {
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

const FILTERS: { value: string; label: ProcessingKey }[] = [
  { value: "all", label: "filterAll" },
  { value: "failed", label: "filterFailed" },
  { value: "transcribing", label: "filterTranscribing" },
  { value: "summarizing", label: "filterSummarizing" },
  { value: "queued", label: "filterQueued" },
];

const ago = (t: AppDict, iso: string | null) => {
  if (!iso) return "—";
  const seconds = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 1000));
  if (seconds < 60) return fill(t.adminProcessing.secondsAgo, { count: seconds });
  if (seconds < 3600)
    return fill(t.adminProcessing.minutesAgo, { count: Math.round(seconds / 60) });
  return fill(t.adminProcessing.hoursAgo, { count: Math.round(seconds / 3600) });
};

function ProcessingAdmin() {
  const { t } = useAppT();
  const tp = t.adminProcessing;
  const qc = useQueryClient();
  const [status, setStatus] = useState("all");
  const [q, setQ] = useState("");
  const key = ["admin", "processing", status];

  const { data, isLoading, error, isFetching } = useQuery({
    queryKey: key,
    queryFn: () => fetchUnprocessedLectures(status),
    refetchInterval: 10_000, // keep the progress bars honest
  });

  const rows = (data?.rows ?? []).filter((l) =>
    `${l.title} ${l.student} ${l.student_email ?? ""}`.toLowerCase().includes(q.toLowerCase()),
  );
  const queue = data?.queue;

  const retry = useMutation({
    mutationFn: (id: number) => retryLectureProcessing(id),
    onSuccess: () => {
      toast.success(tp.requeued);
      qc.invalidateQueries({ queryKey: ["admin", "processing"] });
    },
    onError: (e) => toast.error(errorMessage(e, tp.retryError)),
  });

  return (
    <AppShell title={tp.pageTitle} role="admin" activeLabel="Processing">
      {/* Queue health — the first thing to check when everything looks stuck. */}
      {queue && (
        <Card
          className={`mb-5 flex flex-wrap items-center gap-3 p-4 ${
            queue.healthy === false ? "border-destructive/40 bg-destructive/5" : ""
          }`}
        >
          <span
            className={`grid h-10 w-10 shrink-0 place-items-center rounded-xl ${
              queue.healthy === false
                ? "bg-destructive/10 text-destructive"
                : "bg-success/10 text-success"
            }`}
          >
            {queue.healthy === false ? (
              <AlertTriangle className="h-5 w-5" />
            ) : (
              <ServerCog className="h-5 w-5" />
            )}
          </span>
          <div className="min-w-0 flex-1">
            <p className="font-medium">
              {queue.healthy === false ? tp.queueUnhealthy : tp.queueWorker}
            </p>
            <p className="text-sm text-muted-foreground">
              {!queue.observable
                ? tp.queueUnobservable
                : queue.healthy === false
                  ? fill(tp.queueStarved, { pending: queue.pending ?? 0 })
                  : (queue.pending ?? 0) === 0
                    ? tp.queueEmpty
                    : fill(tp.queueBusy, {
                        pending: queue.pending ?? 0,
                        reserved: queue.reserved ?? 0,
                      })}
            </p>
          </div>
          {queue.observable && (
            <div className="flex gap-4 text-sm">
              <Stat label={tp.pending} value={queue.pending ?? 0} />
              <Stat label={tp.running} value={queue.reserved ?? 0} />
              <Stat
                label={tp.failed}
                value={queue.failed ?? 0}
                tone={queue.failed ? "text-destructive" : undefined}
              />
            </div>
          )}
        </Card>
      )}

      <div className="mb-5 flex flex-col gap-3 sm:flex-row sm:items-center">
        <Tabs value={status} onValueChange={setStatus}>
          <TabsList>
            {FILTERS.map((f) => (
              <TabsTrigger key={f.value} value={f.value}>
                {tp[f.label]}
                {data?.counts?.[f.value] ? (
                  <Badge variant="secondary" className="ms-1.5 h-5">
                    {data.counts[f.value]}
                  </Badge>
                ) : null}
              </TabsTrigger>
            ))}
          </TabsList>
        </Tabs>
        <div className="relative flex-1">
          <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            value={q}
            onChange={(e) => setQ(e.target.value)}
            placeholder={tp.searchPlaceholder}
            className="ps-9"
          />
        </div>
        {isFetching && <Loader2 className="h-4 w-4 shrink-0 animate-spin text-muted-foreground" />}
      </div>

      {error ? (
        <Card className="p-6 text-sm text-muted-foreground">
          {errorMessage(error, tp.loadError)}
        </Card>
      ) : (
        <Card className="overflow-hidden">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>{tp.colLecture}</TableHead>
                <TableHead className="hidden md:table-cell">{tp.colStudent}</TableHead>
                <TableHead className="w-48">{tp.colProgress}</TableHead>
                <TableHead>{tp.colState}</TableHead>
                <TableHead className="hidden lg:table-cell">{tp.colLastActivity}</TableHead>
                <TableHead className="text-end">{tp.colAction}</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {rows.map((l) => (
                <Row
                  key={l.id}
                  lecture={l}
                  onRetry={() => retry.mutate(l.id)}
                  busy={retry.isPending}
                />
              ))}
              {rows.length === 0 && (
                <TableRow>
                  <TableCell colSpan={6} className="py-12 text-center text-muted-foreground">
                    {isLoading ? (
                      tp.loading
                    ) : (
                      <span className="inline-flex items-center gap-2">
                        <CheckCircle2 className="h-4 w-4 text-success" />
                        {tp.nothingStuck}
                      </span>
                    )}
                  </TableCell>
                </TableRow>
              )}
            </TableBody>
          </Table>
        </Card>
      )}
    </AppShell>
  );
}

function Row({
  lecture,
  onRetry,
  busy,
}: {
  lecture: UnprocessedLecture;
  onRetry: () => void;
  busy: boolean;
}) {
  const { t } = useAppT();
  const tp = t.adminProcessing;
  const ui = STATE_UI[lecture.processing_state] ?? STATE_UI.waiting;
  const StateIcon = ui.icon;

  return (
    <TableRow>
      <TableCell>
        <p className="font-medium">{lecture.title}</p>
        <p className="text-xs text-muted-foreground">{lecture.course}</p>
        {lecture.failure_reason && (
          <p className="mt-1 line-clamp-2 text-xs text-destructive">{lecture.failure_reason}</p>
        )}
      </TableCell>
      <TableCell className="hidden md:table-cell">
        <p className="text-sm">{lecture.student}</p>
        <p className="text-xs text-muted-foreground">{lecture.student_email}</p>
      </TableCell>
      <TableCell>
        <div className="flex items-center gap-2">
          <Progress value={lecture.progress} className="h-1.5 flex-1" />
          <span className="w-9 text-end text-xs tabular-nums text-muted-foreground">
            {lecture.progress}%
          </span>
        </div>
        <p className="mt-1 text-xs text-muted-foreground">
          {lecture.progress_stage ?? lecture.status}
        </p>
      </TableCell>
      <TableCell>
        <Badge variant="outline" className={`gap-1 ${ui.tone}`}>
          <StateIcon
            className={`h-3 w-3 ${lecture.processing_state === "running" ? "animate-spin" : ""}`}
          />
          {tp[ui.label]}
        </Badge>
      </TableCell>
      <TableCell className="hidden lg:table-cell text-xs text-muted-foreground">
        {ago(t, lecture.heartbeat_at ?? lecture.updated_at)}
      </TableCell>
      <TableCell className="text-end">
        {lecture.can_retry ? (
          <Button size="sm" variant="hero" className="gap-1.5" onClick={onRetry} disabled={busy}>
            {busy ? (
              <RefreshCw className="h-4 w-4 animate-spin" />
            ) : (
              <PlayCircle className="h-4 w-4" />
            )}
            {tp.continue}
          </Button>
        ) : (
          <span className="text-xs text-muted-foreground">
            {lecture.retry_blocked_reason ?? "—"}
          </span>
        )}
      </TableCell>
    </TableRow>
  );
}

function Stat({ label, value, tone }: { label: string; value: number; tone?: string }) {
  return (
    <div className="text-center">
      <p className={`font-display text-lg font-bold tabular-nums ${tone ?? ""}`}>{value}</p>
      <p className="text-xs text-muted-foreground">{label}</p>
    </div>
  );
}
