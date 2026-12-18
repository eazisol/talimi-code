import { useState } from "react";
import { PendingRatingsCard } from "@/components/sessions/PendingRatingsCard";
import { createFileRoute, Link } from "@tanstack/react-router";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { AppShell, ProviderStatusCard } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
  DialogTrigger,
} from "@/components/ui/dialog";
import {
  CalendarDays,
  Users,
  Star,
  MessageSquare,
  DollarSign,
  Clock,
  Video,
  CheckCircle2,
  ArrowRight,
  TrendingUp,
  Pencil,
  Eye,
  Wallet,
} from "lucide-react";
import { cn } from "@/lib/utils";
import { useAuth } from "@/lib/auth";
import { isFirstVisit } from "@/lib/first-visit";
import { fill, useAppT, errorMessage } from "@/lib/i18n-app";
import { CONVERSATIONS_UNREAD_KEY } from "@/lib/message-unread";
import { sessionHasEnded } from "@/lib/session-phase";
import { mentorApi } from "@/lib/mentor-api";
import {
  AVATAR_TINTS,
  formatSession,
  initialsOf,
  messagesApi,
  reviewsApi,
  sessionsApi,
  type SessionDto,
} from "@/lib/sessions-api";
import { fetchMentorEarningsSummary } from "@/lib/admin-api";
import { zonedDateString, zonedParts } from "@/lib/timezone";

export const Route = createFileRoute("/mentor/")({
  head: () => ({
    meta: [
      { title: "Provider Dashboard — Talimi" },
      {
        name: "description",
        content: "Manage your services, pricing, availability, sessions and earnings on Talimi.",
      },
    ],
  }),
  component: MentorDashboard,
});

const DASH = "—";
const monthKey = (iso: string) => {
  const p = zonedParts(new Date(iso));
  return p.year * 100 + p.month;
};

/**
 * The provider home. Everything on it comes from the provider's own API data (profile, sessions,
 * students, reviews, availability, conversations, earnings summary). While a request is loading or
 * has failed a figure shows a dash, and an empty list shows an empty state: no figure is invented.
 */
