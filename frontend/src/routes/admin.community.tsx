import { useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Skeleton } from "@/components/ui/skeleton";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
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
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import {
  Search,
  MessagesSquare,
  Flag,
  MessageSquare,
  MoreHorizontal,
  Pin,
  EyeOff,
  Eye,
  Trash2,
  Check,
  X,
  AlertCircle,
  Ban,
} from "lucide-react";
import { toast } from "sonner";
import { ApiError } from "@/lib/api";
import {
  adminForumApi,
  timeAgo,
  type AdminForumReport,
  type AdminForumReportAction,
} from "@/lib/forum-api";
import { fill, useAppT, type AppDict } from "@/lib/i18n-app";

export const Route = createFileRoute("/admin/community")({
  head: () => ({
    meta: [
      { title: "Community — Admin — Talimi" },
      {
        name: "description",
        content:
          "Manage the community forum: review threads, handle reports, hide or remove content.",
      },
      { property: "og:title", content: "Community moderation — Talimi Admin" },
      {
        property: "og:description",
        content: "Review forum reports and moderate discussions on Talimi.",
      },
    ],
  }),
  component: CommunityAdmin,
});

const reportStatusColor: Record<string, string> = {
  open: "bg-destructive text-destructive-foreground",
  reviewed: "bg-success text-primary-foreground",
  dismissed: "bg-secondary text-foreground",
};

const reportStatusLabel = (t: AppDict, status: string) =>
  status === "open"
    ? t.adminCommunity.open
    : status === "reviewed"
      ? t.adminCommunity.reviewed
      : status === "dismissed"
        ? t.adminCommunity.dismissed
        : status;
const targetTypeLabel = (t: AppDict, type: string) =>
  type === "thread"
    ? t.adminCommunity.thread
    : type === "reply"
      ? t.adminCommunity.reply
      : type === "post"
        ? t.communityB4.admin.typePost
        : type === "group"
          ? t.communityB4.admin.typeGroup
          : type;
const hasStoredContent = (type: string) => type === "thread" || type === "reply";
const reasonText = (t: AppDict, reason: string) =>
  (t.communityB4.reportReasons as Record<string, string>)[reason] ?? reason;
const actionLabel = (t: AppDict, action?: AdminForumReportAction | null) =>
  action === "hide"
    ? t.adminCommunity.actionHide
    : action === "delete"
      ? t.adminCommunity.actionDelete
      : action === "ban"
        ? t.adminCommunity.actionBan
        : null;

