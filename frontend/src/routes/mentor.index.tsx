import { useState } from "react";
import { createFileRoute, Link } from "@tanstack/react-router";
import { AppShell, ProviderStatusCard } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Progress } from "@/components/ui/progress";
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
  FileText,
  Pencil,
  Eye,
} from "lucide-react";
import { cn } from "@/lib/utils";
import { useAuth } from "@/lib/auth";
import { fill, useAppT, type AppDict } from "@/lib/i18n-app";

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

const stats = (t: AppDict) => [
  {
    label: t.mentor.activeStudents,
    value: "24",
    icon: Users,
    tint: "bg-chart-1",
    delta: fill(t.mentor.thisWeek, { count: 3 }),
  },
  {
    label: t.mentor.sessionsThisMonth,
    value: "38",
    icon: Video,
    tint: "bg-chart-3",
    delta: "+12%",
  },
  {
    label: t.mentor.avgRating,
    value: "4.9",
    icon: Star,
    tint: "bg-chart-2",
    delta: fill(t.mentor.reviewsCount, { count: 132 }),
  },
  {
    label: t.mentor.earningsMtd,
    value: "$2,840",
    icon: DollarSign,
    tint: "bg-chart-4",
    delta: "+$420",
  },
];

const upcoming = [
  {
    student: "Yusuf Karim",
    topic: "Quantum Mechanics — Ch. 4",
    time: "Today · 3:00 PM",
    initials: "YK",
    color: "bg-chart-4",
    type: "zoom",
    status: "Confirmed",
  },
  {
    student: "Mia Johnson",
    topic: "Constitutional Law review",
    time: "Today · 5:30 PM",
    initials: "MJ",
    color: "bg-chart-5",
    type: "zoom",
    status: "Confirmed",
  },
  {
    student: "Aisha Noor",
    topic: "Quick question: hypothesis testing",
    time: "Chat · 2h ago",
    initials: "AN",
    color: "bg-chart-1",
    type: "chat",
    status: "Pending",
  },
];

const requests = [
  {
    student: "Liam Park",
    topic: "Algorithms crash course",
    when: "Zoom · 2h ago",
    initials: "LP",
    color: "bg-chart-2",
    type: "zoom",
  },
  {
    student: "Noa Ben",
    topic: "Organic chemistry — quick question",
    when: "Chat · 5h ago",
    initials: "NB",
    color: "bg-chart-3",
    type: "chat",
  },
];

const reviews = [
  {
    student: "Yusuf K.",
    rating: 5,
    text: "Explained a tough topic so clearly. Best mentor I've had!",
  },
  { student: "Mia J.", rating: 5, text: "Super patient and always well prepared for sessions." },
];

