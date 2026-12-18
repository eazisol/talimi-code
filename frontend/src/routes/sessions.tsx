import { useEffect, useMemo, useState } from "react";
import { SessionMaterialsToggle } from "@/components/sessions/SessionMaterials";
import { PayForSession } from "@/components/billing/PayForSession";
import { createFileRoute, Link } from "@tanstack/react-router";
import { PrivateFeedbackDialog } from "@/components/app/PrivateFeedbackDialog";
import { ConfirmDialog } from "@/components/app/StateViews";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Tabs, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { toast } from "sonner";
import { Video, MessageSquare, CalendarDays, Star, RotateCcw, Loader2, X } from "lucide-react";
import { useAppT, errorMessage } from "@/lib/i18n-app";
import {
  AVATAR_TINTS,
  formatSession,
  initialsOf,
  sessionsApi,
  type SessionDto,
} from "@/lib/sessions-api";

export const Route = createFileRoute("/sessions")({
  head: () => ({
    meta: [
      { title: "My sessions — Talimi" },
      { name: "description", content: "Your upcoming and past sessions with service providers." },
      { property: "og:title", content: "My sessions — Talimi" },
      {
        property: "og:description",
        content: "Track bookings, join calls and review your providers.",
      },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: MySessions,
});

const statusClass: Record<string, string> = {
  pending: "bg-amber-500 text-white",
  upcoming: "bg-chart-1 text-primary-foreground",
  completed: "bg-success text-primary-foreground",
  cancelled: "bg-secondary text-foreground",
  declined: "bg-secondary text-foreground",
};

export function MySessions() {
  const { t } = useAppT();
  const [tab, setTab] = useState("all");
  const [sessions, setSessions] = useState<SessionDto[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;
    sessionsApi
      .list({ scope: "student" })
      .then((data) => {
        if (active) setSessions(data);
      })
      .catch((cause) => {
        if (active) setError(errorMessage(cause, t.sessions.loadError));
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

  const [toCancel, setToCancel] = useState<SessionDto | null>(null);

  async function cancel(session: SessionDto) {
    try {
      const updated = await sessionsApi.act(session.id, "cancel");
      setSessions((prev) => prev.map((s) => (s.id === session.id ? { ...s, ...updated } : s)));
      toast.success(t.sessions.cancelled);
    } catch (cause) {
      toast.error(errorMessage(cause, t.sessions.cancelError));
    }
  }

  return (
    <AppShell title={t.sessions.title} activeLabel="My sessions">
      <div className="mb-6 overflow-hidden rounded-2xl bg-gradient-cta p-7 text-primary-foreground shadow-glow">
        <h2 className="font-display text-2xl font-extrabold">{t.sessions.heading}</h2>
        <p className="mt-1 max-w-xl text-primary-foreground/85">{t.sessions.heroBody}</p>
      </div>

      <Tabs value={tab} onValueChange={setTab} className="mb-5">
        <TabsList>
          <TabsTrigger value="all">{t.sessions.tabAll}</TabsTrigger>
          <TabsTrigger value="upcoming">{t.sessions.tabUpcoming}</TabsTrigger>
          <TabsTrigger value="completed">{t.sessions.tabCompleted}</TabsTrigger>
          <TabsTrigger value="cancelled">{t.sessions.tabCancelled}</TabsTrigger>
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
                    {initialsOf(s.mentor.name)}
                  </AvatarFallback>
                </Avatar>
                <div className="min-w-0 flex-1">
                  <p className="truncate font-semibold">
                    {s.mentor.name ?? t.sessions.providerFallback}
                  </p>
                  <p className="truncate text-sm text-muted-foreground">
                    {s.topic || t.sessions.defaultTopic}
                  </p>
                </div>
                <div className="flex items-center gap-1 text-sm text-muted-foreground">
                  {s.type === "zoom" ? (
                    <Video className="h-4 w-4" />
                  ) : (
                    <MessageSquare className="h-4 w-4" />
                  )}
                  {s.type === "zoom" ? t.sessions.video : t.sessions.chat}
                </div>
                <div className="text-sm">
                  <p className="font-medium">{when.date}</p>
                  <p className="text-muted-foreground">
                    {when.time}
                    {when.tz ? <span className="ms-1 text-xs">({when.tz})</span> : null}
                  </p>
                </div>
                <p className="min-w-16 text-end font-semibold">
                  {s.currency === "ILS" ? "₪" : "$"}
                  {s.price}
                </p>
                <Badge className={statusClass[s.status]}>{t.sessions.status[s.status]}</Badge>
                <div className="flex flex-wrap gap-2">
                  {s.status === "upcoming" &&
                    (s.meeting_url ? (
                      <Button asChild size="sm" variant="hero">
                        <a href={s.meeting_url} target="_blank" rel="noreferrer">
                          {t.sessions.join}
                        </a>
                      </Button>
                    ) : (
                      <>
                        <Badge variant="outline" className="gap-1">
                          {t.sessions.meetingPending}
                        </Badge>
                        <Button asChild size="sm" variant="hero">
                          <Link to="/messages">{t.sessions.openChat}</Link>
                        </Button>
                      </>
                    ))}
                  <PayForSession session={s} />
                  {(s.status === "upcoming" || s.status === "pending") && (
                    <Button
                      size="sm"
                      variant="outline"
                      className="gap-1"
                      onClick={() => setToCancel(s)}
                    >
                      <X className="h-4 w-4" /> {t.sessions.cancel}
                    </Button>
                  )}
                  {s.status === "completed" && !s.review && (
                    <Button asChild size="sm" variant="hero" className="gap-1">
                      <Link to="/review/$id" params={{ id: String(s.id) }}>
                        <Star className="h-4 w-4" /> {t.sessions.leaveReview}
                      </Link>
                    </Button>
                  )}
                  {s.status === "completed" && <PrivateFeedbackDialog aboutUserId={s.mentor.id} />}
                  {s.status === "completed" && (
                    <SessionMaterialsToggle sessionId={s.id} role="student" />
                  )}
                  {s.status === "completed" && s.review && (
                    <Badge variant="secondary" className="gap-1">
                      <Star className="h-3 w-3 fill-current" /> {t.sessions.reviewed}
                    </Badge>
                  )}
                  {s.mentor.slug && s.status !== "upcoming" && s.status !== "pending" && (
                    <Button asChild size="sm" variant="outline" className="gap-1">
                      <Link to="/mentors/$id" params={{ id: s.mentor.slug }}>
                        <RotateCcw className="h-4 w-4" /> {t.sessions.rebook}
                      </Link>
                    </Button>
                  )}
                </div>
              </Card>
            );
          })}
          {rows.length === 0 && (
            <div className="grid place-items-center py-16 text-center text-muted-foreground">
              <CalendarDays className="mb-3 h-8 w-8" />
              {t.sessions.empty}
              <Button asChild variant="soft" size="sm" className="mt-4">
                <Link to="/mentors">{t.sessions.findProvider}</Link>
              </Button>
            </div>
          )}
        </div>
      )}
      <ConfirmDialog
        open={!!toCancel}
        onOpenChange={(open) => !open && setToCancel(null)}
        title={t.sessions.cancel}
        description={t.sessions.confirmCancel}
        destructive
        onConfirm={() => {
          if (toCancel) void cancel(toCancel);
          setToCancel(null);
        }}
      />
    </AppShell>
  );
}
