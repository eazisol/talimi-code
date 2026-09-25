import { useEffect, useMemo, useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Tabs, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { toast } from "sonner";
import { Star, Archive, Flag, Loader2, MessageSquare } from "lucide-react";
import { errorMessage } from "@/lib/api";
import {
  AVATAR_TINTS,
  formatSession,
  initialsOf,
  reviewsApi,
  type ReviewDto,
} from "@/lib/sessions-api";
import { useAppT, type AppDict } from "@/lib/i18n-app";

export const Route = createFileRoute("/mentor/reviews")({
  head: () => ({
    meta: [
      { title: "Reviews — Provider — Talimi" },
      { name: "description", content: "See and manage the reviews left by your students." },
      { property: "og:title", content: "Reviews — Provider — Talimi" },
      { property: "og:description", content: "See and manage the reviews left by your students." },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: ReviewsPage,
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
  (
    ({
      published: t.mentorReviews.statusPublished,
      archived: t.mentorReviews.statusArchived,
      flagged: t.mentorReviews.statusFlagged,
    }) as Record<string, string>
  )[status] ?? status;

function ReviewsPage() {
  const { t } = useAppT();
  const [reviews, setReviews] = useState<ReviewDto[]>([]);
  const [tab, setTab] = useState("all");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;
    reviewsApi
      .list({ mine: true })
      .then((data) => {
        if (active) setReviews(data);
      })
      .catch((cause) => {
        if (active) setError(errorMessage(cause, t.mentorReviews.loadError));
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function setStatus(review: ReviewDto, status: "published" | "archived" | "flagged") {
    try {
      const updated = await reviewsApi.setStatus(review.id, status);
      setReviews((prev) => prev.map((r) => (r.id === review.id ? { ...r, ...updated } : r)));
      toast.success(
        status === "archived"
          ? t.mentorReviews.archived
          : status === "flagged"
            ? t.mentorReviews.flagged
            : t.mentorReviews.published,
      );
    } catch (cause) {
      toast.error(errorMessage(cause, t.mentorReviews.updateError));
    }
  }

  const rows = useMemo(
    () => (tab === "all" ? reviews : reviews.filter((r) => r.status === tab)),
    [reviews, tab],
  );
  const average = reviews.length
    ? (reviews.reduce((sum, r) => sum + r.rating, 0) / reviews.length).toFixed(1)
    : "—";

  return (
    <AppShell title={t.mentorReviews.pageTitle} role="mentor" activeLabel="Reviews">
      <div className="mb-6 grid grid-cols-3 gap-3">
        <Card className="border-border/70 p-5 shadow-soft">
          <p className="text-2xl font-extrabold">{average}</p>
          <p className="text-sm text-muted-foreground">{t.mentorReviews.averageRating}</p>
        </Card>
        <Card className="border-border/70 p-5 shadow-soft">
          <p className="text-2xl font-extrabold">{reviews.length}</p>
          <p className="text-sm text-muted-foreground">{t.mentorReviews.totalReviews}</p>
        </Card>
        <Card className="border-border/70 p-5 shadow-soft">
          <p className="text-2xl font-extrabold">{reviews.filter((r) => r.rating >= 5).length}</p>
          <p className="text-sm text-muted-foreground">{t.mentorReviews.fiveStar}</p>
        </Card>
      </div>

      <Tabs value={tab} onValueChange={setTab} className="mb-5">
        <TabsList>
          <TabsTrigger value="all">{t.mentorReviews.tabAll}</TabsTrigger>
          <TabsTrigger value="published">{t.mentorReviews.tabPublished}</TabsTrigger>
          <TabsTrigger value="archived">{t.mentorReviews.tabArchived}</TabsTrigger>
          <TabsTrigger value="flagged">{t.mentorReviews.tabFlagged}</TabsTrigger>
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
          {rows.map((r, i) => (
            <Card key={r.id} className="border-border/70 p-5 shadow-soft">
              <div className="flex flex-wrap items-start gap-4">
                <Avatar className="h-11 w-11 shrink-0">
                  <AvatarFallback
                    className={`${AVATAR_TINTS[i % AVATAR_TINTS.length]} font-bold text-primary-foreground`}
                  >
                    {initialsOf(r.student?.name)}
                  </AvatarFallback>
                </Avatar>
                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <p className="font-semibold">{r.student?.name ?? t.mentorReviews.student}</p>
                    <Stars n={r.rating} />
                    <Badge
                      variant={r.status === "published" ? "secondary" : "outline"}
                      className="capitalize"
                    >
                      {statusLabel(t, r.status)}
                    </Badge>
                    <span className="text-xs text-muted-foreground">
                      {formatSession(r.created_at).date}
                    </span>
                  </div>
                  {r.comment && <p className="mt-2 text-sm text-muted-foreground">{r.comment}</p>}
                  {r.tags?.length ? (
                    <div className="mt-2 flex flex-wrap gap-1.5">
                      {r.tags.map((tag) => (
                        <Badge key={tag} variant="outline" className="text-[11px]">
                          {tag}
                        </Badge>
                      ))}
                    </div>
                  ) : null}
                </div>
                <div className="flex gap-2">
                  {r.status !== "archived" && (
                    <Button
                      size="sm"
                      variant="outline"
                      className="gap-1"
                      onClick={() => setStatus(r, "archived")}
                    >
                      <Archive className="h-4 w-4" /> {t.mentorReviews.archive}
                    </Button>
                  )}
                  {r.status === "archived" && (
                    <Button size="sm" variant="outline" onClick={() => setStatus(r, "published")}>
                      {t.mentorReviews.restore}
                    </Button>
                  )}
                  {r.status !== "flagged" && (
                    <Button
                      size="sm"
                      variant="ghost"
                      className="gap-1 text-destructive"
                      onClick={() => setStatus(r, "flagged")}
                    >
                      <Flag className="h-4 w-4" /> {t.mentorReviews.report}
                    </Button>
                  )}
                </div>
              </div>
            </Card>
          ))}
          {rows.length === 0 && (
            <Card className="border-dashed p-10 text-center text-sm text-muted-foreground">
              <MessageSquare className="mx-auto mb-3 h-8 w-8" /> {t.mentorReviews.empty}
            </Card>
          )}
        </div>
      )}
    </AppShell>
  );
}
