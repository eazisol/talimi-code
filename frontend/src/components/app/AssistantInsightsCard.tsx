import { useEffect, useState } from "react";
import { languageName } from "@/lib/language-names";
import { Link } from "@tanstack/react-router";
import { Loader2, Sparkles } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { toast } from "sonner";
import { errorMessage } from "@/lib/api";
import { useSensitivePrefsText } from "@/lib/i18n/sensitive-prefs";
import { insightsApi, recommendationPrefsApi, type InsightsDto } from "@/lib/sessions-api";
import { fill, useAppT } from "@/lib/i18n-app";

/**
 * Proactive study assistant: objective workload, a deterministic study plan, consent-gated break tips and real marketplace
 * providers. Uses only the student's own data; nothing is sent to providers; no diagnosis.
 */
export function AssistantInsightsCard() {
  const { t, lang } = useAppT();
  const a = t.assistantInsights;
  const [data, setData] = useState<InsightsDto | null>(null);
  const [loading, setLoading] = useState(true);
  const [expertise, setExpertise] = useState("");
  const [language, setLanguage] = useState("");
  const [searched, setSearched] = useState(false);
  const [maxPrice, setMaxPrice] = useState("");
  const [availableOnly, setAvailableOnly] = useState(false);
  const [optOut, setOptOut] = useState(false);
  const [reminderFreq, setReminderFreq] = useState("");
  const [recoFreq, setRecoFreq] = useState("");
  const [savingPrefs, setSavingPrefs] = useState(false);
  const sp = useSensitivePrefsText();
  const [genderPref, setGenderPref] = useState("");
  const [sensitiveOn, setSensitiveOn] = useState(false);

  const load = async (params: { expertise?: string; language?: string } = {}) => {
    try {
      setData(await insightsApi.get(params));
    } catch {
      setData(null);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    void load();
    recommendationPrefsApi
      .get()
      .then((prefs) => {
        setExpertise(prefs.expertise ?? "");
        setLanguage(prefs.language ?? "");
        setMaxPrice(prefs.max_price !== null ? String(prefs.max_price) : "");
        setAvailableOnly(prefs.available_only);
        setOptOut(!prefs.enabled);
        setReminderFreq(prefs.reminder_frequency ?? "");
        setRecoFreq(prefs.recommendation_frequency ?? "");
        setGenderPref(prefs.gender_preference ?? "");
        setSensitiveOn(prefs.sensitive_filters_enabled);
      })
      .catch(() => undefined);
  }, []);

  const savePrefs = async () => {
    setSavingPrefs(true);
    try {
      await recommendationPrefsApi.save({
        enabled: !optOut,
        expertise: expertise.trim() || null,
        language: language.trim() || null,
        available_only: availableOnly,
        max_price: maxPrice.trim() === "" ? null : Number(maxPrice),
        reminder_frequency: reminderFreq || null,
        recommendation_frequency: recoFreq || null,
        ...(sensitiveOn ? { gender_preference: genderPref || null } : {}),
      });
      toast.success(a.prefsSaved);
      setSearched(true);
      await load();
    } catch (cause) {
      toast.error(errorMessage(cause, a.prefsFailed));
    } finally {
      setSavingPrefs(false);
    }
  };

  const erasePrefs = async () => {
    try {
      await recommendationPrefsApi.erase();
      setExpertise("");
      setLanguage("");
      setMaxPrice("");
      setAvailableOnly(false);
      setOptOut(false);
      setReminderFreq("");
      setRecoFreq("");
      toast.success(a.prefsSaved);
      await load();
    } catch (cause) {
      toast.error(errorMessage(cause, a.prefsFailed));
    }
  };

  const has = (type: string) => data?.suggestions.some((s) => s.type === type) ?? false;
  const respond = (type: string, action: "accepted" | "dismissed") => {
    void insightsApi.feedback(type, action).catch(() => undefined);
    if (action === "dismissed")
      setData((d) => (d ? { ...d, suggestions: d.suggestions.filter((s) => s.type !== type) } : d));
  };

  return (
    <Card className="space-y-3 p-5" data-testid="assistant-insights">
      <div className="flex items-center gap-2 font-semibold">
        <Sparkles className="h-4 w-4" /> {a.title}
      </div>
      {loading ? (
        <Loader2 className="h-4 w-4 animate-spin" />
      ) : !data ? null : data.consent_required ? (
        <p className="text-sm text-muted-foreground">{a.consent}</p>
      ) : (
        <>
          {data.workload && (
            <Badge variant={data.workload.busy_period ? "destructive" : "secondary"}>
              {data.workload.busy_period
                ? fill(a.busy, { n: String(data.workload.items_due_next_7_days) })
                : a.calm}
            </Badge>
          )}
          {data.study_plan.length === 0 ? (
            <p className="text-sm text-muted-foreground">{a.noData}</p>
          ) : (
            <div>
              <p className="mb-1 text-sm font-medium">{a.planTitle}</p>
              <ul className="space-y-1 text-sm">
                {data.study_plan.slice(0, 5).map((p) => (
                  <li key={`${p.kind}-${p.id}`} className="flex justify-between gap-2">
                    <span>{p.title}</span>
                    <span className="text-muted-foreground">
                      {fill(a.perDay, { m: String(p.suggested_minutes_per_day) })}
                    </span>
                  </li>
                ))}
              </ul>
              {has("study_plan") && (
                <div className="mt-2 flex gap-2">
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={() => respond("study_plan", "accepted")}
                  >
                    {a.helpful}
                  </Button>
                  <Button
                    size="sm"
                    variant="ghost"
                    onClick={() => respond("study_plan", "dismissed")}
                  >
                    {a.notNow}
                  </Button>
                </div>
              )}
            </div>
          )}
          {(data.time_management ?? []).length > 0 && (
            <div className="text-sm">
              <p className="mb-1 font-medium">{a.tmTitle}</p>
              <ul className="list-disc space-y-1 ps-5 text-muted-foreground">
                {data.time_management!.map((tip) => (
                  <li key={tip.key}>
                    {tip.key === "start_with" &&
                      fill(a.tmStartWith, {
                        title: String(tip.data.title),
                        n: String(tip.data.days_left),
                      })}
                    {tip.key === "daily_total" && fill(a.tmDaily, { m: String(tip.data.minutes) })}
                    {tip.key === "overload" && a.tmOverload}
                    {tip.key === "block_sessions" && a.tmBlocks}
                  </li>
                ))}
              </ul>
            </div>
          )}
          {has("break") && (
            <div className="rounded-md bg-muted p-3 text-sm">
              <p>{a.breakText}</p>
              <div className="mt-2 flex gap-2">
                <Button size="sm" variant="outline" onClick={() => respond("break", "accepted")}>
                  {a.helpful}
                </Button>
                <Button size="sm" variant="ghost" onClick={() => respond("break", "dismissed")}>
                  {a.notNow}
                </Button>
              </div>
            </div>
          )}
          {has("wellbeing_tips") && (
            <div className="rounded-md bg-muted p-3 text-sm">
              <p>{a.tipsText}</p>
              <div className="mt-2 flex gap-2">
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => respond("wellbeing_tips", "accepted")}
                >
                  {a.helpful}
                </Button>
                <Button
                  size="sm"
                  variant="ghost"
                  onClick={() => respond("wellbeing_tips", "dismissed")}
                >
                  {a.notNow}
                </Button>
              </div>
            </div>
          )}
          <div className="space-y-2 border-t pt-3">
            <p className="text-sm font-medium">{a.findPros}</p>
            <div className="flex flex-wrap gap-2">
              <Input
                className="w-56"
                aria-label={a.expertise}
                placeholder={a.expertise}
                value={expertise}
                onChange={(e) => setExpertise(e.target.value)}
              />
              <Input
                className="w-40"
                aria-label={a.language}
                placeholder={a.language}
                value={language}
                onChange={(e) => setLanguage(e.target.value)}
              />
              <Input
                className="w-40"
                type="number"
                min={0}
                aria-label={a.maxPrice}
                placeholder={a.maxPrice}
                value={maxPrice}
                onChange={(e) => setMaxPrice(e.target.value)}
              />
            </div>
            <label className="flex items-center gap-2 text-sm">
              <input
                type="checkbox"
                checked={availableOnly}
                onChange={(e) => setAvailableOnly(e.target.checked)}
              />
              {a.availableOnly}
            </label>
            <label className="flex items-center gap-2 text-sm">
              <input
                type="checkbox"
                checked={optOut}
                onChange={(e) => setOptOut(e.target.checked)}
              />
              {a.optOut}
            </label>
            {(
              [
                [a.reminderFreq, reminderFreq, setReminderFreq, "reminder-frequency"],
                [a.recommendationFreq, recoFreq, setRecoFreq, "recommendation-frequency"],
              ] as const
            ).map(([label, value, setValue, id]) => (
              <label key={id} className="block text-sm">
                <span className="mb-1 block text-muted-foreground">{label}</span>
                <select
                  className="w-full max-w-xs rounded-md border bg-background p-2 text-sm"
                  value={value}
                  data-testid={id}
                  onChange={(e) => setValue(e.target.value)}
                >
                  <option value="">{a.freqDefault}</option>
                  <option value="off">{a.freqOff}</option>
                  <option value="daily">{a.freqDaily}</option>
                  <option value="weekly">{a.freqWeekly}</option>
                  <option value="monthly">{a.freqMonthly}</option>
                </select>
              </label>
            ))}
            <p className="text-xs text-muted-foreground">{a.freqHelp}</p>
            {sensitiveOn && (
              <label className="block text-sm" data-testid="gender-preference-field">
                <span className="mb-1 block font-medium">{sp.studentTitle}</span>
                <span className="mb-1 block text-xs text-muted-foreground">{sp.studentHelp}</span>
                <select
                  className="w-full max-w-xs rounded-md border bg-background p-2 text-sm"
                  value={genderPref}
                  data-testid="gender-preference"
                  onChange={(e) => setGenderPref(e.target.value)}
                >
                  <option value="">{sp.studentAny}</option>
                  <option value="female">{sp.female}</option>
                  <option value="male">{sp.male}</option>
                </select>
              </label>
            )}
            <div className="flex flex-wrap gap-2">
              <Button
                size="sm"
                variant="outline"
                disabled={savingPrefs}
                onClick={() => void savePrefs()}
              >
                {savingPrefs ? <Loader2 className="h-4 w-4 animate-spin" /> : null} {a.savePrefs}
              </Button>
              <Button size="sm" variant="ghost" onClick={() => void erasePrefs()}>
                {a.erasePrefs}
              </Button>
            </div>
            <p className="text-xs text-muted-foreground">{a.prefsNote}</p>
            {data?.recommendations_opted_out && (
              <p className="text-sm text-muted-foreground">{a.optedOutNote}</p>
            )}
            {searched && data.providers.length === 0 && (
              <p className="text-sm text-muted-foreground">{a.noProviders}</p>
            )}
            {data.providers.map((p) => (
              <div
                key={p.slug}
                className="flex flex-wrap items-center justify-between gap-2 rounded-md border p-3 text-sm"
              >
                <div>
                  <p className="font-medium">{p.name}</p>
                  <p className="text-muted-foreground">
                    {p.profession} · {p.languages.map((l) => languageName(l, lang)).join(", ")} · ★{" "}
                    {p.rating_avg.toFixed(1)} ({p.rating_count} {a.reviews})
                  </p>
                </div>
                <Button
                  asChild
                  size="sm"
                  variant="hero"
                  onClick={() => respond("provider", "accepted")}
                >
                  <Link to="/mentors/$id" params={{ id: p.slug }}>
                    {a.book}
                  </Link>
                </Button>
              </div>
            ))}
          </div>
          <p className="text-xs text-muted-foreground">{a.disclaimer}</p>
        </>
      )}
    </Card>
  );
}
