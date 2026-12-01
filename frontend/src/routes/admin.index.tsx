import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import { AdminActionsMenu } from "@/components/admin/AdminActionsMenu";
import { ApprovalBadge } from "@/components/admin/PeopleAdmin";
import { useQuery } from "@tanstack/react-query";
import { ErrorState } from "@/components/app/StateViews";
import { errorMessage } from "@/lib/api";
import { fetchAdminStats, fetchPeople } from "@/lib/admin-api";
import { timeAgo } from "@/lib/forum-api";
import { fill, monthLabel, planLabel, useAppT } from "@/lib/i18n-app";
import {
  Users,
  GraduationCap,
  DollarSign,
  Activity,
  ArrowRight,
  Flag,
  UserPlus,
  TrendingUp,
  Server,
  CheckCircle2,
  Clock,
} from "lucide-react";

export const Route = createFileRoute("/admin/")({
  head: () => ({
    meta: [
      { title: "Admin Dashboard — Talimi" },
      {
        name: "description",
        content:
          "Platform overview: users, mentors, revenue, moderation and system health for Talimi.",
      },
    ],
  }),
  component: AdminDashboard,
});

const subColor: Record<string, string> = {
  Premium: "bg-chart-4 text-primary-foreground",
  Pro: "bg-chart-1 text-primary-foreground",
  Free: "bg-secondary text-foreground",
};

function formatBytes(bytes: number) {
  if (bytes < 1024) return `${bytes} B`;
  const units = ["KB", "MB", "GB", "TB"];
  let value = bytes / 1024;
  let i = 0;
  while (value >= 1024 && i < units.length - 1) {
    value /= 1024;
    i += 1;
  }
  return `${value.toFixed(value < 10 ? 2 : 1)} ${units[i]}`;
}

