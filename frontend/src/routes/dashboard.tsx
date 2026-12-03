import { useUploadAllowance } from "@/lib/upload-allowance";
import { PendingRatingsCard } from "@/components/sessions/PendingRatingsCard";
import { dateLocale } from "@/lib/i18n-lang";
import { useEffect, useState } from "react";
import { createFileRoute, Link } from "@tanstack/react-router";
import { toast } from "sonner";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Progress } from "@/components/ui/progress";
import { Skeleton } from "@/components/ui/skeleton";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { UpcomingSessionsCalendar } from "@/components/app/SessionCalendar";
import { useAuth } from "@/lib/auth";
import { isFirstVisit } from "@/lib/first-visit";
import { studentApi, type DashboardDto, type WeeklyGoalDto } from "@/lib/student-api";
import { ApiError } from "@/lib/api";
import { AssistantInsightsCard } from "@/components/app/AssistantInsightsCard";
import { fill, useAppT, weekdayLabel, type AppDict, errorMessage, tx } from "@/lib/i18n-app";
import {
  Upload,
  FileText,
  Users,
  ArrowRight,
  FolderOpen,
  CheckCircle2,
  CalendarDays,
  CalendarClock,
  HardDrive,
  Flame,
  Target,
  Layers,
  ListChecks,
  Pencil,
  Loader2,
} from "lucide-react";

export const Route = createFileRoute("/dashboard")({
  head: () => ({ meta: [{ title: "Dashboard — Talimi" }] }),
  component: Dashboard,
});

const quickActions = [
  { icon: Upload, label: (t: AppDict) => t.student.uploadLecture, to: "/record" as const },
  { icon: FileText, label: (t: AppDict) => t.student.viewSummaries, to: "/summaries" as const },
  { icon: Layers, label: (t: AppDict) => t.student.studyTools, to: "/study" as const },
  { icon: CalendarClock, label: (t: AppDict) => t.student.bookSession, to: "/booking" as const },
  { icon: HardDrive, label: (t: AppDict) => t.student.googleDrive, to: "/drive" as const },
  { icon: Users, label: (t: AppDict) => t.student.serviceProvider, to: "/mentors" as const },
];

