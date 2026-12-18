import { useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { AppShell } from "@/components/app/AppShell";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { ErrorState } from "@/components/app/StateViews";
import { apiRequest, errorMessage } from "@/lib/api";
import { f } from "@/lib/i18n/n7";
import { useAdminPlansText } from "@/lib/i18n/admin-plans";

export const Route = createFileRoute("/admin/plans")({
  head: () => ({ meta: [{ title: "Plans — Admin — Talimi" }] }),
  component: AdminPlans,
});

type Tr = { name?: string | null; description?: string | null };
type Plan = {
  id: number;
  code: string;
  name: string;
  description: string | null;
  status: "draft" | "active" | "archived";
  highlights: string[];
  translations: Record<string, Tr>;
  prices: Record<string, { month?: number | null; year?: number | null }>;
  trial_days: number;
  trial_requires_card: boolean;
  annual_discount_percent: number;
  verified_student_discount_percent: number;
  community_access: boolean;
  audience?: "student" | "provider";
  featured: boolean;
  sort_order: number;
  features: Record<string, number | null>;
  subscribers: number;
};

const CURRENCIES = ["USD", "ILS"] as const;
const LIMITS = [
  "uploads_per_week",
  "uploads_per_month",
  "max_lecture_minutes",
  "document_ai_per_month",
  "ai_requests_per_month",
] as const;

function AdminPlans() {
  const t = useAdminPlansText();
  const qc = useQueryClient();
  const q = useQuery({
    queryKey: ["admin-plans"],
    queryFn: () => apiRequest<Plan[]>("/admin/plans"),
  });
  const [open, setOpen] = useState<number | null>(null);
  const [code, setCode] = useState("");
  const [name, setName] = useState("");
  const refresh = () => qc.invalidateQueries({ queryKey: ["admin-plans"] });
  const create = useMutation({
    mutationFn: () => apiRequest<Plan>("/admin/plans", { method: "POST", body: { code, name } }),
    onSuccess: (p) => {
      setCode("");
      setName("");
      setOpen(p.id);
      void refresh();
    },
    onError: (e) => toast.error(errorMessage(e, t.failed)),
  });
  return (
    <AppShell title={t.title} role="admin" activeLabel="Plans">
      <div className="mx-auto max-w-4xl space-y-4 p-4" data-testid="admin-plans">
        <div>
          <h1 className="text-2xl font-bold">{t.title}</h1>
          <p className="text-sm text-muted-foreground">{t.intro}</p>
        </div>
        <Card className="flex flex-wrap items-end gap-3 p-4">
          <div>
            <Label htmlFor="np-code">{t.code}</Label>
            <Input
              id="np-code"
              value={code}
              onChange={(e) => setCode(e.target.value.toLowerCase())}
            />
          </div>
          <div>
            <Label htmlFor="np-name">{t.name}</Label>
            <Input id="np-name" value={name} onChange={(e) => setName(e.target.value)} />
          </div>
          <Button disabled={!code || !name || create.isPending} onClick={() => create.mutate()}>
            {t.newPlan}: {t.create}
          </Button>
        </Card>
        {q.isLoading ? (
          <Loader2 className="mx-auto h-6 w-6 animate-spin" />
        ) : q.isError ? (
          <ErrorState message={t.loadFailed} />
        ) : (
          (q.data ?? []).map((p) => (
            <PlanCard
              key={p.id}
              p={p}
              open={open === p.id}
              onToggle={() => setOpen(open === p.id ? null : p.id)}
              onChanged={refresh}
            />
          ))
        )}
      </div>
    </AppShell>
  );
}

const money = (minor?: number | null) => (minor == null ? "" : String(minor / 100));
const toMinor = (v: string) => (v.trim() === "" ? null : Math.round(Number(v) * 100));

function PlanCard({
  p,
  open,
  onToggle,
  onChanged,
}: {
  p: Plan;
  open: boolean;
  onToggle: () => void;
  onChanged: () => void;
}) {
  const t = useAdminPlansText();
  const [d, setD] = useState<Plan>(p);
  const set = <K extends keyof Plan>(k: K, v: Plan[K]) => setD((x) => ({ ...x, [k]: v }));
  const save = useMutation({
    mutationFn: () =>
      apiRequest(`/admin/plans/${p.id}`, {
        method: "PUT",
        body: {
          name: d.name,
          description: d.description,
          highlights: d.highlights,
          translations: d.translations,
          prices: Object.fromEntries(
            Object.entries(d.prices).filter(([, v]) => v.month != null || v.year != null),
          ),
          trial_days: d.trial_days,
          trial_requires_card: d.trial_requires_card,
          annual_discount_percent: d.annual_discount_percent,
          verified_student_discount_percent: d.verified_student_discount_percent,
          community_access: d.community_access,
          audience: d.audience ?? "student",
          featured: d.featured,
          sort_order: d.sort_order,
          features: Object.fromEntries(LIMITS.map((k) => [k, d.features[k] ?? null])),
        },
      }),
    onSuccess: () => {
      toast.success(t.saved);
      onChanged();
    },
    onError: (e) => toast.error(errorMessage(e, t.failed)),
  });
  const status = useMutation({
    mutationFn: (s: string) =>
      apiRequest(`/admin/plans/${p.id}/status`, { method: "POST", body: { status: s } }),
    onSuccess: () => {
      toast.success(t.statusChanged);
      onChanged();
    },
    onError: (e) => toast.error(errorMessage(e, t.failed)),
  });
  const dup = useMutation({
    mutationFn: () => apiRequest(`/admin/plans/${p.id}/duplicate`, { method: "POST" }),
    onSuccess: () => {
      toast.success(t.duplicated);
      onChanged();
    },
    onError: (e) => toast.error(errorMessage(e, t.failed)),
  });
  const tr = (lang: "ar" | "he", k: keyof Tr, v: string) =>
    set("translations", { ...d.translations, [lang]: { ...(d.translations[lang] ?? {}), [k]: v } });
  const locked = p.code === "free";

  return (
    <Card className="space-y-3 p-4" data-testid={`plan-${p.code}`}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <span className="font-semibold">{p.name}</span>{" "}
          <span className="text-xs text-muted-foreground">({p.code})</span>
          <span className="ms-2 rounded bg-muted px-2 py-0.5 text-xs">{t.status[p.status]}</span>
          <span className="ms-2 text-xs text-muted-foreground">
            {f(t.subscribers, { n: p.subscribers })}
          </span>
        </div>
        <div className="flex flex-wrap gap-2">
          <Button size="sm" variant="outline" onClick={onToggle}>
            {open ? t.close : t.edit}
          </Button>
          <Button size="sm" variant="outline" onClick={() => dup.mutate()}>
            {t.duplicate}
          </Button>
          {p.status !== "active" && (
            <Button size="sm" onClick={() => status.mutate("active")}>
              {t.activate}
            </Button>
          )}
          {p.status === "active" && !locked && (
            <Button size="sm" variant="outline" onClick={() => status.mutate("draft")}>
              {t.disable}
            </Button>
          )}
          {p.status !== "archived" && !locked && (
            <Button size="sm" variant="ghost" onClick={() => status.mutate("archived")}>
              {t.archive}
            </Button>
          )}
        </div>
      </div>
      {locked && <p className="text-xs text-muted-foreground">{t.freeLocked}</p>}
      {open && (
        <div className="space-y-4 border-t pt-3">
          <div className="grid gap-3 sm:grid-cols-2">
            <div>
              <Label>
                {t.name} ({t.en})
              </Label>
              <Input value={d.name} onChange={(e) => set("name", e.target.value)} />
            </div>
            <div>
              <Label>
                {t.description} ({t.en})
              </Label>
              <Input
                value={d.description ?? ""}
                onChange={(e) => set("description", e.target.value)}
              />
            </div>
          </div>
          <fieldset className="space-y-2">
            <legend className="text-sm font-medium">{t.names}</legend>
            {(["ar", "he"] as const).map((l) => (
              <div key={l} className="grid gap-3 sm:grid-cols-2">
                <Input
                  aria-label={`${t.name} ${t[l]}`}
                  placeholder={`${t.name} (${t[l]})`}
                  dir="auto"
                  value={d.translations[l]?.name ?? ""}
                  onChange={(e) => tr(l, "name", e.target.value)}
                />
                <Input
                  aria-label={`${t.description} ${t[l]}`}
                  placeholder={`${t.description} (${t[l]})`}
                  dir="auto"
                  value={d.translations[l]?.description ?? ""}
                  onChange={(e) => tr(l, "description", e.target.value)}
                />
              </div>
            ))}
          </fieldset>
          <div>
            <Label>{t.highlights}</Label>
            <textarea
              className="w-full rounded border bg-background p-2 text-sm"
              rows={4}
              value={d.highlights.join("\n")}
              onChange={(e) =>
                set(
                  "highlights",
                  e.target.value
                    .split("\n")
                    .map((x) => x.trim())
                    .filter(Boolean),
                )
              }
            />
          </div>
          <fieldset>
            <legend className="text-sm font-medium">{t.prices}</legend>
            <p className="mb-2 text-xs text-muted-foreground">{t.pricesHelp}</p>
            <div className="grid gap-3 sm:grid-cols-2">
              {CURRENCIES.map((c) => (
                <div key={c} className="flex items-end gap-2">
                  <span className="pb-2 text-sm font-medium">{c}</span>
                  <div>
                    <Label htmlFor={`pm-${p.id}-${c}`}>{t.month}</Label>
                    <Input
                      id={`pm-${p.id}-${c}`}
                      type="number"
                      min="0"
                      step="0.01"
                      value={money(d.prices[c]?.month)}
                      onChange={(e) =>
                        set("prices", {
                          ...d.prices,
                          [c]: { ...d.prices[c], month: toMinor(e.target.value) },
                        })
                      }
                    />
                  </div>
                  <div>
                    <Label htmlFor={`py-${p.id}-${c}`}>{t.year}</Label>
                    <Input
                      id={`py-${p.id}-${c}`}
                      type="number"
                      min="0"
                      step="0.01"
                      value={money(d.prices[c]?.year)}
                      onChange={(e) =>
                        set("prices", {
                          ...d.prices,
                          [c]: { ...d.prices[c], year: toMinor(e.target.value) },
                        })
                      }
                    />
                  </div>
                </div>
              ))}
            </div>
          </fieldset>
          <div className="grid gap-3 sm:grid-cols-3">
            <div>
              <Label>{t.trial}</Label>
              <Input
                type="number"
                min="0"
                max="90"
                value={d.trial_days}
                onChange={(e) => set("trial_days", Number(e.target.value))}
              />
            </div>
            <div>
              <Label>{t.annual}</Label>
              <Input
                type="number"
                min="0"
                max="90"
                step="0.5"
                value={d.annual_discount_percent}
                onChange={(e) => set("annual_discount_percent", Number(e.target.value))}
              />
            </div>
            <div>
              <Label>{t.student}</Label>
              <Input
                type="number"
                min="0"
                max="90"
                step="0.5"
                value={d.verified_student_discount_percent}
                onChange={(e) => set("verified_student_discount_percent", Number(e.target.value))}
              />
            </div>
          </div>
          <div className="flex flex-wrap gap-4 text-sm">
            <label className="flex items-center gap-2">
              <input
                type="checkbox"
                checked={d.trial_requires_card}
                onChange={(e) => set("trial_requires_card", e.target.checked)}
              />
              {t.trialCard}
            </label>
            <label className="flex items-center gap-2">
              <input
                type="checkbox"
                checked={d.community_access}
                onChange={(e) => set("community_access", e.target.checked)}
              />
              {t.community}
            </label>
            <label className="flex items-center gap-2" data-testid="plan-audience">
              <input
                type="checkbox"
                checked={d.audience === "provider"}
                onChange={(e) => set("audience", e.target.checked ? "provider" : "student")}
              />
              {t.audience}
            </label>
            <label className="flex items-center gap-2">
              <input
                type="checkbox"
                checked={d.featured}
                onChange={(e) => set("featured", e.target.checked)}
              />
              {t.featured}
            </label>
            <label className="flex items-center gap-2">
              {t.order}
              <Input
                className="w-20"
                type="number"
                min="0"
                value={d.sort_order}
                onChange={(e) => set("sort_order", Number(e.target.value))}
              />
            </label>
          </div>
          <fieldset>
            <legend className="text-sm font-medium">{t.limits}</legend>
            <div className="mt-2 grid gap-3 sm:grid-cols-3">
              {LIMITS.map((k) => (
                <div key={k}>
                  <Label htmlFor={`lim-${p.id}-${k}`}>
                    {
                      {
                        uploads_per_week: t.perWeek,
                        uploads_per_month: t.perMonth,
                        max_lecture_minutes: t.minutes,
                        document_ai_per_month: t.docAi,
                        ai_requests_per_month: t.aiReq,
                      }[k]
                    }
                  </Label>
                  <Input
                    id={`lim-${p.id}-${k}`}
                    type="number"
                    min="-1"
                    value={d.features[k] ?? ""}
                    onChange={(e) =>
                      set("features", {
                        ...d.features,
                        [k]: e.target.value === "" ? null : Number(e.target.value),
                      })
                    }
                  />
                </div>
              ))}
            </div>
          </fieldset>
          <Button disabled={save.isPending} onClick={() => save.mutate()}>
            {save.isPending && <Loader2 className="me-1 h-3 w-3 animate-spin" />}
            {t.save}
          </Button>
        </div>
      )}
    </Card>
  );
}