function AdminDashboard() {
  const navigate = useNavigate();
  const { t, lang } = useAppT();
  const statsQuery = useQuery({ queryKey: ["admin", "stats"], queryFn: fetchAdminStats });
  const mentorsQuery = useQuery({
    queryKey: ["admin", "people", "mentor"],
    queryFn: () => fetchPeople("mentor"),
  });
  const stats = statsQuery.data;
  const mentors = (mentorsQuery.data ?? []).slice(0, 5);

  const kpis = [
    {
      label: t.admin.totalUsers,
      value: (stats?.users_total ?? 0).toLocaleString(),
      icon: Users,
      tint: "bg-chart-1",
      delta: fill(t.admin.thisMonth, { count: stats?.users_new_this_month ?? 0 }),
    },
    {
      label: t.admin.activeMentors,
      value: String(stats?.mentors_active ?? 0),
      icon: GraduationCap,
      tint: "bg-chart-3",
      delta: fill(t.admin.pending, { count: stats?.mentors_pending ?? 0 }),
    },
    {
      label: t.admin.revenueMonth,
      value: `$${((stats?.mrr_cents ?? 0) / 100).toLocaleString(undefined, { maximumFractionDigits: 0 })}`,
      icon: DollarSign,
      tint: "bg-chart-4",
      delta: fill(t.admin.summariesCount, { count: stats?.summaries_total ?? 0 }),
    },
    {
      label: t.admin.sessions,
      value: String(stats?.sessions_total ?? 0),
      icon: Activity,
      tint: "bg-chart-2",
      delta: fill(t.admin.thisMonth, { count: stats?.sessions_this_month ?? 0 }),
    },
  ];

  const rawGrowth = stats?.growth ?? [];
  const growthMax = Math.max(1, ...rawGrowth.map((g) => g.value));
  const growth = rawGrowth.map((g) => ({
    month: g.month,
    count: g.value,
    // a month with users always shows a visible bar; an empty month shows a thin baseline
    value: g.value > 0 ? Math.max(6, Math.round((g.value / growthMax) * 100)) : 2,
  }));
  const growthEmpty = rawGrowth.every((g) => g.value === 0);
  const reports = stats?.reports ?? [];
  const goToMentors = () => navigate({ to: "/admin/mentors" });
  const system = stats?.system;
  const registry = system?.integrations ?? null;
  const services: {
    name: string;
    ok: boolean | null;
    okLabel?: string;
    badLabel?: string;
    to?: string;
    key?: string;
  }[] = [
    { name: t.adminB5.healthApi, ok: !statsQuery.isError },
    { name: t.integrationsAdmin.health.database, ok: system ? (system.database_ok ?? null) : null },
    { name: t.adminB5.healthQueue, ok: system?.queue_healthy ?? null },
    // The Scheduler writes a heartbeat; until it has ever run the status is honestly unknown.
    {
      name: t.integrationsAdmin.health.scheduler,
      ok: system?.scheduler === "running" ? true : system?.scheduler === "stalled" ? false : null,
    },
    // Registered integrations: health comes from the integration registry and each row opens its tab.
    ...(registry
      ? registry.items
          .filter((i) => i.criticality === "critical" || i.status !== "not_configured")
          .filter((i) => i.status !== "disabled" || i.criticality === "critical")
          .map((i) => ({
            key: i.key,
            name: t.integrationsAdmin.providers[i.key]?.name ?? i.name,
            // Optional integrations that are simply unconfigured or disabled are neutral, never "degraded".
            ok:
              i.status === "connected"
                ? true
                : ["not_tested", "not_configured", "disabled", "unsupported", "stale"].includes(
                      i.status,
                    ) && i.criticality !== "critical"
                  ? null
                  : false,
            okLabel: t.integrationsAdmin.status[i.status] ?? i.status,
            badLabel: t.integrationsAdmin.status[i.status] ?? i.status,
            to: `/admin/integrations?tab=${i.key}`,
          }))
      : [
          {
            name: t.adminB5.healthGemini,
            ok: system ? system.gemini_configured : null,
            okLabel: t.adminB5.configured,
            badLabel: t.adminB5.notConfigured,
          },
          {
            name: t.adminB5.healthOpenai,
            ok: system ? system.openai_configured : null,
            okLabel: t.adminB5.configured,
            badLabel: t.adminB5.notConfigured,
          },
        ]),
  ];

  if (statsQuery.isError && !stats) {
    return (
      <AppShell title={t.admin.pageTitle} role="admin" activeLabel="Overview">
        <ErrorState
          message={errorMessage(statsQuery.error, t.states.errorMessage)}
          onRetry={() => {
            void statsQuery.refetch();
            void mentorsQuery.refetch();
          }}
        />
      </AppShell>
    );
  }

  return (
    <AppShell
      title={t.admin.pageTitle}
      role="admin"
      activeLabel="Overview"
      action={
        <Button asChild variant="hero" size="sm" className="gap-1.5">
          <Link to="/admin/list">
            <UserPlus className="h-4 w-4" />{" "}
            <span className="hidden sm:inline">{t.admin.inviteAdmin}</span>
          </Link>
        </Button>
      }
    >
      {/* KPIs */}
      <div className="mb-8 grid grid-cols-2 gap-3 lg:grid-cols-4">
        {kpis.map((k) => (
          <Card key={k.label} className="border-border/70 p-5 shadow-soft">
            <div
              className={`grid h-11 w-11 place-items-center rounded-xl ${k.tint} text-primary-foreground`}
            >
              <k.icon className="h-5 w-5" />
            </div>
            <p className="mt-3 text-2xl font-extrabold">{k.value}</p>
            <p className="text-sm text-muted-foreground">{k.label}</p>
            <p className="mt-1 flex items-center gap-1 text-xs font-medium text-success">
              <TrendingUp className="h-3 w-3" /> {k.delta}
            </p>
          </Card>
        ))}
      </div>

      <div className="grid gap-6 lg:grid-cols-3">
        {/* Growth chart */}
        <div className="lg:col-span-2">
          <Card className="border-border/70 p-5 shadow-soft">
            <div className="mb-4 flex items-center justify-between">
              <h3 className="text-lg font-bold">{t.admin.userGrowth}</h3>
              <Badge variant="secondary">{t.admin.lastSixMonths}</Badge>
            </div>
            {growthEmpty && (
              <p className="mb-2 text-sm text-muted-foreground">{t.admin.noGrowth}</p>
            )}
            <div className="flex h-52 items-end gap-3">
              {growth.map((g) => (
                <div
                  key={g.month}
                  className="flex h-full flex-1 flex-col items-center justify-end gap-1"
                >
                  <span className="text-xs font-semibold">{g.count}</span>
                  <div
                    className={`w-full rounded-t-lg transition-all ${g.count > 0 ? "bg-gradient-brand" : "bg-border"}`}
                    style={{ height: `${g.value * 0.8}%` }}
                  />
                  <span className="text-xs text-muted-foreground">{monthLabel(g.month, lang)}</span>
                </div>
              ))}
            </div>
          </Card>

          <div className="mb-3 mt-8 flex items-center justify-between">
            <h3 className="text-lg font-bold">{t.admin.mentors}</h3>
            <Link to="/admin/mentors" className="text-sm font-medium text-primary hover:underline">
              {t.admin.viewAll}
            </Link>
          </div>
          <Card className="border-border/70 shadow-soft overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>{t.admin.name}</TableHead>
                  <TableHead className="hidden md:table-cell">{t.admin.contact}</TableHead>
                  <TableHead className="hidden lg:table-cell">{t.admin.rating}</TableHead>
                  <TableHead className="hidden sm:table-cell">{t.admin.plan}</TableHead>
                  <TableHead className="hidden sm:table-cell">{t.admin.joined}</TableHead>
                  <TableHead>{t.admin.approval}</TableHead>
                  <TableHead>{t.admin.status}</TableHead>
                  <TableHead className="text-end">{t.admin.actions}</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {mentors.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={8} className="py-8 text-center text-muted-foreground">
                      {mentorsQuery.isLoading
                        ? t.admin.loadingMentors
                        : mentorsQuery.isError
                          ? errorMessage(mentorsQuery.error, t.states.errorMessage)
                          : t.admin.noMentors}
                    </TableCell>
                  </TableRow>
                )}
                {mentors.map((m) => {
                  const approval = m.approvalStatus ?? "Approved";
                  return (
                    <TableRow key={m.id}>
                      <TableCell>
                        <div className="flex items-center gap-3">
                          <Avatar className="h-9 w-9 shrink-0">
                            <AvatarFallback
                              className={`${m.color} text-xs font-bold text-primary-foreground`}
                            >
                              {m.initials}
                            </AvatarFallback>
                          </Avatar>
                          <div className="min-w-0">
                            <p className="truncate font-medium">{m.name}</p>
                            <p className="truncate text-xs text-muted-foreground md:hidden">
                              {m.email}
                            </p>
                          </div>
                        </div>
                      </TableCell>
                      <TableCell className="hidden md:table-cell">
                        <p className="text-sm">{m.email}</p>
                        <p className="text-xs text-muted-foreground">{m.phone}</p>
                      </TableCell>
                      <TableCell className="hidden lg:table-cell">
                        ⭐ {m.rating} · {m.sessions}
                      </TableCell>
                      <TableCell className="hidden sm:table-cell">
                        <Badge className={subColor[m.subscription ?? "Free"]}>
                          {planLabel(t, m.subscription ?? "Free")}
                        </Badge>
                      </TableCell>
                      <TableCell className="hidden text-sm text-muted-foreground sm:table-cell">
                        {m.joined}
                      </TableCell>
                      <TableCell>
                        <ApprovalBadge status={approval} />
                      </TableCell>
                      <TableCell>
                        <span
                          className={`inline-flex items-center gap-1.5 text-xs font-medium ${m.active ? "text-success" : "text-muted-foreground"}`}
                        >
                          <span
                            className={`h-2 w-2 rounded-full ${m.active ? "bg-success" : "bg-muted-foreground"}`}
                          />
                          {m.active ? t.admin.active : t.admin.inactive}
                        </span>
                      </TableCell>
                      <TableCell className="text-end">
                        <AdminActionsMenu onView={goToMentors} onEdit={goToMentors} />
                      </TableCell>
                    </TableRow>
                  );
                })}
              </TableBody>
            </Table>
          </Card>
        </div>

        {/* Right rail */}
        <div className="space-y-6">
          <Card className="border-border/70 p-5 shadow-soft">
            <div className="flex items-center justify-between">
              <h3 className="font-bold">{t.admin.moderationQueue}</h3>
              <Badge variant="destructive">{reports.length}</Badge>
            </div>
            <div className="mt-4 space-y-3">
              {reports.length === 0 && (
                <p className="text-sm text-muted-foreground">{t.admin.nothingToModerate}</p>
              )}
              {reports.map((r) => (
                <div key={r.id} className="flex items-start gap-3">
                  <span className="mt-1 grid h-7 w-7 shrink-0 place-items-center rounded-lg bg-secondary text-primary">
                    <Flag className="h-3.5 w-3.5" />
                  </span>
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-semibold">
                      {r.target_type === "thread"
                        ? t.adminCommunity.thread
                        : r.target_type === "reply"
                          ? t.adminCommunity.reply
                          : r.type}
                    </p>
                    <p className="truncate text-xs text-muted-foreground">{r.detail}</p>
                    <p className="text-xs text-muted-foreground">
                      {r.created_at ? timeAgo(r.created_at, t.communityB4.time, lang) : r.when}
                    </p>
                  </div>
                  <Badge
                    variant={r.status === "open" ? "destructive" : "secondary"}
                    className="shrink-0"
                  >
                    {r.status === "open"
                      ? t.adminCommunity.open
                      : r.status === "reviewed"
                        ? t.adminCommunity.reviewed
                        : r.status === "dismissed"
                          ? t.adminCommunity.dismissed
                          : r.status}
                  </Badge>
                </div>
              ))}
            </div>
            <Button asChild variant="outline" size="sm" className="mt-4 w-full">
              <Link to="/admin/community">
                {t.admin.openModeration} <ArrowRight className="h-4 w-4 rtl:rotate-180" />
              </Link>
            </Button>
          </Card>

          <Card className="border-border/70 p-5 shadow-soft">
            <h3 className="flex items-center gap-2 font-bold">
              <Server className="h-4 w-4" /> {t.admin.systemHealth}
            </h3>
            <div className="mt-4 space-y-3">
              {services.map((s) => (
                <div
                  key={s.name}
                  className="flex items-center justify-between"
                  data-testid={s.key ? `system-health-${s.key}` : undefined}
                >
                  {s.to ? (
                    <a
                      href={s.to}
                      className="text-sm font-medium text-primary underline-offset-2 hover:underline"
                    >
                      {s.name}
                    </a>
                  ) : (
                    <span className="text-sm font-medium">{s.name}</span>
                  )}
                  <span
                    className={`flex items-center gap-1 text-xs font-medium ${s.ok === null ? "text-muted-foreground" : s.ok ? "text-success" : "text-destructive"}`}
                  >
                    {s.ok ? (
                      <CheckCircle2 className="h-3.5 w-3.5" />
                    ) : (
                      <Clock className="h-3.5 w-3.5" />
                    )}
                    {s.ok === null
                      ? t.adminB5.unknown
                      : s.ok
                        ? (s.okLabel ?? t.admin.operational)
                        : (s.badLabel ?? t.admin.degraded)}
                  </span>
                </div>
              ))}
            </div>
            {registry ? (
              <p className="mt-3 text-xs text-muted-foreground" data-testid="system-health-summary">
                {registry.critical_failures.length > 0
                  ? `${t.integrationsAdmin.labels.criticalFailures}: ${registry.critical_failures.length}`
                  : t.integrationsAdmin.labels.allHealthy}
                {registry.pending_changes > 0
                  ? ` · ${t.integrationsAdmin.labels.pendingChanges}: ${registry.pending_changes}`
                  : ""}
              </p>
            ) : null}
          </Card>

          <Card className="border-border/70 p-5 shadow-soft">
            <h3 className="font-bold">{t.adminB5.recordingsStored}</h3>
            <p className="mt-3 text-2xl font-extrabold" data-testid="recordings-bytes">
              {formatBytes(system?.recordings_bytes ?? 0)}
            </p>
            <p className="mt-1 text-xs text-muted-foreground">{t.adminB5.recordingsBody}</p>
          </Card>
        </div>
      </div>
    </AppShell>
  );
}
