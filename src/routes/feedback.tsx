import { useMemo, useState } from "react";
import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { z } from "zod";
// no external validator — use inline validateSearch below
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Textarea } from "@/components/ui/textarea";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Switch } from "@/components/ui/switch";
import { Label } from "@/components/ui/label";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { SuccessState } from "@/components/app/StateViews";
import { Star, Video, MessageSquare, ShieldAlert, Clock, ArrowLeft, Send } from "lucide-react";
import { fill, useAppT } from "@/lib/i18n-app";

const searchSchema = z.object({
  sessionId: z.coerce.string().optional(),
  role: z.enum(["student", "mentor"]).optional(),
});

export const Route = createFileRoute("/feedback")({
  head: () => ({
    meta: [
      { title: "Session review — Talimi" },
      {
        name: "description",
        content: "Rate your session and flag issues privately with the Talimi admin team.",
      },
      { property: "og:title", content: "Session review — Talimi" },
      {
        property: "og:description",
        content: "Rate your session and flag issues privately with the Talimi admin team.",
      },
      { name: "robots", content: "noindex" },
    ],
  }),
  validateSearch: searchSchema.parse,
  component: FeedbackPage,
});

type PreloadedSession = {
  id: string;
  partner: string;
  initials: string;
  color: string;
  role: "mentor" | "student";
  topic: string;
  type: "zoom" | "chat";
  date: string;
  time: string;
  duration: string;
};

const DEFAULT_SESSION: PreloadedSession = {
  id: "s-9241",
  partner: "Dr. Sarah Lin",
  initials: "SL",
  color: "bg-chart-1",
  role: "mentor",
  topic: "Quantum Mechanics — Chapter 4 review",
  type: "zoom",
  date: "Mon, 20 Jul 2026",
  time: "10:00 – 11:00",
  duration: "60 min",
};

const PROMPT_TAGS = [
  "Clear explanations",
  "Well prepared",
  "Great pacing",
  "Encouraging",
  "Practical examples",
  "Great communicator",
];

function Stars({ value, onChange }: { value: number; onChange: (v: number) => void }) {
  const [hover, setHover] = useState(0);
  const { t } = useAppT();
  const active = hover || value;
  return (
    <div className="flex items-center gap-1" role="radiogroup" aria-label={t.feedback.ratingAria}>
      {[1, 2, 3, 4, 5].map((n) => (
        <button
          key={n}
          type="button"
          role="radio"
          aria-checked={value === n}
          aria-label={fill(t.feedback.starsAria, { count: n })}
          onMouseEnter={() => setHover(n)}
          onMouseLeave={() => setHover(0)}
          onClick={() => onChange(n)}
          className="rounded-md p-1 transition-transform hover:scale-110"
        >
          <Star
            className={`h-9 w-9 ${
              n <= active ? "fill-chart-4 text-chart-4" : "text-muted-foreground/40"
            }`}
          />
        </button>
      ))}
      <span className="ms-3 text-sm font-medium text-muted-foreground">
        {value ? fill(t.feedback.outOf5, { value }) : t.feedback.tapToRate}
      </span>
    </div>
  );
}

