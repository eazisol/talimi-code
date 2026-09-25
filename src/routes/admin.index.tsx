import { useState } from "react";
import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Progress } from "@/components/ui/progress";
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
import { fetchAdminStats, fetchPeople } from "@/lib/admin-api";
import { toast } from "sonner";
import { fill, useAppT } from "@/lib/i18n-app";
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

const services = [
  { name: "API", ok: true },
  { name: "Transcription", ok: true },
  { name: "AI Gateway", ok: false },
  { name: "Payments", ok: true },
];

function AdminDashboard() {
  const navigate = useNavigate();
  const { t } = useAppT();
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
    value: Math.round((g.value / growthMax) * 100),
  }));
  const reports = stats?.reports ?? [];
  const goToMentors = () => navigate({ to: "/admin/mentors" });
  const [approvals, setApprovals] = useState<Record<string, "Pending" | "Approved" | "Rejected">>(
    {},
  );
  const getApproval = (id: string, initial?: "Pending" | "Approved" | "Rejected") =>
    approvals[id] ?? initial ?? "Approved";
  const decide = (id: string, name: string, status: "Approved" | "Rejected") => {
    setApprovals((s) => ({ ...s, [id]: status }));
    toast.success(`${name} ${status === "Approved" ? t.admin.approved : t.admin.rejected}`);
  };

  return (
    <AppShell
      title={t.admin.pageTitle}
      role="admin"
      activeLabel="Overview"
      action={
        <Button variant="hero" size="sm" className="gap-1.5">
          <UserPlus className="h-4 w-4" />{" "}
          <span className="hidden sm:inline">{t.admin.inviteAdmin}</span>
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
            <div className="flex h-52 items-end gap-3">
              {growth.map((g) => (
                <div key={g.month} className="flex flex-1 flex-col items-center gap-2">
                  <div
                    className="w-full rounded-t-lg bg-gradient-brand transition-all"
                    style={{ height: `${g.value}%` }}
                  />
                  <span className="text-xs text-muted-foreground">{g.month}</span>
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
                      {mentorsQuery.isLoading ? t.admin.loadingMentors : t.admin.noMentors}
                    </TableCell>
                  </TableRow>
                )}
                {mentors.map((m) => {
                  const approval = getApproval(m.id, m.approvalStatus);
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
                          {m.subscription}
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
                        <AdminActionsMenu
                          onView={goToMentors}
                          onEdit={goToMentors}
                          onAccept={
                            approval !== "Approved"
                              ? () => decide(m.id, m.name, "Approved")
                              : undefined
                          }
                          onReject={
                            approval !== "Rejected"
                              ? () => decide(m.id, m.name, "Rejected")
                              : undefined
                          }
                        />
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
                    <p className="truncate text-sm font-semibold">{r.type}</p>
                    <p className="truncate text-xs text-muted-foreground">{r.detail}</p>
                    <p className="text-xs text-muted-foreground">{r.when}</p>
                  </div>
                  <Badge
                    variant={r.status === "open" ? "destructive" : "secondary"}
                    className="shrink-0"
                  >
                    {r.status}
                  </Badge>
                </div>
              ))}
            </div>
            <Button asChild variant="outline" size="sm" className="mt-4 w-full">
              <Link to="/admin/community">
                {t.admin.openModeration} <ArrowRight className="h-4 w-4" />
              </Link>
            </Button>
          </Card>

          <Card className="border-border/70 p-5 shadow-soft">
            <h3 className="flex items-center gap-2 font-bold">
              <Server className="h-4 w-4" /> {t.admin.systemHealth}
            </h3>
            <div className="mt-4 space-y-3">
              {services.map((s) => (
                <div key={s.name} className="flex items-center justify-between">
                  <span className="text-sm font-medium">{s.name}</span>
                  <span
                    className={`flex items-center gap-1 text-xs font-medium ${s.ok ? "text-success" : "text-destructive"}`}
                  >
                    {s.ok ? (
                      <CheckCircle2 className="h-3.5 w-3.5" />
                    ) : (
                      <Clock className="h-3.5 w-3.5" />
                    )}
                    {s.ok ? t.admin.operational : t.admin.degraded}
                  </span>
                </div>
              ))}
            </div>
          </Card>

          <Card className="border-border/70 p-5 shadow-soft">
            <h3 className="font-bold">{t.admin.storageUsage}</h3>
            <p className="mt-3 text-sm text-muted-foreground">{t.admin.storageBody}</p>
            <Progress value={72} className="mt-2" />
            <p className="mt-2 text-xs text-muted-foreground">
              {fill(t.admin.storageUsed, { used: "1.44 TB", total: "2 TB" })}
            </p>
          </Card>
        </div>
      </div>
    </AppShell>
  );
}
