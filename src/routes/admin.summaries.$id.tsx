import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import {
  ArrowLeft,
  AlertTriangle,
  CheckCircle2,
  Archive,
  Trash2,
  ShieldOff,
  Play,
  FileText,
  Sparkles,
} from "lucide-react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { deleteAdminSummary, fetchAdminSummary } from "@/lib/admin-api";
import { errorMessage } from "@/lib/api";
import { fill, useAppT, type AppDict } from "@/lib/i18n-app";

export const Route = createFileRoute("/admin/summaries/$id")({
  head: () => ({
    meta: [
      { title: "Summary detail — Admin — Talimi" },
      {
        name: "description",
        content: "Review a student summary: play recording, read transcript, moderate content.",
      },
      { property: "og:title", content: "Summary detail — Admin — Talimi" },
      {
        property: "og:description",
        content: "Review a student summary: play recording, read transcript, moderate content.",
      },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
      { name: "robots", content: "noindex" },
    ],
  }),
  component: SummaryDetail,
  notFoundComponent: NotFound,
});

const statusColor: Record<string, string> = {
  Published: "bg-success text-primary-foreground",
  Draft: "bg-secondary text-foreground",
  Flagged: "bg-destructive text-destructive-foreground",
};

/** Status values stay English in data; only the rendered label changes. */
const statusLabel = (t: AppDict, status: string) =>
  status === "Published"
    ? t.adminSummaries.statusPublished
    : status === "Draft"
      ? t.adminSummaries.statusDraft
      : status === "Flagged"
        ? t.adminSummaries.statusFlagged
        : status;

function NotFound() {
  const { t } = useAppT();
  return (
    <AppShell title={t.adminSummaries.notFoundTitle} role="admin" activeLabel="Summaries">
      <Card className="p-8 text-center">
        <p className="mb-4 text-muted-foreground">{t.adminSummaries.notFoundBody}</p>
        <Button asChild>
          <Link to="/admin/summaries">{t.adminSummaries.backToSummaries}</Link>
        </Button>
      </Card>
    </AppShell>
  );
}

function SummaryDetail() {
  const { id } = Route.useParams();
  const { t } = useAppT();
  const ts = t.adminSummaries;
  const navigate = useNavigate();
  const qc = useQueryClient();
  const { data: item, isLoading } = useQuery({
    queryKey: ["admin", "summary", id],
    queryFn: () => fetchAdminSummary(id),
  });
  const remove = useMutation({
    mutationFn: () => deleteAdminSummary(id),
    onSuccess: () => {
      toast.success(ts.deleted);
      qc.invalidateQueries({ queryKey: ["admin", "summaries"] });
      navigate({ to: "/admin/summaries" });
    },
    onError: (e) => toast.error(errorMessage(e, ts.deleteError)),
  });

  if (isLoading) {
    return (
      <AppShell title={ts.detailTitle} role="admin" activeLabel="Summaries">
        <Card className="p-8 text-center text-muted-foreground">{ts.loadingSummary}</Card>
      </AppShell>
    );
  }
  if (!item) return <NotFound />;
  // The student name is styled, so split the "By {student}" template around its placeholder.
  const [byBefore, byAfter] = ts.byStudent.split("{student}");

  return (
    <AppShell title={ts.detailTitle} role="admin" activeLabel="Summaries">
      <div className="mb-4 flex items-center justify-between gap-3">
        <Button variant="ghost" size="sm" asChild>
          <Link to="/admin/summaries">
            <ArrowLeft className="me-2 h-4 w-4 rtl:rotate-180" /> {ts.backToSummaries}
          </Link>
        </Button>
      </div>

      <Card className="mb-6 border-border/70 p-6 shadow-soft">
        <div className="flex flex-wrap items-start justify-between gap-4">
          <div className="min-w-0">
            <div className="mb-2 flex flex-wrap items-center gap-2">
              <Badge className={statusColor[item.status]}>{statusLabel(t, item.status)}</Badge>
              <Badge variant="outline">{item.field}</Badge>
              <span className="text-xs text-muted-foreground">{item.date}</span>
            </div>
            <h1 className="text-2xl font-bold">{item.title}</h1>
            <p className="mt-1 text-sm text-muted-foreground">
              {byBefore}
              <span className="font-medium text-foreground">{item.student}</span>
              {byAfter} · {item.course} ·{" "}
              {fill(ts.wordsCount, { count: item.words.toLocaleString() })}
            </p>
          </div>
          <div className="flex flex-wrap gap-2">
            {item.status === "Flagged" ? (
              <Button size="sm" onClick={() => navigate({ to: "/admin/summaries" })}>
                <ShieldOff className="me-2 h-4 w-4" /> {ts.clearFlag}
              </Button>
            ) : (
              <Button size="sm" variant="outline">
                <AlertTriangle className="me-2 h-4 w-4" /> {ts.flagContent}
              </Button>
            )}
            {item.status !== "Published" && (
              <Button size="sm" variant="outline">
                <CheckCircle2 className="me-2 h-4 w-4" /> {ts.publish}
              </Button>
            )}
            <Button size="sm" variant="outline">
              <Archive className="me-2 h-4 w-4" /> {ts.archive}
            </Button>
            <Button
              size="sm"
              variant="destructive"
              onClick={() => remove.mutate()}
              disabled={remove.isPending}
            >
              <Trash2 className="me-2 h-4 w-4" /> {ts.delete}
            </Button>
          </div>
        </div>
      </Card>

      <Tabs defaultValue="recording" className="space-y-4">
        <TabsList>
          <TabsTrigger value="recording">
            <Play className="me-2 h-4 w-4" /> {ts.tabRecording}
          </TabsTrigger>
          <TabsTrigger value="transcript">
            <FileText className="me-2 h-4 w-4" /> {ts.tabTranscript}
          </TabsTrigger>
          <TabsTrigger value="summary">
            <Sparkles className="me-2 h-4 w-4" /> {ts.tabSummary}
          </TabsTrigger>
        </TabsList>

        <TabsContent value="recording">
          <Card className="border-border/70 p-6 shadow-soft">
            <div className="flex flex-col items-center gap-4 rounded-lg bg-muted/40 p-8">
              <div className="flex h-16 w-16 items-center justify-center rounded-full bg-primary/10 text-primary">
                <Play className="h-8 w-8" />
              </div>
              <p className="text-sm text-muted-foreground">{ts.audioPreview}</p>
              <div className="w-full max-w-md rounded-lg border border-dashed border-border/70 bg-background/70 px-4 py-3 text-center text-sm text-muted-foreground">
                {ts.playbackNote}
              </div>
              <p className="text-xs text-muted-foreground">
                {fill(ts.approxLength, { minutes: Math.max(1, Math.round(item.words / 130)) })}
              </p>
            </div>
          </Card>
        </TabsContent>

        <TabsContent value="transcript">
          <Card className="border-border/70 p-6 shadow-soft">
            <pre className="whitespace-pre-wrap text-sm leading-relaxed text-foreground">
              {item.content_markdown ?? ts.noTranscript}
            </pre>
          </Card>
        </TabsContent>

        <TabsContent value="summary">
          <Card className="border-border/70 p-6 shadow-soft">
            <pre className="whitespace-pre-wrap text-sm leading-relaxed text-foreground">
              {item.content_html
                ? item.content_html.replace(/<[^>]+>/g, "")
                : (item.content_markdown ?? ts.noSummary)}
            </pre>
          </Card>
        </TabsContent>
      </Tabs>
    </AppShell>
  );
}