function FeedbackPage() {
  const navigate = useNavigate();
  const { t } = useAppT();
  const { role: roleFromUrl } = Route.useSearch();
  const role: "student" | "mentor" = roleFromUrl ?? "student";
  const session = DEFAULT_SESSION;

  const [rating, setRating] = useState(0);
  const [tags, setTags] = useState<string[]>([]);
  const [comment, setComment] = useState("");
  const [hadProblem, setHadProblem] = useState(false);
  const [problemDetail, setProblemDetail] = useState("");
  const [recommend, setRecommend] = useState(true);
  const [submitted, setSubmitted] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const missingRating = rating === 0;
  const missingProblem = hadProblem && problemDetail.trim().length < 8;

  const partnerLabel = role === "mentor" ? t.feedback.yourStudent : t.feedback.yourProvider;

  const roleCopy = useMemo(
    () =>
      role === "mentor"
        ? { heading: t.feedback.mentorHeading, subheading: t.feedback.mentorSub }
        : { heading: t.feedback.studentHeading, subheading: t.feedback.studentSub },
    [role, t],
  );

  function toggleTag(t: string) {
    setTags((prev) => (prev.includes(t) ? prev.filter((x) => x !== t) : [...prev, t]));
  }

  function submit() {
    setError(null);
    if (missingRating) {
      setError(t.feedback.errRating);
      return;
    }
    if (missingProblem) {
      setError(t.feedback.errProblem);
      return;
    }
    setSubmitted(true);
  }

  if (submitted) {
    return (
      <AppShell title={t.feedback.title} role={role} activeLabel="Sessions">
        <div className="mx-auto max-w-xl">
          <SuccessState
            title={t.feedback.thanks}
            message={hadProblem ? t.feedback.successProblem : t.feedback.successPlain}
            primary={{
              label: t.feedback.backToSessions,
              onClick: () => navigate({ to: "/sessions" }),
            }}
            secondary={{
              label: t.feedback.bookAnother,
              onClick: () => navigate({ to: "/mentors" }),
            }}
          />
        </div>
      </AppShell>
    );
  }

  return (
    <AppShell title={t.feedback.title} role={role} activeLabel="Sessions">
      <div className="mx-auto max-w-2xl">
        <Button variant="ghost" size="sm" asChild className="mb-3">
          <Link to="/sessions">
            <ArrowLeft className="me-1 h-4 w-4 rtl:rotate-180" /> {t.feedback.backToSessions}
          </Link>
        </Button>

        {/* Preloaded session card */}
        <Card className="mb-4 border-border/70 p-5 shadow-soft">
          <div className="flex flex-wrap items-center gap-4">
            <Avatar className="h-12 w-12">
              <AvatarFallback className={`${session.color} font-bold text-primary-foreground`}>
                {session.initials}
              </AvatarFallback>
            </Avatar>
            <div className="min-w-0 flex-1">
              <p className="text-xs uppercase tracking-wide text-muted-foreground">
                {role === "mentor" ? t.feedback.sessionWithStudent : t.feedback.sessionWithProvider}
              </p>
              <p className="truncate font-display text-lg font-bold">{session.partner}</p>
              <p className="truncate text-sm text-muted-foreground">{session.topic}</p>
            </div>
            <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
              <Badge variant="secondary" className="gap-1">
                {session.type === "zoom" ? (
                  <Video className="h-3.5 w-3.5" />
                ) : (
                  <MessageSquare className="h-3.5 w-3.5" />
                )}
                {session.type === "zoom" ? t.feedback.videoCall : t.feedback.chat}
              </Badge>
              <Badge variant="outline">{session.date}</Badge>
              <Badge variant="outline" className="gap-1">
                <Clock className="h-3.5 w-3.5" /> {session.time}
              </Badge>
            </div>
          </div>
        </Card>

        {/* Reminder if rating still empty */}
        {missingRating && (
          <Alert className="mb-4 border-chart-4/50 bg-chart-4/10">
            <Star className="h-4 w-4 text-chart-4" />
            <AlertTitle>{t.feedback.oneMoreStep}</AlertTitle>
            <AlertDescription>
              {fill(t.feedback.reminder, {
                duration: session.duration.toLowerCase(),
                partner: partnerLabel,
              })}
            </AlertDescription>
          </Alert>
        )}

        <Card className="border-border/70 p-6 shadow-soft">
          <h1 className="font-display text-2xl font-extrabold">{roleCopy.heading}</h1>
          <p className="mt-1 text-sm text-muted-foreground">{roleCopy.subheading}</p>

          <div className="mt-6">
            <Label className="text-sm font-semibold">{t.feedback.overallRating}</Label>
            <div className="mt-2">
              <Stars value={rating} onChange={setRating} />
            </div>
          </div>

          <div className="mt-6">
            <Label className="text-sm font-semibold">{t.feedback.whatWentWell}</Label>
            <div className="mt-2 flex flex-wrap gap-2">
              {PROMPT_TAGS.map((tag, i) => {
                const on = tags.includes(tag);
                return (
                  <button
                    key={tag}
                    type="button"
                    onClick={() => toggleTag(tag)}
                    className={`rounded-full border px-3 py-1.5 text-sm transition-colors ${
                      on
                        ? "border-primary bg-primary/10 text-primary"
                        : "border-border text-muted-foreground hover:bg-secondary/40"
                    }`}
                  >
                    {t.feedback.tags[i]}
                  </button>
                );
              })}
            </div>
          </div>

          <div className="mt-6">
            <Label htmlFor="comment" className="text-sm font-semibold">
              {t.feedback.publicComment}{" "}
              <span className="text-muted-foreground">
                {fill(t.feedback.sharedWith, { partner: partnerLabel })}
              </span>
            </Label>
            <Textarea
              id="comment"
              rows={4}
              placeholder={
                role === "mentor" ? t.feedback.mentorPlaceholder : t.feedback.studentPlaceholder
              }
              value={comment}
              onChange={(e) => setComment(e.target.value)}
              className="mt-2"
            />
          </div>

          <div className="mt-6 flex items-center justify-between rounded-xl border border-border/70 p-4">
            <div>
              <p className="text-sm font-semibold">
                {role === "mentor" ? t.feedback.acceptFuture : t.feedback.recommendProvider}
              </p>
              <p className="text-xs text-muted-foreground">{t.feedback.helpsMatches}</p>
            </div>
            <div className="flex items-center gap-2">
              <span className="text-xs text-muted-foreground">
                {recommend ? t.feedback.yes : t.feedback.no}
              </span>
              <Switch checked={recommend} onCheckedChange={setRecommend} />
            </div>
          </div>

          {/* Private issue field routed to admin */}
          <div className="mt-6 rounded-xl border border-destructive/30 bg-destructive/5 p-4">
            <div className="flex items-start justify-between gap-3">
              <div className="flex items-start gap-3">
                <ShieldAlert className="mt-0.5 h-5 w-5 text-destructive" />
                <div>
                  <p className="text-sm font-semibold">{t.feedback.hadProblem}</p>
                  <p className="text-xs text-muted-foreground">
                    {fill(t.feedback.adminOnly, { partner: partnerLabel })}
                  </p>
                </div>
              </div>
              <Switch checked={hadProblem} onCheckedChange={setHadProblem} />
            </div>
            {hadProblem && (
              <Textarea
                rows={4}
                placeholder={t.feedback.problemPlaceholder}
                value={problemDetail}
                onChange={(e) => setProblemDetail(e.target.value)}
                className="mt-3 bg-background"
              />
            )}
          </div>

          {error && (
            <Alert variant="destructive" className="mt-5">
              <AlertDescription>{error}</AlertDescription>
            </Alert>
          )}

          <div className="mt-6 flex items-center justify-between gap-3">
            <p className="text-xs text-muted-foreground">{t.feedback.reminderNote}</p>
            <div className="flex gap-2">
              <Button variant="outline" asChild>
                <Link to="/sessions">{t.feedback.doItLater}</Link>
              </Button>
              <Button variant="brand" onClick={submit} disabled={missingRating}>
                <Send className="h-4 w-4" /> {t.feedback.submit}
              </Button>
            </div>
          </div>
        </Card>
      </div>
    </AppShell>
  );
}