function CommunityAdmin() {
  const { t, lang } = useAppT();
  const qc = useQueryClient();
  const [reportTypeFilter, setReportTypeFilter] = useState("all");
  const [reportPage, setReportPage] = useState(1);
  const [search, setSearch] = useState("");
  const [threadStatus, setThreadStatus] = useState("all");
  const [reportStatusFilter, setReportStatusFilter] = useState("all");
  const [banTarget, setBanTarget] = useState<AdminForumReport | null>(null);

  const stats = useQuery({ queryKey: ["admin-forum-stats"], queryFn: adminForumApi.stats });
  const threads = useQuery({
    queryKey: ["admin-forum-threads", search, threadStatus],
    queryFn: () => adminForumApi.threads({ q: search, status: threadStatus }),
  });
  const reports = useQuery({
    queryKey: ["admin-forum-reports", reportStatusFilter, reportTypeFilter, reportPage],
    queryFn: () =>
      adminForumApi.reports({
        status: reportStatusFilter,
        type: reportTypeFilter,
        page: reportPage,
      }),
  });

  const refresh = () => {
    void qc.invalidateQueries({ queryKey: ["admin-forum-stats"] });
    void qc.invalidateQueries({ queryKey: ["admin-forum-threads"] });
    void qc.invalidateQueries({ queryKey: ["admin-forum-reports"] });
  };

  const threadMutation = useMutation({
    mutationFn: (v: {
      id: number;
      pinned?: boolean;
      status?: "published" | "hidden";
      remove?: boolean;
    }) =>
      v.remove
        ? adminForumApi.deleteThread(v.id)
        : adminForumApi.updateThread(v.id, { pinned: v.pinned, status: v.status }),
    onSuccess: () => {
      toast.success(t.adminCommunity.threadUpdated);
      refresh();
    },
    onError: (e: unknown) =>
      toast.error(e instanceof Error ? e.message : t.adminCommunity.threadUpdateError),
  });

  const reportMutation = useMutation({
    mutationFn: (v: {
      id: number;
      status: "reviewed" | "dismissed";
      action?: AdminForumReportAction;
    }) => adminForumApi.updateReport(v.id, { status: v.status, action: v.action ?? "none" }),
    onSuccess: () => {
      toast.success(t.adminCommunity.reportResolved);
      setBanTarget(null);
      refresh();
    },
    onError: (e: unknown) => {
      toast.error(
        e instanceof ApiError && e.status === 409
          ? t.communityB4.admin.alreadyHandled
          : e instanceof Error
            ? e.message
            : t.adminCommunity.reportResolveError,
      );
      setBanTarget(null);
      refresh();
    },
  });

  const openReports = stats.data?.open_reports ?? 0;
  const kpis = [
    {
      label: t.adminCommunity.threads,
      value: stats.data?.threads ?? 0,
      icon: MessagesSquare,
      tint: "bg-chart-1",
    },
    { label: t.adminCommunity.openReports, value: openReports, icon: Flag, tint: "bg-chart-3" },
    {
      label: t.adminCommunity.replies,
      value: stats.data?.replies ?? 0,
      icon: MessageSquare,
      tint: "bg-chart-4",
    },
  ];

  return (
    <AppShell title={t.adminCommunity.pageTitle} role="admin" activeLabel="Community">
      <div className="mb-6 grid grid-cols-3 gap-3">
        {kpis.map((k) => (
          <Card key={k.label} className="border-border/70 p-5 shadow-soft">
            <div
              className={`grid h-11 w-11 place-items-center rounded-xl ${k.tint} text-primary-foreground`}
            >
              <k.icon className="h-5 w-5" />
            </div>
            <div className="mt-3 text-2xl font-extrabold">
              {stats.isLoading ? <Skeleton className="h-7 w-12" /> : k.value}
            </div>
            <p className="text-sm text-muted-foreground">{k.label}</p>
          </Card>
        ))}
      </div>

      <Tabs defaultValue="reports">
        <TabsList className="mb-5">
          <TabsTrigger value="reports">
            {t.adminCommunity.reports}{" "}
            {openReports > 0 && <Badge className="ms-2 h-5 px-1.5">{openReports}</Badge>}
          </TabsTrigger>
          <TabsTrigger value="threads">{t.adminCommunity.threads}</TabsTrigger>
        </TabsList>

        <TabsContent value="reports">
          <Card className="mb-4 border-border/70 p-4 shadow-soft">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <p className="text-sm text-muted-foreground">{t.adminCommunity.queueBody}</p>
              <div className="flex flex-wrap gap-2">
                <Select
                  value={reportTypeFilter}
                  onValueChange={(v) => {
                    setReportTypeFilter(v);
                    setReportPage(1);
                  }}
                >
                  <SelectTrigger className="w-44" aria-label={t.communityB4.admin.typeFilter}>
                    <SelectValue placeholder={t.communityB4.admin.typeFilter} />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="all">{t.communityB4.admin.allTypes}</SelectItem>
                    <SelectItem value="thread">{t.adminCommunity.thread}</SelectItem>
                    <SelectItem value="reply">{t.adminCommunity.reply}</SelectItem>
                    <SelectItem value="post">{t.communityB4.admin.typePost}</SelectItem>
                    <SelectItem value="group">{t.communityB4.admin.typeGroup}</SelectItem>
                  </SelectContent>
                </Select>
                <Select
                  value={reportStatusFilter}
                  onValueChange={(v) => {
                    setReportStatusFilter(v);
                    setReportPage(1);
                  }}
                >
                  <SelectTrigger className="w-48" aria-label={t.adminCommunity.status}>
                    <SelectValue placeholder={t.adminCommunity.status} />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="all">{t.adminCommunity.allStatuses}</SelectItem>
                    <SelectItem value="open">{t.adminCommunity.open}</SelectItem>
                    <SelectItem value="reviewed">{t.adminCommunity.reviewed}</SelectItem>
                    <SelectItem value="dismissed">{t.adminCommunity.dismissed}</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>
          </Card>

          <Card className="border-border/70 shadow-soft">
            <div className="border-b border-border/70 px-5 py-3">
              <h3 className="font-bold">
                {fill(t.adminCommunity.reportsCount, { count: reports.data?.total ?? 0 })}
              </h3>
            </div>
            {reports.isError ? (
              <ErrorRow
                message={t.adminCommunity.reportsLoadError}
                onRetry={() => reports.refetch()}
              />
            ) : (
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>{t.adminCommunity.target}</TableHead>
                    <TableHead className="hidden md:table-cell">{t.adminCommunity.type}</TableHead>
                    <TableHead>{t.adminCommunity.reason}</TableHead>
                    <TableHead className="hidden lg:table-cell">
                      {t.adminCommunity.reporter}
                    </TableHead>
                    <TableHead className="hidden sm:table-cell">{t.adminCommunity.when}</TableHead>
                    <TableHead>{t.adminCommunity.status}</TableHead>
                    <TableHead className="text-end">{t.adminCommunity.actions}</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {reports.isLoading && (
                    <TableRow>
                      <TableCell colSpan={7} className="py-10 text-center text-muted-foreground">
                        {t.adminCommunity.loadingReports}
                      </TableCell>
                    </TableRow>
                  )}
                  {reports.data?.data.map((r) => (
                    <TableRow key={r.id} data-testid={`report-row-${r.id}`}>
                      <TableCell className="max-w-xs">
                        <p className="truncate font-medium">
                          {r.target_title ??
                            (r.target_ref
                              ? fill(t.communityB4.admin.groupRef, { ref: r.target_ref })
                              : `${targetTypeLabel(t, r.target_type)} #${r.target_id}`)}
                        </p>
                        {r.target_ref && r.target_title && (
                          <p className="mt-0.5 truncate text-xs text-muted-foreground" dir="ltr">
                            {r.target_ref}
                          </p>
                        )}
                        {r.note && (
                          <p className="mt-0.5 line-clamp-1 text-xs text-muted-foreground">
                            {r.note}
                          </p>
                        )}
                      </TableCell>
                      <TableCell className="hidden md:table-cell">
                        <Badge variant="secondary" className="capitalize">
                          {targetTypeLabel(t, r.target_type)}
                        </Badge>
                      </TableCell>
                      <TableCell>
                        <Badge variant="outline">{reasonText(t, r.reason)}</Badge>
                      </TableCell>
                      <TableCell className="hidden text-sm text-muted-foreground lg:table-cell">
                        {r.reported_by}
                      </TableCell>
                      <TableCell className="hidden text-sm text-muted-foreground sm:table-cell">
                        {timeAgo(r.created_at, t.communityB4.time, lang)}
                      </TableCell>
                      <TableCell>
                        <div className="flex flex-wrap items-center gap-1">
                          <Badge className={reportStatusColor[r.status]}>
                            {reportStatusLabel(t, r.status)}
                          </Badge>
                          {actionLabel(t, r.action) && (
                            <Badge
                              variant="outline"
                              className="gap-1"
                              title={t.adminCommunity.actionTaken}
                            >
                              {r.action === "ban" ? (
                                <Ban className="h-3 w-3" />
                              ) : r.action === "delete" ? (
                                <Trash2 className="h-3 w-3" />
                              ) : (
                                <EyeOff className="h-3 w-3" />
                              )}
                              {actionLabel(t, r.action)}
                            </Badge>
                          )}
                        </div>
                      </TableCell>
                      <TableCell className="text-end">
                        {r.status !== "open" ? (
                          <span className="text-muted-foreground">-</span>
                        ) : (
                          <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                              <Button
                                variant="ghost"
                                size="icon"
                                data-testid={`report-actions-${r.id}`}
                                aria-label={t.adminCommunity.actions}
                              >
                                <MoreHorizontal className="h-4 w-4" />
                              </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                              <DropdownMenuItem
                                onClick={() =>
                                  reportMutation.mutate({ id: r.id, status: "reviewed" })
                                }
                              >
                                <Check className="h-4 w-4" /> {t.adminCommunity.markReviewed}
                              </DropdownMenuItem>
                              <DropdownMenuItem
                                onClick={() =>
                                  reportMutation.mutate({ id: r.id, status: "dismissed" })
                                }
                              >
                                <X className="h-4 w-4" /> {t.adminCommunity.dismiss}
                              </DropdownMenuItem>
                              {r.target_type === "thread" && (
                                <DropdownMenuItem
                                  data-testid="report-action-hide"
                                  onClick={() =>
                                    reportMutation.mutate({
                                      id: r.id,
                                      status: "reviewed",
                                      action: "hide",
                                    })
                                  }
                                >
                                  <EyeOff className="h-4 w-4" /> {t.adminCommunity.hideContent}
                                </DropdownMenuItem>
                              )}
                              {hasStoredContent(r.target_type) && (
                                <DropdownMenuItem
                                  data-testid="report-action-delete"
                                  className="text-destructive"
                                  onClick={() =>
                                    reportMutation.mutate({
                                      id: r.id,
                                      status: "reviewed",
                                      action: "delete",
                                    })
                                  }
                                >
                                  <Trash2 className="h-4 w-4" /> {t.adminCommunity.deleteContent}
                                </DropdownMenuItem>
                              )}
                              {hasStoredContent(r.target_type) && (
                                <DropdownMenuItem
                                  className="text-destructive"
                                  onClick={() => setBanTarget(r)}
                                >
                                  <Ban className="h-4 w-4" /> {t.adminCommunity.banAuthor}
                                </DropdownMenuItem>
                              )}
                            </DropdownMenuContent>
                          </DropdownMenu>
                        )}
                      </TableCell>
                    </TableRow>
                  ))}
                  {!reports.isLoading && (reports.data?.data.length ?? 0) === 0 && (
                    <TableRow>
                      <TableCell colSpan={7} className="py-10 text-center text-muted-foreground">
                        {t.adminCommunity.noReports}
                      </TableCell>
                    </TableRow>
                  )}
                </TableBody>
              </Table>
            )}
            {(reports.data?.last_page ?? 1) > 1 && (
              <div className="flex items-center justify-between gap-3 border-t border-border/70 px-5 py-3 text-sm">
                <Button
                  variant="outline"
                  size="sm"
                  disabled={reportPage <= 1}
                  onClick={() => setReportPage((p) => Math.max(1, p - 1))}
                >
                  {t.communityB4.admin.previous}
                </Button>
                <span className="text-muted-foreground">
                  {fill(t.communityB4.admin.pageOf, {
                    page: reports.data?.current_page ?? reportPage,
                    last: reports.data?.last_page ?? 1,
                  })}
                </span>
                <Button
                  variant="outline"
                  size="sm"
                  disabled={reportPage >= (reports.data?.last_page ?? 1)}
                  onClick={() => setReportPage((p) => p + 1)}
                >
                  {t.communityB4.admin.next}
                </Button>
              </div>
            )}
          </Card>

          <AlertDialog
            open={!!banTarget}
            onOpenChange={(o) => {
              if (!o) setBanTarget(null);
            }}
          >
            <AlertDialogContent>
              <AlertDialogHeader>
                <AlertDialogTitle>{t.adminCommunity.banConfirmTitle}</AlertDialogTitle>
                <AlertDialogDescription>
                  {fill(t.adminCommunity.banConfirmBody, {
                    type: targetTypeLabel(t, banTarget?.target_type ?? "thread").toLowerCase(),
                  })}
                </AlertDialogDescription>
              </AlertDialogHeader>
              {banTarget && (
                <p className="truncate rounded-lg bg-secondary px-3 py-2 text-sm font-medium">
                  {banTarget.target_title ??
                    `${targetTypeLabel(t, banTarget.target_type)} #${banTarget.target_id}`}
                </p>
              )}
              <AlertDialogFooter>
                <AlertDialogCancel disabled={reportMutation.isPending}>
                  {t.adminCommunity.cancel}
                </AlertDialogCancel>
                <AlertDialogAction
                  className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
                  disabled={reportMutation.isPending}
                  onClick={(e) => {
                    e.preventDefault();
                    if (banTarget)
                      reportMutation.mutate({
                        id: banTarget.id,
                        status: "reviewed",
                        action: "ban",
                      });
                  }}
                >
                  <Ban className="h-4 w-4" /> {t.adminCommunity.banConfirm}
                </AlertDialogAction>
              </AlertDialogFooter>
            </AlertDialogContent>
          </AlertDialog>
        </TabsContent>

        <TabsContent value="threads">
          <Card className="mb-4 border-border/70 p-4 shadow-soft">
            <div className="grid gap-3 md:grid-cols-3">
              <div className="relative md:col-span-2">
                <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                <Input
                  placeholder={t.adminCommunity.searchPlaceholder}
                  className="ps-9"
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                />
              </div>
              <Select value={threadStatus} onValueChange={setThreadStatus}>
                <SelectTrigger>
                  <SelectValue placeholder={t.adminCommunity.status} />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">{t.adminCommunity.allStatuses}</SelectItem>
                  <SelectItem value="published">{t.adminCommunity.published}</SelectItem>
                  <SelectItem value="hidden">{t.adminCommunity.hidden}</SelectItem>
                </SelectContent>
              </Select>
            </div>
          </Card>

          <Card className="border-border/70 shadow-soft">
            <div className="border-b border-border/70 px-5 py-3">
              <h3 className="font-bold">
                {fill(t.adminCommunity.threadsCount, { count: threads.data?.length ?? 0 })}
              </h3>
            </div>
            {threads.isError ? (
              <ErrorRow
                message={t.adminCommunity.threadsLoadError}
                onRetry={() => threads.refetch()}
              />
            ) : (
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>{t.adminCommunity.thread}</TableHead>
                    <TableHead className="hidden md:table-cell">
                      {t.adminCommunity.author}
                    </TableHead>
                    <TableHead className="hidden sm:table-cell">
                      {t.adminCommunity.category}
                    </TableHead>
                    <TableHead className="hidden lg:table-cell">
                      {t.adminCommunity.replies}
                    </TableHead>
                    <TableHead className="hidden sm:table-cell">
                      {t.adminCommunity.lastActivity}
                    </TableHead>
                    <TableHead>{t.adminCommunity.status}</TableHead>
                    <TableHead className="text-end">{t.adminCommunity.actions}</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {threads.isLoading && (
                    <TableRow>
                      <TableCell colSpan={7} className="py-10 text-center text-muted-foreground">
                        {t.adminCommunity.loadingThreads}
                      </TableCell>
                    </TableRow>
                  )}
                  {threads.data?.map((th) => (
                    <TableRow key={th.id}>
                      <TableCell className="font-medium">
                        <span className="flex items-center gap-2">
                          {th.pinned && <Pin className="h-3.5 w-3.5 text-primary" />}
                          {th.title}
                        </span>
                      </TableCell>
                      <TableCell className="hidden text-sm md:table-cell">{th.author}</TableCell>
                      <TableCell className="hidden sm:table-cell">
                        <Badge variant="secondary">{th.category}</Badge>
                      </TableCell>
                      <TableCell className="hidden text-sm text-muted-foreground lg:table-cell">
                        {th.replies}
                      </TableCell>
                      <TableCell className="hidden text-sm text-muted-foreground sm:table-cell">
                        {th.last_activity}
                      </TableCell>
                      <TableCell>
                        {th.reported ? (
                          <Badge className="bg-destructive text-destructive-foreground">
                            {t.adminCommunity.reported}
                          </Badge>
                        ) : th.status === "hidden" ? (
                          <Badge variant="secondary">{t.adminCommunity.hidden}</Badge>
                        ) : (
                          <Badge className="bg-success text-primary-foreground">
                            {t.adminCommunity.published}
                          </Badge>
                        )}
                      </TableCell>
                      <TableCell className="text-end">
                        <DropdownMenu>
                          <DropdownMenuTrigger asChild>
                            <Button variant="ghost" size="icon">
                              <MoreHorizontal className="h-4 w-4" />
                            </Button>
                          </DropdownMenuTrigger>
                          <DropdownMenuContent align="end">
                            <DropdownMenuItem
                              onClick={() =>
                                threadMutation.mutate({ id: th.id, pinned: !th.pinned })
                              }
                            >
                              <Pin className="h-4 w-4" />{" "}
                              {th.pinned ? t.adminCommunity.unpin : t.adminCommunity.pin}
                            </DropdownMenuItem>
                            <DropdownMenuItem
                              onClick={() =>
                                threadMutation.mutate({
                                  id: th.id,
                                  status: th.status === "hidden" ? "published" : "hidden",
                                })
                              }
                            >
                              {th.status === "hidden" ? (
                                <Eye className="h-4 w-4" />
                              ) : (
                                <EyeOff className="h-4 w-4" />
                              )}
                              {th.status === "hidden"
                                ? t.adminCommunity.publish
                                : t.adminCommunity.hide}
                            </DropdownMenuItem>
                            <DropdownMenuItem
                              className="text-destructive"
                              onClick={() => threadMutation.mutate({ id: th.id, remove: true })}
                            >
                              <Trash2 className="h-4 w-4" /> {t.adminCommunity.delete}
                            </DropdownMenuItem>
                          </DropdownMenuContent>
                        </DropdownMenu>
                      </TableCell>
                    </TableRow>
                  ))}
                  {!threads.isLoading && (threads.data?.length ?? 0) === 0 && (
                    <TableRow>
                      <TableCell colSpan={7} className="py-10 text-center text-muted-foreground">
                        {t.adminCommunity.noThreads}
                      </TableCell>
                    </TableRow>
                  )}
                </TableBody>
              </Table>
            )}
          </Card>
        </TabsContent>
      </Tabs>
    </AppShell>
  );
}

function ErrorRow({ message, onRetry }: { message: string; onRetry: () => void }) {
  const { t } = useAppT();
  return (
    <div className="flex flex-col items-center gap-3 p-10 text-center">
      <AlertCircle className="h-6 w-6 text-destructive" />
      <p className="text-sm text-muted-foreground">{message}</p>
      <Button variant="outline" size="sm" onClick={onRetry}>
        {t.adminCommunity.tryAgain}
      </Button>
    </div>
  );
}