function MentorDashboard() {
  const { t } = useAppT();
  const auth = useAuth();
  const [chatPrice, setChatPrice] = useState(8);
  const [zoomPrice, setZoomPrice] = useState(25);
  const [pricingOpen, setPricingOpen] = useState(false);
  const [draftChat, setDraftChat] = useState("8");
  const [draftZoom, setDraftZoom] = useState("25");
  const [availDays, setAvailDays] = useState<number[]>([1, 2, 3, 4]);

  function savePricing() {
    setChatPrice(Number(draftChat) || 0);
    setZoomPrice(Number(draftZoom) || 0);
    setPricingOpen(false);
  }
  function toggleDay(i: number) {
    setAvailDays((d) => (d.includes(i) ? d.filter((x) => x !== i) : [...d, i].sort()));
  }

  return (
    <AppShell
      title={t.mentor.pageTitle}
      role="mentor"
      activeLabel="Dashboard"
      action={
        <Button asChild variant="hero" size="sm" className="gap-1.5">
          <Link to="/mentor/profile">
            <Eye className="h-4 w-4" />{" "}
            <span className="hidden sm:inline">{t.mentor.viewPublicProfile}</span>
          </Link>
        </Button>
      }
    >
      {/* Provider status: pending review, rejected, or approved but plan not yet active. */}
      {auth.user?.role === "mentor" && auth.user.provider && !auth.user.provider.active && (
        <ProviderStatusCard status={auth.user.provider} compact />
      )}

      {/* Welcome */}
      <div className="mb-6 overflow-hidden rounded-2xl bg-gradient-cta p-6 text-primary-foreground shadow-glow sm:p-8">
        <Badge className="mb-2 bg-background/20 text-primary-foreground">Psychologist</Badge>
        <h2 className="font-display text-2xl font-extrabold sm:text-3xl">
          {fill(t.mentor.welcome, { name: auth.user?.name ?? "Dr. Chen" })}
        </h2>
        <p className="mt-2 max-w-xl text-primary-foreground/85">
          {fill(t.mentor.heroBody, { sessions: 2, chats: 1, requests: 2 })}
        </p>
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
        {stats(t).map((s) => (
          <Card key={s.label} className="border-border/70 p-5 shadow-soft">
            <div
              className={`grid h-11 w-11 place-items-center rounded-xl ${s.tint} text-primary-foreground`}
            >
              <s.icon className="h-5 w-5" />
            </div>
            <p className="mt-3 text-2xl font-extrabold">{s.value}</p>
            <p className="text-sm text-muted-foreground">{s.label}</p>
            <p className="mt-1 flex items-center gap-1 text-xs font-medium text-success">
              <TrendingUp className="h-3 w-3" /> {s.delta}
            </p>
          </Card>
        ))}
      </div>

      {/* Services & pricing + Availability */}
      <div className="mb-8 grid gap-6 lg:grid-cols-2">
        <Card className="border-border/70 p-6 shadow-soft">
          <div className="flex items-center justify-between">
            <h3 className="text-lg font-bold">{t.mentor.servicesPricing}</h3>
            <Dialog
              open={pricingOpen}
              onOpenChange={(o) => {
                setPricingOpen(o);
                if (o) {
                  setDraftChat(String(chatPrice));
                  setDraftZoom(String(zoomPrice));
                }
              }}
            >
              <DialogTrigger asChild>
                <Button variant="outline" size="sm">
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
                  <Button variant="brand" onClick={savePricing}>
                    {t.mentor.savePricing}
                  </Button>
                </DialogFooter>
              </DialogContent>
            </Dialog>
          </div>
          <div className="mt-4 grid gap-3 sm:grid-cols-2">
            <div className="rounded-xl border border-border/70 p-4">
              <p className="flex items-center gap-2 font-semibold">
                <MessageSquare className="h-4 w-4 text-primary" /> {t.mentor.chat}
              </p>
              <p className="mt-1 text-xs text-muted-foreground">{t.mentor.chatHint}</p>
              <p className="mt-3 font-display text-2xl font-bold">${chatPrice}</p>
            </div>
            <div className="rounded-xl border border-border/70 p-4">
              <p className="flex items-center gap-2 font-semibold">
                <Video className="h-4 w-4 text-primary" /> {t.mentor.zoomCall}
              </p>
              <p className="mt-1 text-xs text-muted-foreground">{t.mentor.zoomHint}</p>
              <p className="mt-3 font-display text-2xl font-bold">${zoomPrice}</p>
            </div>
          </div>
        </Card>

        <Card className="border-border/70 p-6 shadow-soft">
          <div className="flex items-center gap-2">
            <CalendarDays className="h-5 w-5 text-primary" />
            <h3 className="text-lg font-bold">{t.mentor.weeklyAvailability}</h3>
          </div>
          <p className="mt-1 text-sm text-muted-foreground">{t.mentor.availabilityHint}</p>
          <div className="mt-4 flex flex-wrap gap-2">
            {t.mentor.weekdays.map((d, i) => {
              const on = availDays.includes(i);
              return (
                <button
                  key={d}
                  onClick={() => toggleDay(i)}
                  className={cn(
                    "flex h-16 w-14 flex-col items-center justify-center rounded-xl border text-xs font-medium transition-colors",
                    on
                      ? "border-primary bg-secondary"
                      : "border-border text-muted-foreground hover:bg-secondary/50",
                  )}
                >
                  {d}
                  {on && <CheckCircle2 className="mt-1 h-4 w-4 text-success" />}
                </button>
              );
            })}
          </div>
        </Card>
      </div>

      <div className="grid gap-6 lg:grid-cols-3">
        {/* Upcoming sessions */}
        <div className="lg:col-span-2">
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
            {upcoming.map((u) => (
              <Card
                key={u.student + u.time}
                className="flex items-center gap-4 border-border/70 p-4 shadow-soft"
              >
                <Avatar className="h-11 w-11 shrink-0">
                  <AvatarFallback className={`${u.color} font-bold text-primary-foreground`}>
                    {u.initials}
                  </AvatarFallback>
                </Avatar>
                <div className="min-w-0 flex-1">
                  <p className="truncate font-semibold">{u.student}</p>
                  <p className="truncate text-sm text-muted-foreground">{u.topic}</p>
                  <p className="mt-0.5 flex items-center gap-1 text-xs text-muted-foreground">
                    {u.type === "zoom" ? (
                      <Video className="h-3 w-3" />
                    ) : (
                      <MessageSquare className="h-3 w-3" />
                    )}{" "}
                    {u.time}
                  </p>
                </div>
                <Badge
                  variant={u.status === "Confirmed" ? "secondary" : "outline"}
                  className="shrink-0 gap-1"
                >
                  {u.status === "Confirmed" ? (
                    <CheckCircle2 className="h-3 w-3 text-success" />
                  ) : (
                    <Clock className="h-3 w-3" />
                  )}
                  {u.status === "Confirmed" ? t.mentor.confirmed : t.mentor.pending}
                </Badge>
                <Button variant="soft" size="sm" className="shrink-0 gap-1">
                  {u.type === "zoom" ? (
                    <>
                      <Video className="h-4 w-4" /> {t.mentor.join}
                    </>
                  ) : (
                    <>
                      <MessageSquare className="h-4 w-4" /> {t.mentor.reply}
                    </>
                  )}
                </Button>
              </Card>
            ))}
          </div>

          <h3 className="mb-3 mt-8 text-lg font-bold">{t.mentor.studentReviews}</h3>
          <div className="grid gap-3 sm:grid-cols-2">
            {reviews.map((r) => (
              <Card key={r.student} className="border-border/70 p-4 shadow-soft">
                <div className="flex items-center gap-1 text-chart-2">
                  {Array.from({ length: r.rating }).map((_, i) => (
                    <Star key={i} className="h-4 w-4 fill-current" />
                  ))}
                </div>
                <p className="mt-2 text-sm">{r.text}</p>
                <p className="mt-2 text-xs font-medium text-muted-foreground">— {r.student}</p>
              </Card>
            ))}
          </div>
        </div>

        {/* Right rail */}
        <div className="space-y-6">
          <Card className="border-border/70 p-5 shadow-soft">
            <h3 className="font-bold">{t.mentor.incomingRequests}</h3>
            <div className="mt-4 space-y-4">
              {requests.map((rq) => (
                <div key={rq.student} className="flex items-start gap-3">
                  <Avatar className="h-9 w-9 shrink-0">
                    <AvatarFallback
                      className={`${rq.color} text-sm font-bold text-primary-foreground`}
                    >
                      {rq.initials}
                    </AvatarFallback>
                  </Avatar>
                  <div className="min-w-0 flex-1">
                    <div className="flex items-center gap-1.5">
                      <p className="truncate text-sm font-semibold">{rq.student}</p>
                      <Badge variant="outline" className="gap-1 px-1.5 py-0 text-[10px]">
                        {rq.type === "zoom" ? (
                          <Video className="h-2.5 w-2.5" />
                        ) : (
                          <MessageSquare className="h-2.5 w-2.5" />
                        )}
                        {rq.type === "zoom" ? t.mentor.zoomCall : t.mentor.chat}
                      </Badge>
                    </div>
                    <p className="truncate text-xs text-muted-foreground">{rq.topic}</p>
                    <p className="text-xs text-muted-foreground">{rq.when}</p>
                    <div className="mt-2 flex gap-2">
                      <Button size="sm" variant="hero" className="h-7 px-3 text-xs">
                        {t.mentor.accept}
                      </Button>
                      <Button size="sm" variant="outline" className="h-7 px-3 text-xs">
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
              <h3 className="font-bold">{t.mentor.monthlyGoal}</h3>
              <Badge className="bg-gradient-brand text-primary-foreground">Gold</Badge>
            </div>
            <p className="mt-3 text-sm text-muted-foreground">
              {fill(t.mentor.sessionsTarget, { count: 40 })}
            </p>
            <Progress value={95} className="mt-2" />
            <p className="mt-2 text-xs text-muted-foreground">
              {fill(t.mentor.completedOf, { done: 38, target: 40 })}
            </p>
            <Button asChild variant="outline" size="sm" className="mt-4 w-full">
              <Link to="/mentor/earnings">
                {t.mentor.earningsPayouts} <ArrowRight className="h-4 w-4" />
              </Link>
            </Button>
          </Card>

          <Card className="border-border/70 bg-gradient-hero p-5 shadow-soft">
            <MessageSquare className="h-6 w-6 text-primary" />
            <h3 className="mt-2 font-bold">{t.mentor.unreadMessages}</h3>
            <p className="mt-1 text-sm text-muted-foreground">
              {fill(t.mentor.unreadBody, { count: 5 })}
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
