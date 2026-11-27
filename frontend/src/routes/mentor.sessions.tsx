import { useEffect, useMemo, useState } from "react";
import { createFileRoute, Link } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { GoogleCalendarCard } from "@/components/app/GoogleCalendarCard";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Tabs, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Input } from "@/components/ui/input";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { toast } from "sonner";
import { Video, MessageSquare, Clock, CalendarDays, CheckCircle2, X, Loader2 } from "lucide-react";
import { ApiError, errorMessage } from "@/lib/api";
import {
  AVATAR_TINTS,
  formatSession,
  sessionNotStarted,
  initialsOf,
  sessionsApi,
  type SessionDto,
} from "@/lib/sessions-api";
import { fill, useAppT, type AppDict } from "@/lib/i18n-app";

export const Route = createFileRoute("/mentor/sessions")({
  head: () => ({
    meta: [
      { title: "Sessions — Provider — Talimi" },
      {
        name: "description",
        content: "Manage your upcoming, pending and past mentoring sessions and chats.",
      },
      { property: "og:title", content: "Sessions — Provider — Talimi" },
      {
        property: "og:description",
        content: "Accept bookings, run sessions and keep your calendar tidy.",
      },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: SessionsPage,
});

const statusColor: Record<string, string> = {
  upcoming: "bg-chart-1 text-primary-foreground",
  pending: "bg-chart-4 text-primary-foreground",
  completed: "bg-success text-primary-foreground",
  cancelled: "bg-secondary text-foreground",
  declined: "bg-secondary text-foreground",
};

const statusLabel = (t: AppDict, status: string) =>
  (
    ({
      upcoming: t.mentorSessions.statusUpcoming,
      pending: t.mentorSessions.statusPending,
      completed: t.mentorSessions.statusCompleted,
      cancelled: t.mentorSessions.statusCancelled,
      declined: t.mentorSessions.statusDeclined,
    }) as Record<string, string>
  )[status] ?? status;

function SessionsPage() {
  const { t } = useAppT();
  const [tab, setTab] = useState("all");
  const [sessions, setSessions] = useState<SessionDto[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;
    sessionsApi
      .list({ scope: "mentor" })
      .then((data) => {
        if (active) setSessions(data);
      })
      .catch((cause) => {
        if (active) setError(errorMessage(cause, t.mentorSessions.loadError));
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const rows = useMemo(() => {
    if (tab === "all") return sessions;
    if (tab === "upcoming")
      return sessions.filter((s) => s.status === "upcoming" || s.status === "pending");
    if (tab === "completed") return sessions.filter((s) => s.status === "completed");
    return sessions.filter((s) => s.status === "cancelled" || s.status === "declined");
  }, [tab, sessions]);

  async function act(session: SessionDto, action: "accept" | "decline" | "complete" | "cancel") {
    if (action === "cancel" && !window.confirm(t.mentorB5.sessions.confirmCancel)) return;
    try {
      const updated = await sessionsApi.act(session.id, action);
      setSessions((prev) => prev.map((s) => (s.id === session.id ? { ...s, ...updated } : s)));
      toast.success(
        action === "accept"
          ? t.mentorSessions.accepted
          : action === "decline"
            ? t.mentorSessions.declined
            : action === "cancel"
              ? t.mentorB5.sessions.cancelled
              : t.mentorSessions.completed,
      );
    } catch (cause) {
      toast.error(
        errorMessage(
          cause,
          action === "cancel" ? t.mentorB5.sessions.cancelFailed : t.mentorSessions.updateError,
        ),
      );
    }
  }

  // ---- manual sharing of the meeting link in the student chat -----------------------------------------
  const [shareFor, setShareFor] = useState<SessionDto | null>(null);
  const [shareUrl, setShareUrl] = useState("");
  const [shareError, setShareError] = useState("");
  const [sharing, setSharing] = useState(false);

  function openShare(session: SessionDto) {
    setShareUrl(session.meeting_url ?? "");
    setShareError("");
    setShareFor(session);
  }

  async function submitShare() {
    if (!shareFor) return;
    const url = shareUrl.trim();
    if (!/^https:\/\/\S+$/i.test(url)) {
      setShareError(t.mentorSessions.linkInvalid);
      return;
    }
    setSharing(true);
    setShareError("");
    try {
      const result = await sessionsApi.shareLink(shareFor.id, url);
      setSessions((prev) =>
        prev.map((s) => (s.id === shareFor.id ? { ...s, ...result.session } : s)),
      );
      toast.success(
        fill(t.mentorSessions.linkShared, {
          name: shareFor.student.name ?? t.mentorSessions.student,
        }),
      );
      setShareFor(null);
    } catch (cause) {
      setShareError(
        cause instanceof ApiError && cause.status === 422
          ? t.mentorSessions.linkInvalid
          : t.mentorSessions.shareFailed,
      );
    } finally {
      setSharing(false);
    }
  }

  const kpis = [
    {
      label: t.mentorSessions.kpiUpcoming,
      value: sessions.filter((s) => s.status === "upcoming").length,
      icon: CalendarDays,
      tint: "bg-chart-1",
    },
    {
      label: t.mentorSessions.kpiPending,
      value: sessions.filter((s) => s.status === "pending").length,
      icon: Clock,
      tint: "bg-chart-4",
    },
    {
      label: t.mentorSessions.kpiCompleted,
      value: sessions.filter((s) => s.status === "completed").length,
      icon: CheckCircle2,
      tint: "bg-success",
    },
  ];

  return (
    <AppShell title={t.mentorSessions.pageTitle} role="mentor" activeLabel="Sessions">
      <GoogleCalendarCard role="mentor" />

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

      <Tabs value={tab} onValueChange={setTab} className="mb-5">
        <TabsList>
          <TabsTrigger value="all">{t.mentorSessions.tabAll}</TabsTrigger>
          <TabsTrigger value="upcoming">{t.mentorSessions.tabUpcoming}</TabsTrigger>
          <TabsTrigger value="completed">{t.mentorSessions.tabCompleted}</TabsTrigger>
          <TabsTrigger value="cancelled">{t.mentorSessions.tabCancelled}</TabsTrigger>
        </TabsList>
      </Tabs>

      {loading && (
        <div className="grid place-items-center py-16 text-muted-foreground">
          <Loader2 className="h-6 w-6 animate-spin" />
        </div>
      )}
      {!loading && error && (
        <Card className="border-destructive/40 p-6 text-sm text-destructive">{error}</Card>
      )}

      {!loading && !error && (
        <div className="space-y-3">
          {rows.map((s, i) => {
            const when = formatSession(s.scheduled_at, s.timezone);
            return (
              <Card
                key={s.id}
                className="flex flex-wrap items-center gap-4 border-border/70 p-4 shadow-soft"
              >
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
                </div>
                <div className="flex items-center gap-2 text-sm text-muted-foreground">
                  <span className="inline-flex items-center gap-1">
                    {s.type === "zoom" ? (
                      <Video className="h-4 w-4" />
                    ) : (
                      <MessageSquare className="h-4 w-4" />
                    )}
                    {fill(t.mentorSessions.minutes, { count: s.duration_minutes })}
                  </span>
                </div>
                <div className="text-sm">
                  <p className="font-medium">{when.date}</p>
                  <p className="text-muted-foreground">
                    {when.time}
                    {when.tz ? <span className="ms-1 text-xs">({when.tz})</span> : null}
                  </p>
                </div>
                <p className="w-16 text-end font-semibold">${s.price}</p>
                <Badge className={statusColor[s.status]}>{statusLabel(t, s.status)}</Badge>
                <div className="flex flex-wrap gap-2">
                  {s.status === "pending" && (
                    <>
                      <Button
                        size="sm"
                        variant="hero"
                        className="gap-1"
                        onClick={() => act(s, "accept")}
                      >
                        <CheckCircle2 className="h-4 w-4" /> {t.mentorSessions.accept}
                      </Button>
                      <Button
                        size="sm"
                        variant="outline"
                        className="gap-1"
                        onClick={() => act(s, "decline")}
                      >
                        <X className="h-4 w-4" /> {t.mentorSessions.decline}
                      </Button>
                    </>
                  )}
                  {s.status === "upcoming" && (
                    <>
                      {s.meeting_url ? (
                        <Button asChild size="sm" variant="hero">
                          <a href={s.meeting_url} target="_blank" rel="noreferrer">
                            {t.mentorSessions.join}
                          </a>
                        </Button>
                      ) : (
                        <>
                          <Badge variant="outline" className="gap-1">
                            {t.mentorSessions.meetingPending}
                          </Badge>
                          <Button asChild size="sm" variant="hero">
                            <Link to="/mentor/messages">{t.mentorSessions.openChat}</Link>
                          </Button>
                        </>
                      )}
                      <Button
                        size="sm"
                        variant="outline"
                        className="gap-1"
                        onClick={() => openShare(s)}
                      >
                        <MessageSquare className="h-4 w-4" /> {t.mentorSessions.shareLink}
                      </Button>
                      <Button
                        size="sm"
                        variant="outline"
                        disabled={sessionNotStarted(s.scheduled_at)}
                        title={
                          sessionNotStarted(s.scheduled_at)
                            ? t.mentorSessions.notStartedYet
                            : undefined
                        }
                        onClick={() => act(s, "complete")}
                      >
                        {t.mentorSessions.markComplete}
                      </Button>
                      <Button size="sm" variant="outline" onClick={() => act(s, "cancel")}>
                        {t.mentorB5.sessions.cancel}
                      </Button>
                    </>
                  )}
                </div>
              </Card>
            );
          })}
          {rows.length === 0 && (
            <div className="grid place-items-center py-16 text-center text-muted-foreground">
              <CalendarDays className="mb-3 h-8 w-8" /> {t.mentorSessions.empty}
            </div>
          )}
        </div>
      )}
      <Dialog open={shareFor !== null} onOpenChange={(open) => !open && setShareFor(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t.mentorSessions.shareTitle}</DialogTitle>
            <DialogDescription>
              {fill(t.mentorSessions.shareBody, {
                name: shareFor?.student.name ?? t.mentorSessions.student,
              })}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-2">
            <label htmlFor="share-link-url" className="text-sm font-medium">
              {t.mentorSessions.linkLabel}
            </label>
            <Input
              id="share-link-url"
              type="url"
              dir="ltr"
              inputMode="url"
              value={shareUrl}
              onChange={(e) => setShareUrl(e.target.value)}
              placeholder={t.mentorSessions.linkPlaceholder}
            />
            {shareError && (
              <p role="alert" className="text-sm text-destructive">
                {shareError}
              </p>
            )}
          </div>
          <DialogFooter>
            <Button variant="brand" onClick={() => void submitShare()} disabled={sharing}>
              {sharing ? <Loader2 className="h-4 w-4 animate-spin" /> : null}{" "}
              {t.mentorSessions.shareSend}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </AppShell>
  );
}