function MentorDashboard() {
  const { t } = useAppT();
  const auth = useAuth();
  const queryClient = useQueryClient();
  const q = { retry: false, staleTime: 30_000 } as const;
  const profileQ = useQuery({
    queryKey: ["mentor", "dash", "profile"],
    queryFn: mentorApi.myProfile,
    ...q,
  });
  const sessionsQ = useQuery({
    queryKey: ["mentor", "dash", "sessions"],
    queryFn: () => sessionsApi.list({ scope: "mentor" }),
    ...q,
  });
  const studentsQ = useQuery({
    queryKey: ["mentor", "dash", "students"],
    queryFn: sessionsApi.students,
    ...q,
  });
  const reviewsQ = useQuery({
    queryKey: ["mentor", "dash", "reviews"],
    queryFn: () => reviewsApi.list({ mine: true }),
    ...q,
  });
  const availabilityQ = useQuery({
    queryKey: ["mentor", "dash", "availability"],
    queryFn: mentorApi.myAvailability,
    ...q,
  });
  const conversationsQ = useQuery({
    queryKey: CONVERSATIONS_UNREAD_KEY,
    queryFn: messagesApi.conversations,
    ...q,
    // PROVIDER-D-4: the unread card follows new messages and reads without a reload.
    refetchInterval: 30_000,
    refetchOnWindowFocus: true,
  });
  const earningsQ = useQuery({
    queryKey: ["mentor", "earnings", "summary"],
    queryFn: fetchMentorEarningsSummary,
    ...q,
  });

  const profile = profileQ.data;
  const sessions = sessionsQ.data ?? [];
  const students = studentsQ.data ?? [];
  // D-5: only students with at least one confirmed (upcoming or completed) session are "active".
  const activeStudents = students.filter((s) => (s.confirmed_count ?? s.completed_count) > 0);
  const money = (n?: number) => `$${(n ?? 0).toFixed(2)}`;

  // ---- derived figures (all from the data above) ---------------------------------------------
  const now = new Date();
  const thisMonth = monthKey(now.toISOString());
  const today = zonedDateString(now);
  const monthSessions = sessions.filter(
    (s) =>
      (s.status === "upcoming" || s.status === "completed") &&
      monthKey(s.scheduled_at) === thisMonth,
  );
  const completedThisMonth = monthSessions.filter((s) => s.status === "completed").length;
  const todayCount = sessions.filter(
    (s) => s.status === "upcoming" && zonedDateString(new Date(s.scheduled_at)) === today,
  ).length;
  const pendingRequests = sessions.filter((s) => s.status === "pending");
  const agenda = sessions
    .filter((s) => s.status === "upcoming" || s.status === "pending")
    .sort((a, b) => new Date(a.scheduled_at).getTime() - new Date(b.scheduled_at).getTime())
    .slice(0, 5);
  const conversations = conversationsQ.data ?? [];
  const unread = conversations.reduce((sum, c) => sum + (c.unread_count ?? 0), 0);
  const chatsWaiting = conversations.filter((c) => (c.unread_count ?? 0) > 0).length;
  const latestReviews = (reviewsQ.data ?? [])
    .filter((r) => r.status === "published")
    .sort((a, b) => (b.created_at ?? "").localeCompare(a.created_at ?? ""))
    .slice(0, 2);
  const availableDays = new Set((availabilityQ.data?.data ?? []).map((r) => r.weekday));
  const ready = (query: { isSuccess: boolean }) => query.isSuccess;

  const stats = [
    {
      label: t.mentor.activeStudents,
      value: ready(studentsQ) ? String(activeStudents.length) : DASH,
      icon: Users,
      tint: "bg-chart-1",
      delta: ready(studentsQ)
        ? fill(t.mentor.withUpcoming, { count: activeStudents.filter((s) => s.next_session_at).length })
        : "",
    },
    {
      label: t.mentor.sessionsThisMonth,
      value: ready(sessionsQ) ? String(monthSessions.length) : DASH,
      icon: Video,
      tint: "bg-chart-3",
      delta: ready(sessionsQ) ? fill(t.mentor.completedCount, { count: completedThisMonth }) : "",
    },
    {
      label: t.mentor.avgRating,
      value:
        ready(profileQ) && (profile?.reviews ?? 0) > 0 ? (profile?.rating ?? 0).toFixed(1) : DASH,
      icon: Star,
      tint: "bg-chart-2",
      delta: ready(profileQ) ? fill(t.mentor.reviewsCount, { count: profile?.reviews ?? 0 }) : "",
    },
    {
      label: t.mentor.earningsMtd,
      value: ready(earningsQ) ? money(earningsQ.data?.this_month) : DASH,
      icon: DollarSign,
      tint: "bg-chart-4",
      delta: ready(earningsQ)
        ? `${t.mentorEarnings.pending}: ${money(earningsQ.data?.pending)}`
        : "",
    },
  ];

  // ---- pricing editor (saves through the same profile endpoint as Settings) ------------------
  const [pricingOpen, setPricingOpen] = useState(false);
  const [draftChat, setDraftChat] = useState("0");
  const [draftZoom, setDraftZoom] = useState("0");
  const [savingPricing, setSavingPricing] = useState(false);

  async function savePricing() {
    setSavingPricing(true);
    try {
      const next = await mentorApi.updateMyProfile({
        chat_price: Number(draftChat) || 0,
        zoom_price: Number(draftZoom) || 0,
      });
      queryClient.setQueryData(["mentor", "dash", "profile"], { ...profile, ...next });
      toast.success(t.mentorB4.saved);
      setPricingOpen(false);
    } catch (cause) {
      toast.error(errorMessage(cause, t.mentorB4.saveFailed));
    } finally {
      setSavingPricing(false);
    }
  }

  // ---- accept / decline a request ------------------------------------------------------------
  const [acting, setActing] = useState<number | null>(null);
  async function actOn(session: SessionDto, action: "accept" | "decline") {
    setActing(session.id);
    try {
      const updated = await sessionsApi.act(session.id, action);
      queryClient.setQueryData<SessionDto[]>(["mentor", "dash", "sessions"], (prev) =>
        (prev ?? []).map((s) => (s.id === session.id ? { ...s, ...updated } : s)),
      );
      toast.success(action === "accept" ? t.mentorSessions.accepted : t.mentorSessions.declined);
    } catch (cause) {
      toast.error(errorMessage(cause, t.mentorSessions.updateError));
    } finally {
      setActing(null);
    }
  }

  const whenLabel = (s: SessionDto) => {
    const f = formatSession(s.scheduled_at);
    return `${f.date} · ${f.time}`;
  };
  const prices = [
    {
      icon: MessageSquare,
      name: t.mentor.chat,
      hint: t.mentor.chatHint,
      value: profile?.chat_price,
    },
    { icon: Video, name: t.mentor.zoomCall, hint: t.mentor.zoomHint, value: profile?.zoom_price },
  ];

  return (
    <AppShell
      title={t.mentor.pageTitle}
      role="mentor"
      activeLabel="Dashboard"
      action={
        <Button asChild variant="hero" size="sm" className="gap-1.5">
          <Link to="/mentor/profile">
            <Eye className="h-4 w-4" />{" "}
            <span>{t.mentor.viewPublicProfile}</span>
          </Link>
        </Button>
      }
    >
      {/* Provider status: pending review, rejected, or approved but plan not yet active. */}
      {auth.user?.role === "mentor" && auth.user.provider && !auth.user.provider.active && (
        <ProviderStatusCard status={auth.user.provider} compact />
      )}

      <PendingRatingsCard />

      {/* Welcome */}
      <div className="mb-6 overflow-hidden rounded-2xl bg-gradient-cta p-6 text-primary-foreground shadow-glow sm:p-8">
        {profile?.profession && (
          <Badge className="mb-2 bg-background/20 text-primary-foreground">
            {profile.profession}
          </Badge>
        )}
        <h2 className="font-display text-2xl font-extrabold sm:text-3xl">
          {fill(isFirstVisit(auth.user?.created_at) ? t.mentor.welcomeFirst : t.mentor.welcome, {
            name: auth.user?.name ?? "",
          })}
        </h2>
        {ready(sessionsQ) && ready(conversationsQ) && (
          <p className="mt-2 max-w-xl text-primary-foreground/85">
            {fill(t.mentor.heroBody, {
              sessions: todayCount,
              chats: chatsWaiting,
              requests: pendingRequests.length,
            })}
          </p>
        )}
        <Button
          asChild
          size="lg"
          className="mt-5 bg-background text-primary hover:bg-background/90"
        >
          <Link to="/mentor/students">
            <Users className="h-4 w-4" /> {t.mentor.viewStudents}
          </Link>
        </Button>
      </div>

      {/* Stats */}
      <div className="mb-8 grid grid-cols-2 gap-3 lg:grid-cols-4">
        {stats.map((s) => (
          <Card key={s.label} className="border-border/70 p-5 shadow-soft">
            <div
              className={`grid h-11 w-11 place-items-center rounded-xl ${s.tint} text-primary-foreground`}
            >
              <s.icon className="h-5 w-5" />
            </div>
            <p className="mt-3 text-2xl font-extrabold">{s.value}</p>
            <p className="text-sm text-muted-foreground">{s.label}</p>
            {s.delta && (
              <p className="mt-1 flex items-center gap-1 text-xs font-medium text-success">
                <TrendingUp className="h-3 w-3" /> {s.delta}
              </p>
            )}
          </Card>
        ))}
      </div>

      {/* Services & pricing + Availability */}
      <div className="mb-8 grid gap-6 lg:grid-cols-2">
        <Card className="min-w-0 border-border/70 p-6 shadow-soft">
          <div className="flex items-center justify-between">
            <h3 className="text-lg font-bold">{t.mentor.servicesPricing}</h3>
            <Dialog
              open={pricingOpen}
              onOpenChange={(o) => {
                setPricingOpen(o);
                if (o) {
                  setDraftChat(String(profile?.chat_price ?? 0));
                  setDraftZoom(String(profile?.zoom_price ?? 0));
                }
              }}
            >
              <DialogTrigger asChild>
                <Button variant="outline" size="sm" disabled={!profile}>
                  <Pencil className="h-4 w-4" /> {t.mentor.edit}
                </Button>
              </DialogTrigger>
              <DialogContent>
                <DialogHeader>
                  <DialogTitle>{t.mentor.editServices}</DialogTitle>
                  <DialogDescription>{t.mentor.editServicesBody}</DialogDescription>
                </DialogHeader>
                <div className="space-y-4">
                  <div>
                    <label className="mb-1.5 flex items-center gap-1.5 text-sm font-medium">
                      <MessageSquare className="h-4 w-4 text-primary" /> {t.mentor.chatPerQuestion}
                    </label>
                    <Input
                      type="number"
                      min="0"
                      value={draftChat}
                      onChange={(e) => setDraftChat(e.target.value)}
                    />
                  </div>
                  <div>
                    <label className="mb-1.5 flex items-center gap-1.5 text-sm font-medium">
                      <Video className="h-4 w-4 text-primary" /> {t.mentor.zoomPer30}
                    </label>
                    <Input
                      type="number"
                      min="0"
                      value={draftZoom}
                      onChange={(e) => setDraftZoom(e.target.value)}
                    />
                  </div>
                </div>
                <DialogFooter>
                  <Button variant="brand" onClick={savePricing} disabled={savingPricing}>
                    {t.mentor.savePricing}
                  </Button>
                </DialogFooter>
              </DialogContent>
            </Dialog>
          </div>
          <div className="mt-4 grid gap-3 sm:grid-cols-2">
            {prices.map((p) => (
              <div key={p.name} className="rounded-xl border border-border/70 p-4">
                <p className="flex items-center gap-2 font-semibold">
                  <p.icon className="h-4 w-4 text-primary" /> {p.name}
                </p>
                <p className="mt-1 text-xs text-muted-foreground">{p.hint}</p>
                <p className="mt-3 font-display text-2xl font-bold">
                  {ready(profileQ) ? `$${p.value ?? 0}` : DASH}
                </p>
              </div>
            ))}
          </div>
        </Card>

        <Card className="min-w-0 border-border/70 p-6 shadow-soft">
          <div className="flex items-center gap-2">
            <CalendarDays className="h-5 w-5 text-primary" />
            <h3 className="text-lg font-bold">{t.mentor.weeklyAvailability}</h3>
          </div>
          <p className="mt-1 text-sm text-muted-foreground">
            {ready(availabilityQ) && availableDays.size === 0
              ? t.mentor.noAvailability
              : t.mentor.availabilityHintLive}
          </p>
          <div className="mt-4 flex flex-wrap gap-2">
            {t.mentor.weekdays.map((d, i) => {
              const on = availableDays.has(i);
              return (
                <div
                  key={d}
                  className={cn(
                    "flex h-16 w-14 flex-col items-center justify-center rounded-xl border text-xs font-medium",
                    on ? "border-primary bg-secondary" : "border-border text-muted-foreground",
                  )}
                >
                  {d}
                  {on && <CheckCircle2 className="mt-1 h-4 w-4 text-success" />}
                </div>
              );
            })}
          </div>
          <Button asChild variant="outline" size="sm" className="mt-4">
            <Link to="/mentor/settings">
              {t.mentorSettings.pageTitle} <ArrowRight className="h-4 w-4 rtl:rotate-180" />
            </Link>
          </Button>
        </Card>
      </div>

      <div className="grid gap-6 lg:grid-cols-3">
        {/* Upcoming sessions */}
        <div className="min-w-0 lg:col-span-2">
          <div className="mb-3 flex items-center justify-between">
            <h3 className="text-lg font-bold">{t.mentor.upcomingPending}</h3>
            <Link
              to="/mentor/sessions"
              className="text-sm font-medium text-primary hover:underline"
            >
              {t.mentor.fullSchedule}
            </Link>
          </div>
          <div className="space-y-3">
            {agenda.length === 0 && (
              <Card className="border-dashed p-8 text-center text-sm text-muted-foreground">
                {t.mentorSessions.empty}
              </Card>
            )}
            {agenda.map((s, i) => (
              <Card key={s.id} className="flex items-center gap-4 border-border/70 p-4 shadow-soft">
                <Avatar className="h-11 w-11 shrink-0">
                  <AvatarFallback
                    className={`${AVATAR_TINTS[i % AVATAR_TINTS.length]} font-bold text-primary-foreground`}
                  >
                    {initialsOf(s.student.name)}
                  </AvatarFallback>
                </Avatar>
                <div className="min-w-0 flex-1">
                  <p className="truncate font-semibold">
                    {s.student.name ?? t.mentorSessions.student}
                  </p>
                  <p className="truncate text-sm text-muted-foreground">
                    {s.topic || t.mentorSessions.defaultTopic}
                  </p>
                  <p className="mt-0.5 flex items-center gap-1 text-xs text-muted-foreground">
                    {s.type === "zoom" ? (
                      <Video className="h-3 w-3" />
                    ) : (
                      <MessageSquare className="h-3 w-3" />
                    )}{" "}
                    {whenLabel(s)}
                  </p>
                </div>
                <Badge
                  variant={s.status === "upcoming" ? "secondary" : "outline"}
                  className="shrink-0 gap-1"
                >
                  {s.status === "upcoming" ? (
                    <CheckCircle2 className="h-3 w-3 text-success" />
                  ) : (
                    <Clock className="h-3 w-3" />
                  )}
                  {s.status === "upcoming"
                    ? sessionHasEnded(s)
                      ? t.mentorSessions.statusAwaiting
                      : t.mentor.confirmed
                    : t.mentor.pending}
                </Badge>
                {s.type === "zoom" && !s.meeting_url && s.status === "upcoming" && !sessionHasEnded(s) && (
                  <Badge variant="outline" className="shrink-0">
                    {t.mentorSessions.meetingPending}
                  </Badge>
                )}
                {s.type === "zoom" && s.meeting_url && s.status === "upcoming" && !sessionHasEnded(s) && (
                  <Button asChild variant="soft" size="sm" className="shrink-0 gap-1">
                    <a href={s.meeting_url} target="_blank" rel="noreferrer">
                      <Video className="h-4 w-4" /> {t.mentor.join}
                    </a>
                  </Button>
                )}
                {s.type === "chat" && s.status === "upcoming" && (
                  <Button asChild variant="soft" size="sm" className="shrink-0 gap-1">
                    <Link to="/mentor/messages">
                      <MessageSquare className="h-4 w-4" /> {t.mentor.reply}
                    </Link>
                  </Button>
                )}
              </Card>
            ))}
          </div>

          <h3 className="mb-3 mt-8 text-lg font-bold">{t.mentor.studentReviews}</h3>
          <div className="grid gap-3 sm:grid-cols-2">
            {latestReviews.length === 0 && (
              <Card className="border-dashed p-6 text-center text-sm text-muted-foreground sm:col-span-2">
                {t.mentorReviews.empty}
              </Card>
            )}
            {latestReviews.map((r) => (
              <Card key={r.id} className="min-w-0 border-border/70 p-4 shadow-soft">
                <div className="flex items-center gap-1 text-chart-2">
                  {Array.from({ length: r.rating }).map((_, i) => (
                    <Star key={i} className="h-4 w-4 fill-current" />
                  ))}
                </div>
                {r.comment && <p className="mt-2 text-sm">{r.comment}</p>}
                <p className="mt-2 text-xs font-medium text-muted-foreground">
                  — {r.student.name ?? t.mentorReviews.student}
                </p>
              </Card>
            ))}
          </div>
        </div>

        {/* Right rail */}
        <div className="min-w-0 space-y-6">
          <Card className="border-border/70 p-5 shadow-soft">
            <h3 className="font-bold">{t.mentor.incomingRequests}</h3>
            <div className="mt-4 space-y-4">
              {pendingRequests.length === 0 && (
                <p className="text-sm text-muted-foreground">{t.mentor.noRequests}</p>
              )}
              {pendingRequests.map((rq, i) => (
                <div key={rq.id} className="flex items-start gap-3">
                  <Avatar className="h-9 w-9 shrink-0">
                    <AvatarFallback
                      className={`${AVATAR_TINTS[i % AVATAR_TINTS.length]} text-sm font-bold text-primary-foreground`}
                    >
                      {initialsOf(rq.student.name)}
                    </AvatarFallback>
                  </Avatar>
                  <div className="min-w-0 flex-1">
                    <div className="flex items-center gap-1.5">
                      <p className="truncate text-sm font-semibold">
                        {rq.student.name ?? t.mentorSessions.student}
                      </p>
                      <Badge variant="outline" className="gap-1 px-1.5 py-0 text-[10px]">
                        {rq.type === "zoom" ? (
                          <Video className="h-2.5 w-2.5" />
                        ) : (
                          <MessageSquare className="h-2.5 w-2.5" />
                        )}
                        {rq.type === "zoom" ? t.mentor.zoomCall : t.mentor.chat}
                      </Badge>
                    </div>
                    <p className="truncate text-xs text-muted-foreground">
                      {rq.topic || t.mentorSessions.defaultTopic}
                    </p>
                    <p className="text-xs text-muted-foreground">{whenLabel(rq)}</p>
                    <div className="mt-2 flex gap-2">
                      <Button
                        size="sm"
                        variant="hero"
                        className="h-7 px-3 text-xs"
                        disabled={acting === rq.id}
                        onClick={() => void actOn(rq, "accept")}
                      >
                        {t.mentor.accept}
                      </Button>
                      <Button
                        size="sm"
                        variant="outline"
                        className="h-7 px-3 text-xs"
                        disabled={acting === rq.id}
                        onClick={() => void actOn(rq, "decline")}
                      >
                        {t.mentor.decline}
                      </Button>
                    </div>
                  </div>
                </div>
              ))}
            </div>
          </Card>

          <Card className="border-border/70 p-5 shadow-soft">
            <div className="flex items-center justify-between">
              <h3 className="font-bold">{t.mentor.earningsPayouts}</h3>
              <Wallet className="h-5 w-5 text-primary" />
            </div>
            <dl className="mt-3 space-y-1.5 text-sm">
              {[
                [t.mentorEarnings.pending, earningsQ.data?.pending],
                [t.mentorEarnings.thisMonth, earningsQ.data?.this_month],
              ].map(([label, value]) => (
                <div key={String(label)} className="flex justify-between gap-2">
                  <dt className="text-muted-foreground">{label}</dt>
                  <dd className="font-semibold">
                    {ready(earningsQ) ? money(value as number) : DASH}
                  </dd>
                </div>
              ))}
            </dl>
            <Button asChild variant="outline" size="sm" className="mt-4 w-full">
              <Link to="/mentor/earnings">
                {t.mentor.earningsPayouts} <ArrowRight className="h-4 w-4 rtl:rotate-180" />
              </Link>
            </Button>
          </Card>

          <Card className="border-border/70 bg-gradient-hero p-5 shadow-soft">
            <MessageSquare className="h-6 w-6 text-primary" />
            <h3 className="mt-2 font-bold">{t.mentor.unreadMessages}</h3>
            <p className="mt-1 text-sm text-muted-foreground">
              {unread > 0 ? fill(t.mentor.unreadBody, { count: unread }) : t.mentor.unreadNone}
            </p>
            <Button asChild variant="soft" size="sm" className="mt-3 gap-1">
              <Link to="/mentor/messages">
                <MessageSquare className="h-4 w-4" /> {t.mentor.openInbox}
              </Link>
            </Button>
          </Card>
        </div>
      </div>
    </AppShell>
  );
}
