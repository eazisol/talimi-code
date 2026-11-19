import { useMemo, useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Tabs, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Star, CheckCircle2, Flag, Trash2, Search } from "lucide-react";
import { AdminActionsMenu } from "@/components/admin/AdminActionsMenu";
import { ErrorState } from "@/components/app/StateViews";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import {
  deleteAdminReview,
  fetchAdminReviews,
  tintFor,
  updateAdminReview,
  type AdminReview,
} from "@/lib/admin-api";
import { errorMessage } from "@/lib/api";
import { useAppT, type AppDict } from "@/lib/i18n-app";

export const Route = createFileRoute("/admin/reviews")({
  head: () => ({
    meta: [
      { title: "Reviews — Admin — Talimi" },
      {
        name: "description",
        content: "Moderate mentor reviews left by students: publish, flag or remove.",
      },
    ],
  }),
  component: AdminReviews,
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

const statusLabel = (t: AppDict, status: string) =>
  status === "Published"
    ? t.adminReviews.published
    : status === "Archived"
      ? t.adminReviews.archived
      : status === "Flagged"
        ? t.adminReviews.flagged
        : status;

function AdminReviews() {
  const { t } = useAppT();
  const [tab, setTab] = useState("all");
  const [search, setSearch] = useState("");
  const qc = useQueryClient();
  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: ["admin", "reviews"],
    queryFn: fetchAdminReviews,
  });
  const reviews: AdminReview[] = data ?? [];
  const invalidate = () => qc.invalidateQueries({ queryKey: ["admin", "reviews"] });

  const statusMutation = useMutation({
    mutationFn: ({ id, status }: { id: number; status: "published" | "archived" | "flagged" }) =>
      updateAdminReview(id, status),
    onSuccess: invalidate,
    onError: (e) => toast.error(errorMessage(e, t.adminReviews.updateError)),
  });
  const deleteMutation = useMutation({
    mutationFn: (id: number) => deleteAdminReview(id),
    onSuccess: () => {
      toast.success(t.adminReviews.removed);
      invalidate();
    },
    onError: (e) => toast.error(errorMessage(e, t.adminReviews.removeError)),
  });

  const setStatus = (id: number, status: "Published" | "Archived" | "Flagged") =>
    statusMutation.mutate({
      id,
      status: status.toLowerCase() as "published" | "archived" | "flagged",
    });
  const remove = (id: number) => deleteMutation.mutate(id);

  const rows = useMemo(() => {
    const list: AdminReview[] = data ?? [];
    const q = search.trim().toLowerCase();
    return list.filter((r) => {
      if (tab !== "all" && r.status.toLowerCase() !== tab) return false;
      if (
        q &&
        !(
          r.student.toLowerCase().includes(q) ||
          r.mentor.toLowerCase().includes(q) ||
          (r.text ?? "").toLowerCase().includes(q)
        )
      )
        return false;
      return true;
    });
  }, [data, tab, search]);

  const avg = reviews.length
    ? (reviews.reduce((s, r) => s + r.rating, 0) / reviews.length).toFixed(1)
    : "—";
  const kpis = [
    { label: t.adminReviews.avgRating, value: avg, icon: Star, tint: "bg-chart-4" },
    {
      label: t.adminReviews.published,
      value: String(reviews.filter((r) => r.status === "Published").length),
      icon: CheckCircle2,
      tint: "bg-success",
    },
    {
      label: t.adminReviews.archived,
      value: String(reviews.filter((r) => r.status === "Archived").length),
      icon: Star,
      tint: "bg-chart-1",
    },
    {
      label: t.adminReviews.flagged,
      value: String(reviews.filter((r) => r.status === "Flagged").length),
      icon: Flag,
      tint: "bg-chart-2",
    },
  ];

  if (isError && !data) {
    return (
      <AppShell title={t.adminReviews.pageTitle} role="admin" activeLabel="Reviews">
        <ErrorState
          message={errorMessage(error, t.states.errorMessage)}
          onRetry={() => refetch()}
        />
      </AppShell>
    );
  }

  return (
    <AppShell title={t.adminReviews.pageTitle} role="admin" activeLabel="Reviews">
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

      <div className="mb-5 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <Tabs value={tab} onValueChange={setTab}>
          <TabsList>
            <TabsTrigger value="all">{t.adminReviews.all}</TabsTrigger>
            <TabsTrigger value="published">{t.adminReviews.published}</TabsTrigger>
            <TabsTrigger value="archived">{t.adminReviews.archived}</TabsTrigger>
            <TabsTrigger value="flagged">{t.adminReviews.flagged}</TabsTrigger>
          </TabsList>
        </Tabs>
        <div className="relative sm:w-72">
          <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            placeholder={t.adminReviews.searchPlaceholder}
            className="ps-9"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
          />
        </div>
      </div>

      <div className="space-y-3">
        {rows.map((r) => (
          <Card key={r.id} className="border-border/70 p-4 shadow-soft">
            <div className="flex items-start gap-3">
              <Avatar className="h-10 w-10 shrink-0">
                <AvatarFallback
                  className={`${tintFor(r.id)} text-xs font-bold text-primary-foreground`}
                >
                  {r.student.slice(0, 2).toUpperCase()}
                </AvatarFallback>
              </Avatar>
              <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-2">
                  <p className="font-semibold">{r.student}</p>
                  <span className="text-sm text-muted-foreground">→ {r.mentor}</span>
                  {r.field && <Badge variant="secondary">{r.field}</Badge>}
                  <Stars n={r.rating} />
                  <span className="text-xs text-muted-foreground">{r.date}</span>
                  <Badge
                    className="ms-auto"
                    variant={
                      r.status === "Published"
                        ? "secondary"
                        : r.status === "Flagged"
                          ? "destructive"
                          : "default"
                    }
                  >
                    {statusLabel(t, r.status)}
                  </Badge>
                  <AdminActionsMenu
                    onArchive={() => setStatus(r.id, "Archived")}
                    onDelete={() => remove(r.id)}
                  />
                </div>
                <p className="mt-2 text-sm text-muted-foreground">{r.text}</p>
                <div className="mt-3 flex flex-wrap gap-2">
                  {r.status !== "Published" && (
                    <Button
                      size="sm"
                      variant="hero"
                      className="gap-1"
                      onClick={() => setStatus(r.id, "Published")}
                    >
                      <CheckCircle2 className="h-4 w-4" /> {t.adminReviews.publish}
                    </Button>
                  )}
                  {r.status !== "Flagged" && (
                    <Button
                      size="sm"
                      variant="outline"
                      className="gap-1"
                      onClick={() => setStatus(r.id, "Flagged")}
                    >
                      <Flag className="h-4 w-4" /> {t.adminReviews.flag}
                    </Button>
                  )}
                  <Button
                    size="sm"
                    variant="outline"
                    className="gap-1 text-destructive"
                    onClick={() => remove(r.id)}
                  >
                    <Trash2 className="h-4 w-4" /> {t.adminReviews.remove}
                  </Button>
                </div>
              </div>
            </div>
          </Card>
        ))}
        {rows.length === 0 && (
          <p className="py-10 text-center text-muted-foreground">
            {isLoading ? t.adminReviews.loading : t.adminReviews.noMatch}
          </p>
        )}
      </div>
    </AppShell>
  );
}
