import { useEffect, useRef, useState } from "react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { toast } from "sonner";
import { Loader2, Brain, CheckCircle2, RefreshCw } from "lucide-react";
import { studyApi, type DueCardDto, type StudyStatsDto } from "@/lib/sessions-api";
import { fill, useAppT, type AppDict, errorMessage } from "@/lib/i18n-app";

const GRADES = (
  t: AppDict,
): { grade: 0 | 3 | 4 | 5; label: string; hint: string; className: string }[] => [
  {
    grade: 0,
    label: t.reviewSession.again,
    hint: t.reviewSession.againHint,
    className: "border-destructive/50 text-destructive",
  },
  {
    grade: 3,
    label: t.reviewSession.hard,
    hint: t.reviewSession.hardHint,
    className: "border-chart-4/60 text-chart-4",
  },
  {
    grade: 4,
    label: t.reviewSession.good,
    hint: t.reviewSession.goodHint,
    className: "border-chart-1/60 text-chart-1",
  },
  {
    grade: 5,
    label: t.reviewSession.easy,
    hint: t.reviewSession.easyHint,
    className: "border-success/60 text-success",
  },
];

export function ReviewSession({ deckId }: { deckId?: string | number }) {
  const { t } = useAppT();
  const [cards, setCards] = useState<DueCardDto[]>([]);
  const [stats, setStats] = useState<StudyStatsDto | null>(null);
  const [index, setIndex] = useState(0);
  const [flipped, setFlipped] = useState(false);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");

  // Only the latest load may apply its result. Overlapping loads (a re-run of the effect, or React
  // StrictMode's double effect in development) must not reset a card the user already flipped.
  const loadSeq = useRef(0);

  async function load() {
    const seq = ++loadSeq.current;
    setLoading(true);
    setError("");
    try {
      const [due, statData] = await Promise.all([
        studyApi.due({ deckId, limit: 30 }),
        studyApi.stats().catch(() => null),
      ]);
      if (seq !== loadSeq.current) return;
      setCards(due);
      setStats(statData);
      setIndex(0);
      setFlipped(false);
    } catch (cause) {
      if (seq === loadSeq.current) setError(errorMessage(cause, t.reviewSession.loadFailed));
    } finally {
      if (seq === loadSeq.current) setLoading(false);
    }
  }

  useEffect(() => {
    void load(); /* eslint-disable-next-line react-hooks/exhaustive-deps */
  }, [deckId]);

  const card = cards[index];

  async function grade(value: 0 | 3 | 4 | 5) {
    if (!card) return;
    setSaving(true);
    try {
      await studyApi.review(card.id, value);
      setStats((prev) =>
        prev
          ? { ...prev, due: Math.max(0, prev.due - 1), reviewed_today: prev.reviewed_today + 1 }
          : prev,
      );
      setFlipped(false);
      setIndex((i) => i + 1);
    } catch (cause) {
      toast.error(errorMessage(cause, t.reviewSession.saveFailed));
    } finally {
      setSaving(false);
    }
  }

  if (loading)
    return (
      <div className="grid place-items-center py-16 text-muted-foreground">
        <Loader2 className="h-6 w-6 animate-spin" />
      </div>
    );
  if (error)
    return <Card className="border-destructive/40 p-6 text-sm text-destructive">{error}</Card>;

  return (
    <div className="mx-auto max-w-xl">
      {stats && (
        <div className="mb-5 grid grid-cols-4 gap-2 text-center text-xs">
          {[
            { label: t.reviewSession.due, value: stats.due },
            { label: t.reviewSession.learning, value: stats.learning },
            { label: t.reviewSession.mastered, value: stats.mastered },
            { label: t.reviewSession.today, value: stats.reviewed_today },
          ].map((s) => (
            <Card key={s.label} className="p-3">
              <p className="text-lg font-extrabold">{s.value}</p>
              <p className="text-muted-foreground">{s.label}</p>
            </Card>
          ))}
        </div>
      )}

      {card ? (
        <>
          <button
            onClick={() => setFlipped((v) => !v)}
            className="grid min-h-64 w-full place-items-center rounded-lg border border-border bg-card p-8 text-center shadow-card"
          >
            <div>
              <Badge variant="secondary">
                {flipped ? t.reviewSession.answer : t.reviewSession.question}
              </Badge>
              <p className="mt-4 text-xl font-bold">{flipped ? card.back : card.front}</p>
              <p className="mt-4 text-xs text-muted-foreground">{t.reviewSession.tapToFlip}</p>
            </div>
          </button>
          <p className="mt-3 text-center text-xs text-muted-foreground">
            {fill(t.reviewSession.progress, {
              index: index + 1,
              total: cards.length,
              reps: card.repetitions,
              days: card.interval_days,
            })}
          </p>
          <div className="mt-5 grid grid-cols-4 gap-2">
            {GRADES(t).map((g) => (
              <Button
                key={g.grade}
                variant="outline"
                className={`h-auto flex-col py-3 ${g.className}`}
                disabled={!flipped || saving}
                onClick={() => void grade(g.grade)}
              >
                <span className="font-semibold">{g.label}</span>
                <span className="text-[11px] opacity-70">{g.hint}</span>
              </Button>
            ))}
          </div>
          {!flipped && (
            <p className="mt-2 text-center text-xs text-muted-foreground">
              {t.reviewSession.flipHint}
            </p>
          )}
        </>
      ) : (
        <Card className="border-dashed p-10 text-center">
          <CheckCircle2 className="mx-auto mb-3 h-8 w-8 text-success" />
          <h3 className="font-display text-lg font-bold">{t.reviewSession.allCaughtUp}</h3>
          <p className="mt-1 text-sm text-muted-foreground">
            {cards.length ? t.reviewSession.finishedAll : t.reviewSession.noneDue}
          </p>
          <Button variant="soft" size="sm" className="mt-4" onClick={() => void load()}>
            <RefreshCw className="h-4 w-4" /> {t.reviewSession.refreshQueue}
          </Button>
        </Card>
      )}

      <p className="mt-6 flex items-center justify-center gap-1.5 text-xs text-muted-foreground">
        <Brain className="h-3.5 w-3.5" /> {t.reviewSession.spacedNote}
      </p>
    </div>
  );
}
