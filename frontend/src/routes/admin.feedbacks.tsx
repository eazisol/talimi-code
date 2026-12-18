import { useMemo, useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { AppShell } from "@/components/app/AppShell";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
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
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from "@/components/ui/dialog";
import {
  Star,
  Search,
  MessageSquare,
  Video,
  ThumbsUp,
  ThumbsDown,
  MessageCircle,
  AlertTriangle,
  Ban,
  ShieldAlert,
  Loader2,
} from "lucide-react";
import { SupportReportsPanel } from "@/components/admin/SupportReportsPanel";
import { ContactMessagesPanel } from "@/components/admin/ContactMessagesPanel";
import { PlatformFeedbackPanel } from "@/components/admin/PlatformFeedbackPanel";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { fetchAdminFeedbacks, tintFor, updatePerson, type AdminFeedback } from "@/lib/admin-api";
import { errorMessage } from "@/lib/api";
import { toast } from "sonner";
import { fill, useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/admin/feedbacks")({
  head: () => ({
    meta: [
      { title: "Feedbacks — Admin — Talimi" },
      {
        name: "description",
        content:
          "Session feedback from students and problem reports sent from the in-app assistant.",
      },
    ],
  }),
  component: AdminFeedbacks,
});

function Stars({ n }: { n: number }) {
  return (
    <div className="flex gap-0.5">
      {Array.from({ length: 5 }).map((_, i) => (
        <Star
          key={i}
          className={`h-4 w-4 ${i < n ? "fill-chart-4 text-chart-4" : "text-muted-foreground/30"}`}
        />
      ))}
    </div>
  );
}

type SuspendTarget = { mentor: string; userId: number | null };

