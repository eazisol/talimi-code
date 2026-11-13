import { createFileRoute, Link } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Progress } from "@/components/ui/progress";
import { Separator } from "@/components/ui/separator";
import { Avatar, AvatarFallback, AvatarImage } from "@/components/ui/avatar";
import { useAvatarObjectUrl } from "@/lib/account-b5-api";
import { Switch } from "@/components/ui/switch";
import { useEffect, useState } from "react";
import {
  Mail,
  MapPin,
  Calendar,
  CreditCard,
  CheckCircle2,
  Crown,
  FileText,
  GraduationCap,
  Star,
  Sparkles,
  Pencil,
  Settings,
} from "lucide-react";
import { LEVELS, levelById } from "@/lib/student";
import { useAuth } from "@/lib/auth";
import { studentApi, type DashboardDto } from "@/lib/student-api";
import { dateLocale } from "@/lib/i18n-lang";
import { fill, tx, useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/profile/")({
  head: () => ({ meta: [{ title: "My Profile — Talimi" }] }),
  component: ProfilePage,
});

function ProfilePage() {
  const auth = useAuth();
  const avatarSrc = useAvatarObjectUrl(auth.user?.avatar_url);
  const { t } = useAppT();
  const [dashboard, setDashboard] = useState<DashboardDto | null>(null);
  const [error, setError] = useState("");
  const [tutoring, setTutoring] = useState(true);
  useEffect(() => {
    studentApi
      .dashboard()
      .then(setDashboard)
      .catch(() => setError(t.profile.statsUnavailable));
  }, [t]);

  if (auth.loading)
    return (
      <AppShell title={t.profile.pageTitle} activeLabel="Profile">
        <div className="grid min-h-64 place-items-center text-sm text-muted-foreground">
          {t.profile.loading}
        </div>
      </AppShell>
    );
  if (!auth.user)
    return (
      <AppShell title={t.profile.pageTitle} activeLabel="Profile">
        <Card className="mx-auto max-w-lg p-6 text-center">
          <p className="text-muted-foreground">{t.profile.signIn}</p>
          <Button asChild className="mt-4">
            <Link to="/login">{t.profile.logIn}</Link>
          </Button>
        </Card>
      </AppShell>
    );

  const user = auth.user;
  const levelId = Math.max(1, Math.min(LEVELS.length, user.level ?? 1));
  const level = levelById(levelId);
  const initials =
    user.name
      .split(/\s+/)
      .filter(Boolean)
      .slice(0, 2)
      .map((part) => part[0]?.toUpperCase())
      .join("") || "ST";
  const joined = user.created_at
    ? new Date(user.created_at).toLocaleDateString(dateLocale(), { month: "long", year: "numeric" })
    : t.profile.notAvailable;
  const planName = auth.me?.plan?.name ? tx(auth.me.plan.name) : t.profile.free;
  const subscriptionStatus = auth.me?.subscription?.status ?? "inactive";

  return (
    <AppShell title={t.profile.pageTitle} activeLabel="Profile">
      <div className="mx-auto max-w-4xl space-y-6">
        {/* Header */}
        <Card className="overflow-hidden border-border/70 shadow-soft">
          <div className="h-24 bg-gradient-hero" />
          <div className="px-6 pb-6">
            <div className="-mt-10 flex flex-wrap items-end gap-4">
              <Avatar className="h-20 w-20 border-4 border-background">
                {avatarSrc && <AvatarImage src={avatarSrc} alt="" />}
                <AvatarFallback className="bg-gradient-brand text-2xl font-bold text-primary-foreground">
                  {initials}
                </AvatarFallback>
              </Avatar>
              <div className="flex-1">
                <div className="flex items-center gap-2">
                  <h2 className="font-display text-2xl font-bold">{user.name}</h2>
                  <Badge className="gap-1 bg-gradient-brand text-primary-foreground">
                    <level.icon className="h-3 w-3" /> {t.levels[levelId - 1].name}
                  </Badge>
                </div>
                <p className="text-muted-foreground">
                  {user.major?.name ?? t.profile.majorNotSet} ·{" "}
                  {user.college?.name ?? t.profile.collegeNotSet}
                </p>
              </div>
              <div className="flex flex-wrap gap-2">
                <Button asChild variant="outline" size="sm">
                  <Link to="/profile/edit">
                    <Pencil className="h-4 w-4" /> {t.profile.editProfile}
                  </Link>
                </Button>
                <Button asChild variant="outline" size="sm">
                  <Link to="/profile/settings">
                    <Settings className="h-4 w-4" /> {t.profile.settings}
                  </Link>
                </Button>
              </div>
            </div>
            <Separator className="my-5" />
            <div className="grid gap-3 text-sm sm:grid-cols-2">
              <p className="flex items-center gap-2 text-muted-foreground">
                <Mail className="h-4 w-4" /> {user.email}
              </p>
              <p className="flex items-center gap-2 text-muted-foreground">
                <MapPin className="h-4 w-4" /> {user.country || t.profile.countryNotSet}
              </p>
              <p className="flex items-center gap-2 text-muted-foreground">
                <GraduationCap className="h-4 w-4" />{" "}
                {user.college?.name ?? t.profile.collegeNotSet}
              </p>
              <p className="flex items-center gap-2 text-muted-foreground">
                <Calendar className="h-4 w-4" /> {fill(t.profile.joined, { date: joined })}
              </p>
            </div>
          </div>
        </Card>

        <div className="grid gap-6 lg:grid-cols-3">
          {/* Stats */}
          {[
            {
              label: t.profile.summaries,
              value: dashboard?.counts?.summaries ?? 0,
              icon: FileText,
              color: "bg-chart-2",
            },
            {
              label: t.profile.studyHours,
              value: Math.round((dashboard?.study_minutes ?? 0) / 60),
              icon: Sparkles,
              color: "bg-chart-3",
            },
          ].map((s) => (
            <Card key={s.label} className="border-border/70 p-5 shadow-soft">
              <div
                className={`grid h-10 w-10 place-items-center rounded-xl ${s.color} text-primary-foreground`}
              >
                <s.icon className="h-5 w-5" />
              </div>
              <p className="mt-3 font-display text-2xl font-bold">{s.value}</p>
              <p className="text-sm text-muted-foreground">{s.label}</p>
            </Card>
          ))}
        </div>

        {/* Level progression */}
        <Card className="border-border/70 p-6 shadow-soft">
          <div className="flex items-center justify-between">
            <h3 className="font-bold">{t.profile.studentLevel}</h3>
            <span className="text-sm text-muted-foreground">
              {fill(t.profile.level, { level: levelId })}
            </span>
          </div>
          <Progress value={(levelId / LEVELS.length) * 100} className="mt-3" />
          <div className="mt-5 grid gap-4 sm:grid-cols-3">
            {LEVELS.map((l) => {
              const reached = levelId >= l.id;
              const current = levelId === l.id;
              return (
                <div
                  key={l.id}
                  className={`rounded-xl border p-4 ${current ? "border-primary bg-secondary/50 shadow-soft" : "border-border/70"}`}
                >
                  <div
                    className={`grid h-9 w-9 place-items-center rounded-lg ${l.color} text-primary-foreground`}
                  >
                    <l.icon className="h-4 w-4" />
                  </div>
                  <div className="mt-3 flex items-center gap-1.5">
                    <p className="font-semibold">{t.levels[l.id - 1].name}</p>
                    {reached && <CheckCircle2 className="h-4 w-4 text-success" />}
                  </div>
                  <p className="mt-0.5 text-xs text-muted-foreground">
                    {t.levels[l.id - 1].tagline}
                  </p>
                  <ul className="mt-3 space-y-1.5">
                    {t.levels[l.id - 1].perks.map((p) => (
                      <li
                        key={p}
                        className="flex items-start gap-1.5 text-xs text-muted-foreground"
                      >
                        <CheckCircle2 className="mt-0.5 h-3 w-3 shrink-0 text-primary" /> {p}
                      </li>
                    ))}
                  </ul>
                </div>
              );
            })}
          </div>
        </Card>

        {/* Provider mode — Advanced student only */}
        {level.canTutor && (
          <Card className="border-border/70 bg-gradient-hero p-6 shadow-soft">
            <div className="flex flex-wrap items-start justify-between gap-4">
              <div className="flex items-start gap-3">
                <div className="grid h-11 w-11 place-items-center rounded-xl bg-gradient-brand text-primary-foreground">
                  <Crown className="h-5 w-5" />
                </div>
                <div>
                  <h3 className="font-bold">{t.profile.providerMode}</h3>
                  <p className="mt-1 max-w-md text-sm text-muted-foreground">
                    {t.profile.providerBody}
                  </p>
                  <div className="mt-2 flex items-center gap-1 text-sm">
                    <Star className="h-4 w-4 fill-accent text-accent" />
                    <span className="font-semibold">4.9</span>
                    <span className="text-muted-foreground">
                      {fill(t.profile.sessionsTaught, { count: 23 })}
                    </span>
                  </div>
                </div>
              </div>
              <div className="flex flex-col items-end gap-2">
                <div className="flex items-center gap-2">
                  <span className="text-sm font-medium">
                    {tutoring ? t.profile.available : t.profile.paused}
                  </span>
                  <Switch checked={tutoring} onCheckedChange={setTutoring} />
                </div>
                <Button asChild variant="outline" size="sm">
                  <Link to="/mentor">{t.profile.openProviderDashboard}</Link>
                </Button>
              </div>
            </div>
          </Card>
        )}

        {/* Subscription */}
        <Card className="border-border/70 p-6 shadow-soft">
          <div className="flex flex-wrap items-center justify-between gap-4">
            <div className="flex items-center gap-3">
              <div className="grid h-11 w-11 place-items-center rounded-xl bg-gradient-brand text-primary-foreground">
                <CreditCard className="h-5 w-5" />
              </div>
              <div>
                <div className="flex items-center gap-2">
                  <h3 className="font-bold">{fill(t.profile.planTitle, { plan: planName })}</h3>
                  <Badge variant="secondary" className="gap-1">
                    <CheckCircle2 className="h-3 w-3 text-success" /> {tx(subscriptionStatus)}
                  </Badge>
                </div>
                <p className="text-sm text-muted-foreground">
                  {auth.me?.usage
                    ? fill(t.profile.usage, {
                        used: auth.me.usage.uploads_used,
                        limit: auth.me.usage.uploads_limit ?? t.profile.unlimited,
                      })
                    : t.profile.usageUnavailable}
                </p>
              </div>
            </div>
            <Button asChild variant="outline" size="sm">
              <Link to="/pricing">{t.profile.manageSubscription}</Link>
            </Button>
          </div>
        </Card>
        {error && (
          <p role="alert" className="text-sm text-muted-foreground">
            {error}
          </p>
        )}
      </div>
    </AppShell>
  );
}
