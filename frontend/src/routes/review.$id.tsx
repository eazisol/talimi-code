import { useEffect, useState } from "react";
import { createFileRoute, Link } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { ErrorState } from "@/components/app/StateViews";
import { ApiError } from "@/lib/api";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Textarea } from "@/components/ui/textarea";
import { toast } from "sonner";
import { Star, CheckCircle2, ArrowLeft, Video, MessageSquare, Loader2 } from "lucide-react";
import { fill, useAppT, errorMessage } from "@/lib/i18n-app";
import {
  formatSession,
  initialsOf,
  reviewsApi,
  sessionsApi,
  type SessionDto,
} from "@/lib/sessions-api";

export const Route = createFileRoute("/review/$id")({
  head: () => ({
    meta: [
      { title: "Leave a review — Talimi" },
      {
        name: "description",
        content: "Rate your mentoring session and help other students choose.",
      },
      { property: "og:title", content: "Leave a review — Talimi" },
      {
        property: "og:description",
        content: "Rate your mentoring session and help other students choose.",
      },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: ReviewPage,
});

const TAGS = [
  "Clear explanations",
  "Well prepared",
  "Patient",
  "Great examples",
  "On time",
  "Helpful notes",
];

function ReviewPage() {
  const { id } = Route.useParams();
  const { t } = useAppT();
  const [session, setSession] = useState<SessionDto | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [reloadKey, setReloadKey] = useState(0);
  const [rating, setRating] = useState(5);
  const [hover, setHover] = useState(0);
  const [text, setText] = useState("");
  const [tags, setTags] = useState<string[]>([]);
  const [recommend, setRecommend] = useState(true);
  const [saving, setSaving] = useState(false);
  const [submitted, setSubmitted] = useState(false);

  useEffect(() => {
    let active = true;
    setLoading(true);
    setLoadError("");
    sessionsApi
      .get(id)
      .then((data) => {
        if (active) setSession(data);
      })
      .catch((cause) => {
        if (!active) return;
        setSession(null);
        // Only a real 404 means "no such session"; anything else is a load failure worth retrying.
        // 403 (someone else's session) reads as "not found" too, so a stranger learns nothing.
        if (!(cause instanceof ApiError && (cause.status === 404 || cause.status === 403))) {
          setLoadError(errorMessage(cause, t.states.errorMessage));
        }
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
    // `t` is intentionally not a dependency: a language switch must not refetch the session.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id, reloadKey]);

  function toggleTag(tag: string) {
    setTags((prev) => (prev.includes(tag) ? prev.filter((t) => t !== tag) : [...prev, tag]));
  }

  async function submit() {
    if (!rating) return toast.error(t.sessionReview.ratingRequired);
    setSaving(true);
    try {
      await reviewsApi.create(id, { rating, comment: text.trim() || undefined, tags, recommend });
      setSubmitted(true);
      toast.success(t.sessionReview.thanks);
    } catch (cause) {
      toast.error(errorMessage(cause, t.sessionReview.submitError));
    } finally {
      setSaving(false);
    }
  }

  if (loading) {
    return (
      <AppShell title={t.sessionReview.title} activeLabel="My sessions">
        <div className="grid place-items-center py-20 text-muted-foreground">
          <Loader2 className="h-6 w-6 animate-spin" />
        </div>
      </AppShell>
    );
  }

  if (!session && loadError) {
    return (
      <AppShell title={t.sessionReview.title} activeLabel="My sessions">
        <ErrorState message={loadError} onRetry={() => setReloadKey((k) => k + 1)} />
      </AppShell>
    );
  }

  if (!session) {
    return (
      <AppShell title={t.sessionReview.notFoundTitle} activeLabel="My sessions">
        <div className="grid place-items-center py-20 text-center">
          <p className="text-muted-foreground">{t.sessionReview.sessionNotFound}</p>
          <Button asChild variant="brand" className="mt-4">
            <Link to="/sessions">{t.sessionReview.backToSessions}</Link>
          </Button>
        </div>
      </AppShell>
    );
  }

  const mentorName = session.mentor.name ?? t.sessionReview.providerFallback;
  const when = formatSession(session.scheduled_at);
  const [submittedBefore, submittedAfter] = fill(t.sessionReview.submittedBody, { rating }).split(
    "{name}",
  );

  if (submitted) {
    return (
      <AppShell title={t.sessionReview.title} activeLabel="My sessions">
        <Card className="mx-auto max-w-lg border-border/70 p-8 text-center shadow-soft">
          <div className="mx-auto grid h-14 w-14 place-items-center rounded-2xl bg-success text-primary-foreground">
            <CheckCircle2 className="h-7 w-7" />
          </div>
          <h2 className="mt-4 font-display text-2xl font-extrabold">
            {t.sessionReview.submittedTitle}
          </h2>
          <p className="mt-2 text-muted-foreground">
            {submittedBefore}
            <span className="font-semibold text-foreground">{mentorName}</span>
            {submittedAfter}
          </p>
          <Button asChild variant="hero" className="mt-6">
            <Link to="/sessions">{t.sessionReview.backToSessions}</Link>
          </Button>
        </Card>
      </AppShell>
    );
  }

  return (
    <AppShell title={t.sessionReview.title} activeLabel="My sessions">
      <div className="mx-auto max-w-2xl">
        <Link
          to="/sessions"
          className="mb-4 inline-flex items-center gap-1.5 text-sm font-medium text-muted-foreground hover:text-foreground"
        >
          <ArrowLeft className="h-4 w-4 rtl:rotate-180" /> {t.sessionReview.backToSessions}
        </Link>

        <Card className="border-border/70 p-6 shadow-soft">
          <div className="flex items-center gap-3 rounded-xl bg-secondary/50 p-4">
            <Avatar className="h-12 w-12">
              <AvatarFallback className="bg-chart-1 font-bold text-primary-foreground">
                {initialsOf(mentorName)}
              </AvatarFallback>
            </Avatar>
            <div className="min-w-0 flex-1">
              <p className="font-semibold">{mentorName}</p>
              <p className="mt-1 flex items-center gap-1 text-xs text-muted-foreground">
                {session.type === "zoom" ? (
                  <Video className="h-3 w-3" />
                ) : (
                  <MessageSquare className="h-3 w-3" />
                )}
                {session.topic || t.sessionReview.defaultTopic} · {when.date} · {when.time}
              </p>
            </div>
          </div>

          <p className="mt-6 mb-2 text-sm font-medium">{t.sessionReview.rateSession}</p>
          <div className="flex gap-1">
            {Array.from({ length: 5 }).map((_, i) => {
              const n = i + 1;
              return (
                <button
                  key={n}
                  onMouseEnter={() => setHover(n)}
                  onMouseLeave={() => setHover(0)}
                  onClick={() => setRating(n)}
                  className="p-1"
                  aria-label={fill(t.sessionReview.starsAria, { count: n })}
                >
                  <Star
                    className={`h-8 w-8 transition-colors ${(hover || rating) >= n ? "fill-chart-4 text-chart-4" : "text-muted-foreground/40"}`}
                  />
                </button>
              );
            })}
          </div>

          <p className="mt-6 mb-2 text-sm font-medium">{t.sessionReview.whatStoodOut}</p>
          <div className="flex flex-wrap gap-2">
            {TAGS.map((tag, i) => (
              <button
                key={tag}
                onClick={() => toggleTag(tag)}
                className={`rounded-full border px-3 py-1.5 text-xs font-medium transition-colors ${tags.includes(tag) ? "border-primary bg-primary/10 text-primary" : "border-border text-muted-foreground hover:border-primary/50"}`}
              >
                {t.sessionReview.tags[i]}
              </button>
            ))}
          </div>

          <p className="mt-6 mb-2 text-sm font-medium">{t.sessionReview.recommend}</p>
          <div className="flex gap-2">
            <Button
              variant={recommend ? "default" : "outline"}
              size="sm"
              onClick={() => setRecommend(true)}
            >
              {t.sessionReview.yes}
            </Button>
            <Button
              variant={!recommend ? "destructive" : "outline"}
              size="sm"
              onClick={() => setRecommend(false)}
            >
              {t.sessionReview.no}
            </Button>
          </div>

          <p className="mt-6 mb-2 text-sm font-medium">{t.sessionReview.tellMore}</p>
          <Textarea
            value={text}
            onChange={(e) => setText(e.target.value)}
            placeholder={t.sessionReview.textPlaceholder}
            rows={4}
          />

          <div className="mt-6 flex justify-end gap-2">
            <Button asChild variant="outline">
              <Link to="/sessions">{t.sessionReview.cancel}</Link>
            </Button>
            <Button variant="hero" onClick={submit} disabled={saving}>
              {saving ? <Loader2 className="h-4 w-4 animate-spin" /> : null}{" "}
              {t.sessionReview.submit}
            </Button>
          </div>
        </Card>
      </div>
    </AppShell>
  );
}