function Dashboard() {
  const auth = useAuth();
  const { t } = useAppT();
  const [data, setData] = useState<DashboardDto | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [goalOpen, setGoalOpen] = useState(false);

  useEffect(() => {
    studentApi
      .dashboard()
      .then(setData)
      .catch((cause) => setError(cause instanceof ApiError ? tx(cause.message) : "load-error"))
      .finally(() => setLoading(false));
  }, []);

  const goal = data?.weekly_goal;
  const goalPercent = goal?.target_minutes
    ? Math.min(100, (goal.completed_minutes / goal.target_minutes) * 100)
    : 0;
  const days = data?.week_days ?? [];
  const usage = auth.me?.usage;
  const allowance = useUploadAllowance(usage);
  const usagePercent = usage?.uploads_limit
    ? Math.min(100, (usage.uploads_used / usage.uploads_limit) * 100)
    : 0;

  return (
    <AppShell
      title={t.student.pageTitle}
      activeLabel="Dashboard"
      action={
        <Button asChild variant="hero" size="sm">
          <Link to="/record">
            <Upload className="h-4 w-4" /> {t.student.uploadLecture}
          </Link>
        </Button>
      }
    >
      {loading ? (
        <div aria-busy="true" aria-label={t.student.loading} className="space-y-6">
          <Skeleton className="h-28 rounded-3xl" />
          <div className="grid grid-cols-3 gap-3 lg:grid-cols-6">
            {Array.from({ length: 6 }).map((_, i) => (
              <Skeleton key={i} className="h-24 rounded-xl" />
            ))}
          </div>
          <div className="grid gap-4 lg:grid-cols-2">
            <Skeleton className="h-40 rounded-xl" />
            <Skeleton className="h-40 rounded-xl" />
          </div>
          <Skeleton className="h-48 rounded-xl" />
        </div>
      ) : error ? (
        <Card className="mx-auto max-w-lg p-6 text-center">
          <p role="alert" className="text-destructive">
            {error === "load-error" ? t.student.loadError : error}
          </p>
          <Button className="mt-4" onClick={() => window.location.reload()}>
            {t.student.tryAgain}
          </Button>
        </Card>
      ) : (
        <>
          <PendingRatingsCard />
          <div className="mb-6 overflow-hidden rounded-3xl bg-gradient-cta p-5 text-primary-foreground shadow-glow sm:p-8">
            <h1 className="font-display text-xl font-extrabold sm:text-3xl">
              {fill(
                isFirstVisit(auth.user?.created_at) ? t.student.welcomeFirst : t.student.welcome,
                {
                  name: data?.greeting_name ?? auth.user?.name ?? t.student.studentFallback,
                },
              )}
            </h1>
            <p className="mt-2 max-w-xl text-sm text-primary-foreground/85 sm:text-base">
              {t.student.heroBody}
            </p>
          </div>
          <div className="mb-8 grid grid-cols-3 gap-2.5 sm:grid-cols-3 sm:gap-3 lg:grid-cols-6">
            {quickActions.map((action) => (
              <Link key={action.to} to={action.to}>
                <Card className="flex h-full flex-col items-center gap-2 border-border/70 p-3 text-center shadow-soft transition-all active:scale-95 sm:gap-3 sm:p-5 hover:-translate-y-1 hover:shadow-card">
                  <div className="grid h-11 w-11 place-items-center rounded-2xl bg-secondary text-primary">
                    <action.icon className="h-5 w-5" />
                  </div>
                  <span className="text-[11px] font-semibold leading-tight sm:text-sm">
                    {action.label(t)}
                  </span>
                </Card>
              </Link>
            ))}
          </div>
          <div className="mb-8">
            <AssistantInsightsCard />
          </div>
          <div className="mb-8 grid gap-4 lg:grid-cols-2">
            <Card className="min-w-0 border-border/70 p-5 shadow-soft">
              <div className="flex items-center justify-between">
                <h2 className="flex items-center gap-2 font-bold">
                  <Flame className="h-5 w-5 text-primary" /> {t.student.streak}
                </h2>
                <Badge variant="secondary">
                  {fill(t.student.days, { count: data?.streak ?? 0 })}
                </Badge>
              </div>
              <p className="mt-1 text-xs text-muted-foreground">
                {fill(t.student.longestStreak, { count: data?.streak_longest ?? 0 })}
                {data?.last_active_date
                  ? ` · ${fill(t.student.lastActive, { date: new Date(data.last_active_date).toLocaleDateString(dateLocale(), { month: "short", day: "numeric" }) })}`
                  : ""}
              </p>
              <div className="mt-4 grid grid-cols-7 gap-1.5">
                {days.length ? (
                  days.map((day, index) => (
                    <div key={`${day.label}-${index}`} className="text-center">
                      <div
                        className={`grid h-9 place-items-center rounded-lg text-xs font-bold ${day.done ? "bg-gradient-brand text-primary-foreground" : "border border-dashed border-border text-muted-foreground"}`}
                      >
                        {day.done ? (
                          <CheckCircle2 className="h-4 w-4" />
                        ) : (
                          weekdayLabel(t, day.label)
                        )}
                      </div>
                      <span className="text-[10px] text-muted-foreground">
                        {weekdayLabel(t, day.label)}
                      </span>
                    </div>
                  ))
                ) : (
                  <p className="col-span-7 text-sm text-muted-foreground">{t.student.noActivity}</p>
                )}
              </div>
            </Card>
            <Card className="min-w-0 border-border/70 p-5 shadow-soft">
              <div className="flex items-center justify-between">
                <h2 className="flex items-center gap-2 font-bold">
                  <Target className="h-5 w-5 text-primary" /> {t.student.weeklyGoal}
                </h2>
                <button
                  type="button"
                  onClick={() => setGoalOpen(true)}
                  aria-label={t.student.setWeeklyGoal}
                  className="rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                >
                  <Badge variant="secondary" className="cursor-pointer gap-1 hover:bg-secondary/80">
                    {goal
                      ? fill(t.student.goalProgress, {
                          done: goal.completed_minutes,
                          target: goal.target_minutes,
                        })
                      : t.student.setGoal}{" "}
                    <Pencil className="h-3 w-3" />
                  </Badge>
                </button>
              </div>
              <Progress value={goalPercent} className="mt-5" />
              <div className="mt-5 grid grid-cols-4 gap-2 text-center">
                <Stat
                  label={t.student.summaries}
                  value={data?.counts?.summaries ?? 0}
                  icon={FileText}
                />
                <Stat
                  label={t.student.cardsDue}
                  value={data?.counts?.flashcards_due ?? 0}
                  icon={Layers}
                />
                <Stat
                  label={t.student.quizzes}
                  value={data?.counts?.quizzes ?? 0}
                  icon={ListChecks}
                />
                <Stat
                  label={t.student.upcomingSessionsCount}
                  value={data?.counts?.upcoming_sessions ?? 0}
                  icon={CalendarClock}
                />
              </div>
            </Card>
          </div>
          <div className="mb-8">
            <div className="mb-3 flex items-center justify-between">
              <h2 className="flex items-center gap-2 text-lg font-bold">
                <CalendarDays className="h-5 w-5 text-primary" /> {t.student.upcomingSessions}
              </h2>
              <Link to="/calendar" className="text-sm font-medium text-primary hover:underline">
                {t.student.openCalendar}
              </Link>
            </div>
            <UpcomingSessionsCalendar />
          </div>
          <div className="grid gap-6 lg:grid-cols-3">
            <div className="min-w-0 lg:col-span-2">
              <div className="mb-3 flex items-center justify-between">
                <h2 className="text-lg font-bold">{t.student.recentSummaries}</h2>
                <Link to="/summaries" className="text-sm font-medium text-primary hover:underline">
                  {t.student.viewAll}
                </Link>
              </div>
              <div className="space-y-3">
                {(data?.recent_summaries ?? []).map((summary) => (
                  <Card
                    key={summary.id}
                    className="flex items-center gap-4 border-border/70 p-4 shadow-soft"
                  >
                    <div className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-secondary text-primary">
                      <FileText className="h-5 w-5" />
                    </div>
                    <div className="min-w-0 flex-1">
                      <p className="truncate font-semibold">{summary.title}</p>
                      <p className="text-sm text-muted-foreground">
                        {summary.course?.name ?? t.shell.general}
                      </p>
                    </div>
                    <Button asChild variant="soft" size="sm">
                      <Link to="/summaries/$id" params={{ id: String(summary.id) }}>
                        {t.student.open}
                      </Link>
                    </Button>
                  </Card>
                ))}
                {!data?.recent_summaries?.length && (
                  <Card className="border-dashed p-8 text-center text-sm text-muted-foreground">
                    {t.student.noSummaries}
                  </Card>
                )}
              </div>
              <h2 className="mb-3 mt-8 text-lg font-bold">{t.student.myCourses}</h2>
              <div className="grid gap-3 sm:grid-cols-2">
                {(data?.courses ?? []).map((course) => (
                  <Link
                    key={course.id}
                    to="/summaries"
                    search={{ course: String(course.id) }}
                    className="min-w-0"
                  >
                    <Card className="flex h-full items-center gap-3 border-border/70 p-4 shadow-soft transition-all active:scale-[0.99] hover:-translate-y-0.5 hover:shadow-card">
                      <div className="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-secondary text-primary">
                        <FolderOpen className="h-5 w-5" />
                      </div>
                      <div className="min-w-0">
                        <p className="truncate font-semibold">{course.name}</p>
                        <p className="text-sm text-muted-foreground">
                          {fill(t.student.courseSummaries, { count: course.summaries_count ?? 0 })}
                        </p>
                      </div>
                    </Card>
                  </Link>
                ))}
                {!data?.courses?.length && (
                  <p className="text-sm text-muted-foreground">{t.student.noCourses}</p>
                )}
              </div>
            </div>
            <Card className="h-fit min-w-0 border-border/70 p-5 shadow-soft">
              <div className="flex items-center justify-between">
                <h2 className="font-bold">{t.student.subscription}</h2>
                <Badge>{auth.me?.plan?.name ? tx(auth.me.plan.name) : t.student.free}</Badge>
              </div>
              <p
                className="mt-3 text-sm text-muted-foreground"
                data-testid="dashboard-allowance-heading"
              >
                {allowance.available ? allowance.heading : t.student.uploadsThisMonth}
              </p>
              <Progress
                value={allowance.available ? allowance.percent : usagePercent}
                className="mt-2"
              />
              <p
                className="mt-2 text-xs text-muted-foreground"
                data-testid="dashboard-allowance-text"
              >
                {allowance.text}
              </p>
              {allowance.available && allowance.remainingText && (
                <p className="mt-1 text-xs font-medium" data-testid="dashboard-allowance-remaining">
                  {allowance.remainingText}
                  {allowance.renewsText ? ` · ${allowance.renewsText}` : ""}
                </p>
              )}
              {allowance.available && allowance.maxLengthText && (
                <p className="mt-1 text-xs text-muted-foreground">{allowance.maxLengthText}</p>
              )}
              <Button asChild variant="outline" size="sm" className="mt-4 w-full">
                <Link to="/pricing">
                  {t.student.managePlan} <ArrowRight className="h-4 w-4 rtl:rotate-180" />
                </Link>
              </Button>
            </Card>
          </div>
          <WeeklyGoalDialog
            open={goalOpen}
            onOpenChange={setGoalOpen}
            current={goal ?? null}
            onSaved={(weeklyGoal) =>
              setData((prev) => (prev ? { ...prev, weekly_goal: weeklyGoal } : prev))
            }
          />
        </>
      )}
    </AppShell>
  );
}

