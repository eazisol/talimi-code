import { createFileRoute } from "@tanstack/react-router";
import { ProviderPayoutsCard } from "@/components/billing/ProviderPayoutsCard";
import { ProviderPlanCard } from "@/components/billing/ProviderPlanCard";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import { Wallet, Clock, TrendingUp, Download, Video, MessageSquare } from "lucide-react";
import { useQuery } from "@tanstack/react-query";
import { ErrorState } from "@/components/app/StateViews";
import { errorMessage } from "@/lib/api";
import { fetchMentorEarnings, fetchMentorEarningsSummary } from "@/lib/admin-api";
import { monthLabel, useAppT } from "@/lib/i18n-app";
import { formatDateOnly } from "@/lib/i18n-lang";

export const Route = createFileRoute("/mentor/earnings")({
  head: () => ({
    meta: [
      { title: "Earnings — Provider — Talimi" },
      {
        name: "description",
        content: "Track your earnings, payouts and transaction history on Talimi.",
      },
    ],
  }),
  component: EarningsPage,
});

function EarningsPage() {
  const { t, lang } = useAppT();
  const rowsQuery = useQuery({ queryKey: ["mentor", "earnings"], queryFn: fetchMentorEarnings });
  const summaryQuery = useQuery({
    queryKey: ["mentor", "earnings", "summary"],
    queryFn: fetchMentorEarningsSummary,
  });

  const rows = rowsQuery.data ?? [];
  const summary = summaryQuery.data;
  const monthly = summary?.monthly ?? [];
  const max = Math.max(1, ...monthly.map((m) => m.value));

  const money = (n?: number) => `$${(n ?? 0).toFixed(2)}`;
  // "Available balance" and "Lifetime" are hidden until real payment tracking exists: no session can
  // become paid yet, so both would always read $0.00. This month and Pending come from the sessions.
  const kpis = [
    {
      label: summary?.labels?.pending?.[lang] || t.mentorEarnings.pending,
      value: money(summary?.pending),
      icon: Clock,
      tint: "bg-chart-1",
    },
    {
      label: summary?.labels?.expected?.[lang] || t.mentorEarnings.expected,
      value: money(summary?.expected),
      icon: Clock,
      tint: "bg-chart-2",
    },
    {
      label: t.mentorEarnings.thisMonth,
      value: money(summary?.this_month),
      icon: TrendingUp,
      tint: "bg-success",
    },
  ];

  const failed = (rowsQuery.isError && !rowsQuery.data) || (summaryQuery.isError && !summary);
  if (failed) {
    return (
      <AppShell title={t.mentorEarnings.pageTitle} role="mentor" activeLabel="Earnings">
        <ErrorState
          message={errorMessage(rowsQuery.error ?? summaryQuery.error, t.states.errorMessage)}
          onRetry={() => {
            void rowsQuery.refetch();
            void summaryQuery.refetch();
          }}
        />
      </AppShell>
    );
  }

  return (
    <AppShell
      title={t.mentorEarnings.pageTitle}
      role="mentor"
      activeLabel="Earnings"
      action={
        <Button variant="hero" size="sm" className="gap-1.5" disabled>
          <Wallet className="h-4 w-4" />{" "}
          <span className="hidden sm:inline">{t.mentorEarnings.withdraw}</span>
        </Button>
      }
    >
      <div className="mb-6 grid grid-cols-2 gap-3">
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

      <Card className="mb-6 border-border/70 p-5 shadow-soft">
        <div className="mb-4 flex items-center justify-between">
          <h3 className="text-lg font-bold">{t.mentorEarnings.monthlyEarnings}</h3>
          <Badge variant="secondary">{t.mentorEarnings.lastSixMonths}</Badge>
        </div>
        <div className="flex h-52 items-end gap-3">
          {monthly.map((m) => (
            <div key={m.month} className="flex h-full flex-1 flex-col items-center justify-end gap-2">
              <span className="text-xs font-medium tabular-nums">${m.value.toFixed(2)}</span>
              {/* E-1: the bar needs a definite-height box, otherwise a % height collapses to zero. */}
              <div className="flex min-h-0 w-full flex-1 items-end">
                <div
                  className="w-full rounded-t-lg bg-gradient-brand transition-all"
                  style={{ height: `${Math.max(m.value > 0 ? 4 : 0, (m.value / max) * 100)}%` }}
                />
              </div>
              <span className="text-xs text-muted-foreground">{monthLabel(m.month, lang)}</span>
            </div>
          ))}
        </div>
      </Card>

      <Card className="border-border/70 shadow-soft">
        <div className="flex items-center justify-between border-b border-border/70 px-5 py-3">
          <h3 className="font-bold">{t.mentorEarnings.transactions}</h3>
          <Button variant="outline" size="sm" className="gap-1.5" disabled>
            <Download className="h-4 w-4" /> {t.mentorEarnings.export}
          </Button>
        </div>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{t.mentorEarnings.student}</TableHead>
              <TableHead className="hidden md:table-cell">{t.mentorEarnings.service}</TableHead>
              <TableHead className="hidden sm:table-cell">{t.mentorEarnings.date}</TableHead>
              <TableHead className="text-end">{t.mentorEarnings.gross}</TableHead>
              <TableHead className="hidden text-end sm:table-cell">
                {t.mentorEarnings.fee}
              </TableHead>
              <TableHead className="text-end">{t.mentorEarnings.net}</TableHead>
              <TableHead>{t.mentorEarnings.status}</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {rows.length === 0 && (
              <TableRow>
                <TableCell colSpan={7} className="py-10 text-center text-muted-foreground">
                  {rowsQuery.isLoading ? t.mentorEarnings.loading : t.mentorEarnings.empty}
                </TableCell>
              </TableRow>
            )}
            {rows.map((e) => (
              <TableRow key={e.id}>
                <TableCell className="font-medium">{e.student}</TableCell>
                <TableCell className="hidden md:table-cell">
                  <span className="inline-flex items-center gap-1.5 text-sm text-muted-foreground">
                    {e.type === "zoom" ? (
                      <Video className="h-4 w-4" />
                    ) : (
                      <MessageSquare className="h-4 w-4" />
                    )}
                    {`${e.type === "zoom" ? t.mentorEarnings.serviceVideo : t.mentorEarnings.serviceChat} · ${e.topic || t.mentorEarnings.defaultTopic}`}
                  </span>
                </TableCell>
                <TableCell className="hidden text-sm text-muted-foreground sm:table-cell">
                  {formatDateOnly(e.date)}
                </TableCell>
                <TableCell className="text-end">${e.amount.toFixed(2)}</TableCell>
                <TableCell className="hidden text-end text-muted-foreground sm:table-cell">
                  -${e.fee.toFixed(2)}
                </TableCell>
                <TableCell className="text-end font-semibold">${e.net.toFixed(2)}</TableCell>
                <TableCell>
                  <Badge
                    className={
                      e.status === "Paid"
                        ? "bg-success text-primary-foreground"
                        : e.status === "Scheduled"
                          ? "bg-secondary text-foreground"
                          : "bg-amber-500 text-white"
                    }
                  >
                    {e.status === "Paid"
                      ? t.mentorEarnings.statusPaid
                      : e.status === "Pending"
                        ? t.mentorEarnings.statusPending
                        : e.status === "Scheduled"
                          ? t.mentorEarnings.statusScheduled
                          : e.status === "Awaiting completion"
                            ? t.mentorSessions.statusAwaiting
                            : e.status}
                  </Badge>
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </Card>
      <ProviderPlanCard />
      <ProviderPayoutsCard />
    </AppShell>
  );
}
