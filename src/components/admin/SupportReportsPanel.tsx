import { useEffect, useMemo, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { Bug, CheckCircle2, Clock, Image as ImageIcon, Loader2, Search } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { Label } from "@/components/ui/label";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import {
  fetchSupportReports,
  fetchSupportReportScreenshot,
  tintFor,
  updateSupportReport,
  type AdminSupportReport,
  type SupportReportStatus,
} from "@/lib/admin-api";
import { errorMessage } from "@/lib/api";
import { fill, useAppT, type AppDict } from "@/lib/i18n-app";

const statusLabel = (t: AppDict): Record<SupportReportStatus, string> => ({
  open: t.supportReports.open,
  in_progress: t.supportReports.inProgress,
  resolved: t.supportReports.resolved,
});
const STATUS_VARIANT: Record<SupportReportStatus, "destructive" | "secondary" | "outline"> = {
  open: "destructive",
  in_progress: "secondary",
  resolved: "outline",
};

function initials(name: string) {
  return (
    name
      .split(/\s+/)
      .filter(Boolean)
      .slice(0, 2)
      .map((part) => part[0]?.toUpperCase())
      .join("") || "?"
  );
}

/** Problems reported from the in-app assistant's "Report a problem" form. */
export function SupportReportsPanel() {
  const { t } = useAppT();
  const STATUS_LABEL = statusLabel(t);
  const queryClient = useQueryClient();
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState<"all" | SupportReportStatus>("all");
  const [selected, setSelected] = useState<AdminSupportReport | null>(null);

  const { data, isLoading, isError, error } = useQuery({
    queryKey: ["admin", "support-reports"],
    queryFn: fetchSupportReports,
  });

  const reports = useMemo(() => data?.data ?? [], [data]);
  const stats = data?.stats;

  const update = useMutation({
    mutationFn: ({
      id,
      body,
    }: {
      id: number;
      body: { status?: SupportReportStatus; admin_note?: string | null };
    }) => updateSupportReport(id, body),
    onSuccess: (result) => {
      queryClient.setQueryData<typeof data>(["admin", "support-reports"], (prev) => {
        if (!prev) return prev;
        const rows = prev.data.map((r) => (r.id === result.report.id ? result.report : r));
        return {
          data: rows,
          stats: {
            open: rows.filter((r) => r.status === "open").length,
            in_progress: rows.filter((r) => r.status === "in_progress").length,
            resolved: rows.filter((r) => r.status === "resolved").length,
          },
        };
      });
      setSelected((prev) => (prev && prev.id === result.report.id ? result.report : prev));
      toast.success(t.supportReports.updated);
    },
    onError: (cause) => toast.error(errorMessage(cause, t.supportReports.updateError)),
  });

  const rows = useMemo(() => {
    const q = search.trim().toLowerCase();
    return reports.filter((r) => {
      if (status !== "all" && r.status !== status) return false;
      if (!q) return true;
      return [r.description, r.page ?? "", r.user?.name ?? "", r.user?.email ?? ""].some((text) =>
        text.toLowerCase().includes(q),
      );
    });
  }, [reports, search, status]);

  const kpis = [
    { label: t.supportReports.open, value: stats?.open ?? 0, icon: Bug, tint: "bg-destructive" },
    {
      label: t.supportReports.inProgress,
      value: stats?.in_progress ?? 0,
      icon: Clock,
      tint: "bg-chart-4",
    },
    {
      label: t.supportReports.resolved,
      value: stats?.resolved ?? 0,
      icon: CheckCircle2,
      tint: "bg-success",
    },
  ];

  return (
    <>
      <div className="mb-6 grid grid-cols-3 gap-3">
        {kpis.map((k) => (
          <Card key={k.label} className="border-border/70 p-5 shadow-soft">
            <div
              className={`grid h-11 w-11 place-items-center rounded-xl ${k.tint} text-primary-foreground`}
            >
              <k.icon className="h-5 w-5" />
            </div>
            <p className="mt-3 text-2xl font-extrabold">{k.value}</p>
            <p className="text-sm text-muted-foreground">{k.label}</p>
          </Card>
        ))}
      </div>

      <Card className="mb-6 border-border/70 p-4 shadow-soft">
        <div className="grid gap-3 md:grid-cols-3">
          <div className="relative md:col-span-2">
            <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <Input
              placeholder={t.supportReports.searchPlaceholder}
              className="ps-9"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
            />
          </div>
          <Select value={status} onValueChange={(value) => setStatus(value as typeof status)}>
            <SelectTrigger>
              <SelectValue placeholder={t.supportReports.status} />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">{t.supportReports.allStatuses}</SelectItem>
              <SelectItem value="open">{t.supportReports.open}</SelectItem>
              <SelectItem value="in_progress">{t.supportReports.inProgress}</SelectItem>
              <SelectItem value="resolved">{t.supportReports.resolved}</SelectItem>
            </SelectContent>
          </Select>
        </div>
      </Card>

      {isLoading && (
        <div className="grid place-items-center py-16 text-muted-foreground">
          <Loader2 className="h-6 w-6 animate-spin" />
        </div>
      )}

      {isError && (
        <Card className="border-destructive/40 p-6 text-center shadow-soft">
          <p className="text-sm text-destructive">
            {errorMessage(error, t.supportReports.loadError)}
          </p>
        </Card>
      )}

      {!isLoading && !isError && (
        <div className="space-y-3">
          {rows.map((r) => (
            <Card
              key={r.id}
              className={`border-border/70 p-4 shadow-soft ${r.status === "open" ? "border-s-4 border-s-destructive" : ""}`}
            >
              <div className="flex items-start gap-3">
                <Avatar className="h-10 w-10 shrink-0">
                  <AvatarFallback
                    className={`${tintFor(r.id)} text-xs font-bold text-primary-foreground`}
                  >
                    {initials(r.user?.name ?? "?")}
                  </AvatarFallback>
                </Avatar>
                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <p className="font-semibold">
                      {r.user?.name ?? t.supportReports.deletedAccount}
                    </p>
                    {r.user?.email && (
                      <span className="text-sm text-muted-foreground">{r.user.email}</span>
                    )}
                    {r.user?.role && <Badge variant="secondary">{r.user.role}</Badge>}
                    <span className="text-xs text-muted-foreground">
                      {r.created_at ? new Date(r.created_at).toLocaleString() : "—"}
                    </span>
                    <Badge variant={STATUS_VARIANT[r.status]} className="ms-auto">
                      {STATUS_LABEL[r.status]}
                    </Badge>
                  </div>
                  {r.page && (
                    <p className="mt-1 truncate text-sm font-medium text-foreground/80">{r.page}</p>
                  )}
                  <p className="mt-1 whitespace-pre-wrap text-sm text-muted-foreground">
                    {r.description}
                  </p>
                  {r.admin_note && (
                    <p className="mt-2 rounded-lg bg-secondary/60 px-3 py-2 text-xs text-foreground/80">
                      <span className="font-semibold">{t.supportReports.note}</span> {r.admin_note}
                    </p>
                  )}
                  <div className="mt-3 flex flex-wrap items-center gap-2">
                    {r.has_screenshot && (
                      <Badge variant="outline" className="gap-1">
                        <ImageIcon className="h-3 w-3" /> {t.supportReports.screenshotAttached}
                      </Badge>
                    )}
                    <Button
                      size="sm"
                      variant="outline"
                      className="ms-auto"
                      onClick={() => setSelected(r)}
                    >
                      {t.supportReports.review}
                    </Button>
                  </div>
                </div>
              </div>
            </Card>
          ))}
          {rows.length === 0 && (
            <p className="py-10 text-center text-muted-foreground">
              {reports.length === 0 ? t.supportReports.noReports : t.supportReports.noMatch}
            </p>
          )}
        </div>
      )}

      <ReportDialog
        report={selected}
        onClose={() => setSelected(null)}
        saving={update.isPending}
        onSave={(body) => {
          if (selected) update.mutate({ id: selected.id, body });
        }}
      />
    </>
  );
}

function ReportDialog({
  report,
  onClose,
  saving,
  onSave,
}: {
  report: AdminSupportReport | null;
  onClose: () => void;
  saving: boolean;
  onSave: (body: { status: SupportReportStatus; admin_note: string | null }) => void;
}) {
  const { t } = useAppT();
  const [status, setStatus] = useState<SupportReportStatus>("open");
  const [note, setNote] = useState("");
  const [screenshotUrl, setScreenshotUrl] = useState<string | null>(null);
  const [screenshotError, setScreenshotError] = useState("");

  useEffect(() => {
    if (!report) return;
    setStatus(report.status);
    setNote(report.admin_note ?? "");
    setScreenshotError("");
    setScreenshotUrl(null);
    if (!report.has_screenshot) return;
    let url: string | null = null;
    let active = true;
    fetchSupportReportScreenshot(report.id)
      .then((objectUrl) => {
        url = objectUrl;
        if (active) setScreenshotUrl(objectUrl);
        else URL.revokeObjectURL(objectUrl);
      })
      .catch((cause) => {
        if (active) setScreenshotError(errorMessage(cause, t.supportReports.screenshotError));
      });
    return () => {
      active = false;
      if (url) URL.revokeObjectURL(url);
    };
  }, [report, t.supportReports.screenshotError]);

  return (
    <Dialog
      open={!!report}
      onOpenChange={(open) => {
        if (!open) onClose();
      }}
    >
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>{fill(t.supportReports.dialogTitle, { id: report?.id ?? "" })}</DialogTitle>
          <DialogDescription>
            {report?.user
              ? `${report.user.name} (${report.user.email})`
              : t.supportReports.deletedAccount}
            {report?.page ? ` · ${report.page}` : ""}
          </DialogDescription>
        </DialogHeader>
        <p className="whitespace-pre-wrap rounded-xl bg-secondary/60 px-3 py-2 text-sm">
          {report?.description}
        </p>
        {report?.user_agent && (
          <p className="truncate text-xs text-muted-foreground" title={report.user_agent}>
            {fill(t.supportReports.browser, { agent: report.user_agent })}
          </p>
        )}
        {report?.has_screenshot && (
          <div className="overflow-hidden rounded-xl border border-border">
            {screenshotUrl && (
              <img
                src={screenshotUrl}
                alt={t.supportReports.screenshotAlt}
                className="max-h-96 w-full object-contain"
              />
            )}
            {!screenshotUrl && !screenshotError && (
              <div className="grid h-32 place-items-center text-muted-foreground">
                <Loader2 className="h-5 w-5 animate-spin" />
              </div>
            )}
            {screenshotError && <p className="p-3 text-sm text-destructive">{screenshotError}</p>}
          </div>
        )}
        <div className="grid gap-3 sm:grid-cols-[180px_1fr]">
          <div className="space-y-1.5">
            <Label>{t.supportReports.status}</Label>
            <Select
              value={status}
              onValueChange={(value) => setStatus(value as SupportReportStatus)}
            >
              <SelectTrigger>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="open">{t.supportReports.open}</SelectItem>
                <SelectItem value="in_progress">{t.supportReports.inProgress}</SelectItem>
                <SelectItem value="resolved">{t.supportReports.resolved}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="report-note">{t.supportReports.internalNote}</Label>
            <Textarea
              id="report-note"
              rows={3}
              value={note}
              onChange={(e) => setNote(e.target.value)}
              placeholder={t.supportReports.notePlaceholder}
            />
          </div>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>
            {t.supportReports.close}
          </Button>
          <Button
            onClick={() => onSave({ status, admin_note: note.trim() || null })}
            disabled={saving}
            className="gap-1"
          >
            {saving && <Loader2 className="h-4 w-4 animate-spin" />} {t.supportReports.save}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