const GOAL_PRESETS = [60, 120, 180, 300];

function WeeklyGoalDialog({
  open,
  onOpenChange,
  current,
  onSaved,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  current: WeeklyGoalDto | null;
  onSaved: (goal: WeeklyGoalDto) => void;
}) {
  const { t } = useAppT();
  const [minutes, setMinutes] = useState(String(current?.target_minutes ?? 120));
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (open) setMinutes(String(current?.target_minutes ?? 120));
  }, [open, current]);

  const value = Number(minutes);
  const valid = Number.isInteger(value) && value >= 10 && value <= 2400;

  async function save() {
    if (!valid) return;
    setSaving(true);
    try {
      const result = await studentApi.setWeeklyGoal(value);
      onSaved(result.weekly_goal);
      toast.success(fill(t.student.goalSaved, { minutes: result.weekly_goal.target_minutes }));
      onOpenChange(false);
    } catch (cause) {
      toast.error(errorMessage(cause, t.student.goalFailed));
    } finally {
      setSaving(false);
    }
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-w-sm">
        <DialogHeader>
          <DialogTitle>{t.student.goalTitle}</DialogTitle>
          <DialogDescription>{t.student.goalBody}</DialogDescription>
        </DialogHeader>
        <div className="flex flex-wrap gap-2">
          {GOAL_PRESETS.map((preset) => (
            <Button
              key={preset}
              type="button"
              size="sm"
              variant={value === preset ? "default" : "outline"}
              onClick={() => setMinutes(String(preset))}
            >
              {preset >= 60
                ? fill(t.student.hours, { count: preset / 60 })
                : fill(t.student.minutes, { count: preset })}
            </Button>
          ))}
        </div>
        <div className="space-y-1.5">
          <Label htmlFor="weekly-goal-minutes">{t.student.minutesPerWeek}</Label>
          <Input
            id="weekly-goal-minutes"
            type="number"
            min={10}
            max={2400}
            step={5}
            value={minutes}
            onChange={(event) => setMinutes(event.target.value)}
            onKeyDown={(event) => {
              if (event.key === "Enter") void save();
            }}
          />
          {!valid && <p className="text-xs text-destructive">{t.student.goalRange}</p>}
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>
            {t.student.cancel}
          </Button>
          <Button onClick={() => void save()} disabled={!valid || saving}>
            {saving ? <Loader2 className="h-4 w-4 animate-spin" /> : null} {t.student.saveGoal}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function Stat({
  label,
  value,
  icon: Icon,
}: {
  label: string;
  value: number;
  icon: typeof FileText;
}) {
  return (
    <div className="rounded-lg bg-secondary/60 p-2">
      <Icon className="mx-auto h-4 w-4 text-primary" />
      <p className="font-display text-xl font-extrabold text-primary">{value}</p>
      <p className="text-[10px] uppercase text-muted-foreground">{label}</p>
    </div>
  );
}