function AdminFeedbacks() {
  const { t } = useAppT();
  const queryClient = useQueryClient();
  const [search, setSearch] = useState("");
  const [type, setType] = useState("all");
  const [rec, setRec] = useState("all");
  const [flagOnly, setFlagOnly] = useState(false);
  const [suspendTarget, setSuspendTarget] = useState<SuspendTarget | null>(null);
  const [suspendReason, setSuspendReason] = useState("");

  const { data, isLoading, isError, error } = useQuery({
    queryKey: ["admin", "feedbacks"],
    queryFn: fetchAdminFeedbacks,
  });

  const feedbacks: AdminFeedback[] = data?.data ?? [];
  const stats = data?.stats;

  const suspend = useMutation({
    mutationFn: ({ userId }: { userId: number; reason: string }) =>
      updatePerson(String(userId), { status: "suspended" }),
    onSuccess: (_r, vars) => {
      toast.success(t.adminFeedbacks.suspended, {
        description: fill(t.adminFeedbacks.reasonRecorded, { reason: vars.reason }),
      });
      queryClient.invalidateQueries({ queryKey: ["admin", "feedbacks"] });
      queryClient.invalidateQueries({ queryKey: ["admin", "people"] });
      setSuspendTarget(null);
      setSuspendReason("");
    },
    onError: (cause) => toast.error(errorMessage(cause, t.adminFeedbacks.suspendError)),
  });

  const rows = useMemo(() => {
    const list: AdminFeedback[] = data?.data ?? [];
    const q = search.trim().toLowerCase();
    return list.filter((f) => {
      if (
        q &&
        !(
          f.student.toLowerCase().includes(q) ||
          f.mentor.toLowerCase().includes(q) ||
          f.topic.toLowerCase().includes(q) ||
          f.comment.toLowerCase().includes(q)
        )
      )
        return false;
      if (type !== "all" && f.type !== type) return false;
      if (rec === "yes" && !f.recommend) return false;
      if (rec === "no" && f.recommend) return false;
      if (flagOnly && f.reasons.length === 0) return false;
      return true;
    });
  }, [search, type, rec, flagOnly, data]);

  const kpis = [
    {
      label: t.adminFeedbacks.total,
      value: String(stats?.total ?? 0),
      icon: MessageCircle,
      tint: "bg-chart-1",
    },
    {
      label: t.adminFeedbacks.needsReview,
      value: String(stats?.flagged ?? 0),
      icon: ShieldAlert,
      tint: "bg-destructive",
    },
    {
      label: t.adminFeedbacks.avgRating,
      value: stats?.avg_rating != null ? String(stats.avg_rating) : "—",
      icon: Star,
      tint: "bg-chart-4",
    },
    {
      label: t.adminFeedbacks.wouldRecommend,
      value: `${stats?.recommend_pct ?? 0}%`,
      icon: ThumbsUp,
      tint: "bg-success",
    },
  ];

  const confirmSuspend = () => {
    if (!suspendTarget || !suspendReason.trim()) {
      toast.error(t.adminFeedbacks.reasonRequired);
      return;
    }
    if (!suspendTarget.userId) {
      toast.error(t.adminFeedbacks.noLinkedAccount);
      return;
    }
    suspend.mutate({ userId: suspendTarget.userId, reason: suspendReason.trim() });
  };

  return (
    <AppShell title={t.adminFeedbacks.pageTitle} role="admin" activeLabel="Feedbacks">
      <Tabs defaultValue="sessions">
        <TabsList className="mb-6">
          <TabsTrigger value="sessions">{t.adminFeedbacks.sessionFeedback}</TabsTrigger>
          <TabsTrigger value="reports">{t.adminFeedbacks.problemReports}</TabsTrigger>
          <TabsTrigger value="private">{t.platformFeedback.tab}</TabsTrigger>
          <TabsTrigger value="contact">{t.adminFeedbacks.contactTab}</TabsTrigger>
        </TabsList>
        <TabsContent value="private">
          <PlatformFeedbackPanel />
        </TabsContent>
        <TabsContent value="contact">
          <ContactMessagesPanel />
        </TabsContent>
        <TabsContent value="reports">
          <SupportReportsPanel />
        </TabsContent>
        <TabsContent value="sessions">
          <div className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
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
            <div className="grid gap-3 md:grid-cols-5">
              <div className="relative md:col-span-2">
                <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                <Input
                  placeholder={t.adminFeedbacks.searchPlaceholder}
                  className="ps-9"
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                />
              </div>
              <Select value={type} onValueChange={setType}>
                <SelectTrigger>
                  <SelectValue placeholder={t.adminFeedbacks.type} />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">{t.adminFeedbacks.allTypes}</SelectItem>
                  <SelectItem value="zoom">{t.adminFeedbacks.zoomCall}</SelectItem>
                  <SelectItem value="chat">{t.adminFeedbacks.chat}</SelectItem>
                </SelectContent>
              </Select>
              <Select value={rec} onValueChange={setRec}>
                <SelectTrigger>
                  <SelectValue placeholder={t.adminFeedbacks.recommendation} />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">{t.adminFeedbacks.all}</SelectItem>
                  <SelectItem value="yes">{t.adminFeedbacks.recommended}</SelectItem>
                  <SelectItem value="no">{t.adminFeedbacks.notRecommended}</SelectItem>
                </SelectContent>
              </Select>
              <Button
                variant={flagOnly ? "default" : "outline"}
                onClick={() => setFlagOnly((v) => !v)}
                className="gap-2"
              >
                <AlertTriangle className="h-4 w-4" />
                {flagOnly ? t.adminFeedbacks.showingFlagged : t.adminFeedbacks.needsReviewOnly}
              </Button>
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
                {errorMessage(error, t.adminFeedbacks.loadError)}
              </p>
            </Card>
          )}

          {!isLoading && !isError && (
            <div className="space-y-3">
              {rows.map((f) => {
                const isSuspended = f.mentor_suspended;
                return (
                  <Card
                    key={f.id}
                    className={`border-border/70 p-4 shadow-soft ${f.reasons.length ? "border-s-4 border-s-destructive bg-destructive/5" : ""}`}
                  >
                    <div className="flex items-start gap-3">
                      <Avatar className="h-10 w-10 shrink-0">
                        <AvatarFallback
                          className={`${tintFor(f.id)} text-xs font-bold text-primary-foreground`}
                        >
                          {f.student_initials}
                        </AvatarFallback>
                      </Avatar>
                      <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-2">
                          <p className="font-semibold">{f.student}</p>
                          <span className="text-sm text-muted-foreground">→ {f.mentor}</span>
                          <Badge variant="secondary" className="gap-1">
                            {f.type === "zoom" ? (
                              <Video className="h-3 w-3" />
                            ) : (
                              <MessageSquare className="h-3 w-3" />
                            )}
                            {f.type === "zoom" ? t.adminFeedbacks.zoom : t.adminFeedbacks.chat}
                          </Badge>
                          <Stars n={f.rating} />
                          <span className="text-xs text-muted-foreground">{f.date ?? "—"}</span>
                          {f.reasons.length > 0 && (
                            <Badge variant="destructive" className="gap-1">
                              <AlertTriangle className="h-3 w-3" />
                              {t.adminFeedbacks.needsReview}
                            </Badge>
                          )}
                          {isSuspended && (
                            <Badge
                              variant="outline"
                              className="gap-1 border-destructive/40 text-destructive"
                            >
                              <Ban className="h-3 w-3" />
                              {t.adminFeedbacks.mentorSuspended}
                            </Badge>
                          )}
                          <Badge
                            className="ms-auto gap-1"
                            variant={f.recommend ? "secondary" : "destructive"}
                          >
                            {f.recommend ? (
                              <ThumbsUp className="h-3 w-3" />
                            ) : (
                              <ThumbsDown className="h-3 w-3" />
                            )}
                            {f.recommend ? t.adminFeedbacks.recommends : t.adminFeedbacks.wouldNot}
                          </Badge>
                        </div>
                        <p className="mt-1 text-sm font-medium text-foreground/80">{f.topic}</p>
                        <p className="mt-1 text-sm text-muted-foreground">{f.comment}</p>
                        {f.reasons.length > 0 && (
                          <div className="mt-2 flex flex-wrap items-center gap-2">
                            {f.reasons.map((r) => (
                              <Badge
                                key={r}
                                variant="outline"
                                className="border-destructive/40 text-destructive"
                              >
                                {r}
                              </Badge>
                            ))}
                            {f.repeat_count >= 2 && (
                              <span className="text-xs text-muted-foreground">
                                {fill(t.adminFeedbacks.complaintsFor, {
                                  count: f.repeat_count,
                                  mentor: f.mentor,
                                })}
                              </span>
                            )}
                            <Button
                              size="sm"
                              variant="destructive"
                              className="ms-auto gap-1"
                              disabled={isSuspended || !f.mentor_user_id}
                              onClick={() => {
                                setSuspendTarget({ mentor: f.mentor, userId: f.mentor_user_id });
                                setSuspendReason("");
                              }}
                            >
                              <Ban className="h-3.5 w-3.5" />
                              {isSuspended
                                ? t.adminFeedbacks.suspendedLabel
                                : t.adminFeedbacks.suspendMentor}
                            </Button>
                          </div>
                        )}
                      </div>
                    </div>
                  </Card>
                );
              })}
              {rows.length === 0 && (
                <p className="py-10 text-center text-muted-foreground">
                  {feedbacks.length === 0 ? t.adminFeedbacks.noFeedback : t.adminFeedbacks.noMatch}
                </p>
              )}
            </div>
          )}
        </TabsContent>
      </Tabs>

      <Dialog
        open={!!suspendTarget}
        onOpenChange={(o) => {
          if (!o) {
            setSuspendTarget(null);
            setSuspendReason("");
          }
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>
              {fill(t.adminFeedbacks.suspendTitle, { mentor: suspendTarget?.mentor ?? "" })}
            </DialogTitle>
            <DialogDescription>{t.adminFeedbacks.suspendBody}</DialogDescription>
          </DialogHeader>
          <div className="space-y-2">
            <Label htmlFor="suspend-reason">{t.adminFeedbacks.reasonLabel}</Label>
            <Textarea
              id="suspend-reason"
              placeholder={t.adminFeedbacks.reasonPlaceholder}
              value={suspendReason}
              onChange={(e) => setSuspendReason(e.target.value)}
              rows={4}
            />
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setSuspendTarget(null)}>
              {t.adminFeedbacks.cancel}
            </Button>
            <Button
              variant="destructive"
              onClick={confirmSuspend}
              disabled={suspend.isPending}
              className="gap-1"
            >
              {suspend.isPending ? (
                <Loader2 className="h-4 w-4 animate-spin" />
              ) : (
                <Ban className="h-4 w-4" />
              )}{" "}
              {t.adminFeedbacks.confirmSuspend}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </AppShell>
  );
}
