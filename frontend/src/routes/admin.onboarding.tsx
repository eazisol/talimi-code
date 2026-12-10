import { useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { ArrowDown, ArrowUp, Loader2, Trash2 } from "lucide-react";
import { AppShell } from "@/components/app/AppShell";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { ErrorState } from "@/components/app/StateViews";
import { CustomQuestions, type CustomAnswers } from "@/components/onboarding/CustomQuestions";
import { apiRequest, errorMessage } from "@/lib/api";
import { useI18n } from "@/lib/i18n";
import { useAdminOnboardingText } from "@/lib/i18n/admin-onboarding";

export const Route = createFileRoute("/admin/onboarding")({
  head: () => ({ meta: [{ title: "Registration forms — Admin — Talimi" }] }),
  component: AdminOnboarding,
});

type Field = {
  id: number;
  audience: "student" | "provider";
  key: string;
  type: string;
  core: boolean;
  locked: boolean;
  labels: Record<string, string>;
  required: boolean;
  enabled: boolean;
};
type Profession = {
  id: number;
  key: string;
  name_en: string;
  name_ar: string | null;
  name_he: string | null;
  enabled: boolean;
  regulated: boolean;
};

function AdminOnboarding() {
  const t = useAdminOnboardingText();
  const [tab, setTab] = useState<"student" | "provider" | "professions">("student");
  return (
    <AppShell title={t.title} role="admin" activeLabel="Registration forms">
      <div className="mx-auto max-w-4xl space-y-4 p-4" data-testid="admin-onboarding">
        <div>
          <h1 className="text-2xl font-bold">{t.title}</h1>
          <p className="text-sm text-muted-foreground">{t.intro}</p>
        </div>
        <div className="flex gap-2" role="tablist">
          {(["student", "provider", "professions"] as const).map((k) => (
            <Button
              key={k}
              size="sm"
              role="tab"
              aria-selected={tab === k}
              variant={tab === k ? "default" : "outline"}
              onClick={() => setTab(k)}
            >
              {t[k]}
            </Button>
          ))}
        </div>
        {tab === "professions" ? <Professions /> : <Form audience={tab} />}
      </div>
    </AppShell>
  );
}

function Form({ audience }: { audience: "student" | "provider" }) {
  const t = useAdminOnboardingText();
  const { lang } = useI18n();
  const qc = useQueryClient();
  const key = ["admin-onboarding-fields", audience];
  const q = useQuery({
    queryKey: key,
    queryFn: () => apiRequest<Field[]>(`/admin/onboarding-fields?audience=${audience}`),
  });
  const refresh = () => {
    void qc.invalidateQueries({ queryKey: key });
    void qc.invalidateQueries({ queryKey: ["onboarding-fields", audience] });
  };
  const patch = useMutation({
    mutationFn: ({ id, body }: { id: number; body: Record<string, unknown> }) =>
      apiRequest(`/admin/onboarding-fields/${id}`, { method: "PUT", body }),
    onSuccess: () => {
      toast.success(t.saved);
      refresh();
    },
    onError: (e) => toast.error(errorMessage(e, t.failed)),
  });
  const del = useMutation({
    mutationFn: (id: number) => apiRequest(`/admin/onboarding-fields/${id}`, { method: "DELETE" }),
    onSuccess: refresh,
    onError: (e) => toast.error(errorMessage(e, t.failed)),
  });
  const reorder = useMutation({
    mutationFn: (ids: number[]) =>
      apiRequest("/admin/onboarding-fields/reorder", { method: "POST", body: { audience, ids } }),
    onSuccess: refresh,
  });
  const fields = q.data ?? [];
  const move = (i: number, d: number) => {
    const ids = fields.map((f) => f.id);
    const j = i + d;
    if (j < 0 || j >= ids.length) return;
    [ids[i], ids[j]] = [ids[j], ids[i]];
    reorder.mutate(ids);
  };
  const [preview, setPreview] = useState<CustomAnswers>({});

  return (
    <div className="space-y-3">
      {q.isLoading ? (
        <Loader2 className="h-5 w-5 animate-spin" />
      ) : q.isError ? (
        <ErrorState message={t.loadFailed} />
      ) : null}
      {fields.map((f, i) => (
        <Card
          key={f.id}
          className="flex flex-wrap items-center gap-3 p-3"
          data-testid={`field-${f.key}`}
        >
          <div className="min-w-0 flex-1">
            <p className="font-medium">{f.labels[lang] || f.labels.en}</p>
            <p className="text-xs text-muted-foreground">
              {f.core ? t.core : (t.types[f.type as keyof typeof t.types] ?? f.type)}
              {f.locked ? ` — ${t.essential}` : ""}
            </p>
          </div>
          <label className="flex items-center gap-1 text-sm">
            <input
              type="checkbox"
              disabled={f.locked}
              checked={f.locked ? true : f.required}
              onChange={(e) => patch.mutate({ id: f.id, body: { required: e.target.checked } })}
            />
            {t.required}
          </label>
          <label className="flex items-center gap-1 text-sm">
            <input
              type="checkbox"
              disabled={f.locked}
              checked={f.locked ? true : f.enabled}
              onChange={(e) => patch.mutate({ id: f.id, body: { enabled: e.target.checked } })}
            />
            {t.enabled}
          </label>
          <Button size="icon" variant="ghost" aria-label={t.up} onClick={() => move(i, -1)}>
            <ArrowUp className="h-4 w-4" />
          </Button>
          <Button size="icon" variant="ghost" aria-label={t.down} onClick={() => move(i, 1)}>
            <ArrowDown className="h-4 w-4" />
          </Button>
          {!f.core && (
            <Button
              size="icon"
              variant="ghost"
              aria-label={t.remove}
              onClick={() => window.confirm(t.removeConfirm) && del.mutate(f.id)}
            >
              <Trash2 className="h-4 w-4" />
            </Button>
          )}
        </Card>
      ))}
      <NewQuestion audience={audience} onAdded={refresh} />
      <Card className="space-y-2 p-4">
        <p className="text-sm font-medium">{t.preview}</p>
        <CustomQuestions audience={audience} value={preview} onChange={setPreview} />
      </Card>
    </div>
  );
}

function NewQuestion({
  audience,
  onAdded,
}: {
  audience: "student" | "provider";
  onAdded: () => void;
}) {
  const t = useAdminOnboardingText();
  const [type, setType] = useState("text");
  const [en, setEn] = useState("");
  const [ar, setAr] = useState("");
  const [he, setHe] = useState("");
  const [opts, setOpts] = useState("");
  const [required, setRequired] = useState(false);
  const withOptions = ["select", "radio", "multiselect"].includes(type);
  const add = useMutation({
    mutationFn: () =>
      apiRequest("/admin/onboarding-fields", {
        method: "POST",
        body: {
          audience,
          type,
          required,
          labels: { en, ar: ar || null, he: he || null },
          options: withOptions
            ? opts
                .split("\n")
                .map((l) => l.trim())
                .filter(Boolean)
                .map((l) => {
                  const [value, e, a, h] = l.split("|").map((x) => x.trim());
                  return { value, labels: { en: e || value, ar: a || null, he: h || null } };
                })
            : undefined,
        },
      }),
    onSuccess: () => {
      toast.success(t.saved);
      setEn("");
      setAr("");
      setHe("");
      setOpts("");
      onAdded();
    },
    onError: (e) => toast.error(errorMessage(e, t.failed)),
  });
  return (
    <Card className="space-y-3 p-4" data-testid="new-question">
      <p className="font-medium">{t.addQuestion}</p>
      <div className="grid gap-3 sm:grid-cols-2">
        <div>
          <Label htmlFor="nq-type">{t.type}</Label>
          <select
            id="nq-type"
            className="w-full rounded border bg-background p-2 text-sm"
            value={type}
            onChange={(e) => setType(e.target.value)}
          >
            {Object.entries(t.types).map(([k, l]) => (
              <option key={k} value={k}>
                {l}
              </option>
            ))}
          </select>
        </div>
        <label className="flex items-end gap-2 pb-2 text-sm">
          <input
            type="checkbox"
            checked={required}
            onChange={(e) => setRequired(e.target.checked)}
          />
          {t.required}
        </label>
        <div>
          <Label htmlFor="nq-en">{t.labelEn}</Label>
          <Input id="nq-en" value={en} onChange={(e) => setEn(e.target.value)} />
        </div>
        <div>
          <Label htmlFor="nq-ar">{t.labelAr}</Label>
          <Input id="nq-ar" dir="auto" value={ar} onChange={(e) => setAr(e.target.value)} />
        </div>
        <div>
          <Label htmlFor="nq-he">{t.labelHe}</Label>
          <Input id="nq-he" dir="auto" value={he} onChange={(e) => setHe(e.target.value)} />
        </div>
      </div>
      {withOptions && (
        <div>
          <Label htmlFor="nq-opts">{t.options}</Label>
          <textarea
            id="nq-opts"
            className="w-full rounded border bg-background p-2 text-sm"
            rows={4}
            value={opts}
            onChange={(e) => setOpts(e.target.value)}
          />
        </div>
      )}
      <Button size="sm" disabled={!en || add.isPending} onClick={() => add.mutate()}>
        {t.add}
      </Button>
    </Card>
  );
}

function Professions() {
  const t = useAdminOnboardingText();
  const qc = useQueryClient();
  const q = useQuery({
    queryKey: ["admin-professions"],
    queryFn: () => apiRequest<Profession[]>("/admin/professions"),
  });
  const refresh = () => qc.invalidateQueries({ queryKey: ["admin-professions"] });
  const patch = useMutation({
    mutationFn: ({ id, body }: { id: number; body: Record<string, unknown> }) =>
      apiRequest(`/admin/professions/${id}`, { method: "PUT", body }),
    onSuccess: () => {
      toast.success(t.saved);
      void refresh();
    },
    onError: (e) => toast.error(errorMessage(e, t.failed)),
  });
  const [name, setName] = useState("");
  const [nameAr, setNameAr] = useState("");
  const [nameHe, setNameHe] = useState("");
  const [regulated, setRegulated] = useState(false);
  const add = useMutation({
    mutationFn: () =>
      apiRequest("/admin/professions", {
        method: "POST",
        body: { name_en: name, name_ar: nameAr || null, name_he: nameHe || null, regulated },
      }),
    onSuccess: () => {
      setName("");
      setNameAr("");
      setNameHe("");
      void refresh();
    },
    onError: (e) => toast.error(errorMessage(e, t.failed)),
  });
  const toggle = (p: Profession, on: boolean) => {
    if (on && p.regulated && !window.confirm(t.confirmRegulated)) return;
    patch.mutate({
      id: p.id,
      body: {
        enabled: on,
        credential_verification_confirmed: on && p.regulated ? true : undefined,
      },
    });
  };
  return (
    <div className="space-y-3">
      <p className="text-sm text-muted-foreground">{t.profHelp}</p>
      {(q.data ?? []).map((p) => (
        <Card
          key={p.id}
          className="flex flex-wrap items-center gap-3 p-3"
          data-testid={`profession-${p.key}`}
        >
          <div className="flex-1">
            <p className="font-medium">{p.name_en}</p>
            <p className="text-xs text-muted-foreground" dir="auto">
              {[p.name_ar, p.name_he].filter(Boolean).join(" · ")}
              {p.regulated ? ` — ${t.regulated}` : ""}
            </p>
          </div>
          <label className="flex items-center gap-2 text-sm">
            <input
              type="checkbox"
              checked={p.enabled}
              onChange={(e) => toggle(p, e.target.checked)}
            />
            {t.enableProf}
          </label>
        </Card>
      ))}
      <Card className="space-y-3 p-4">
        <p className="font-medium">{t.addProfession}</p>
        <div className="grid gap-3 sm:grid-cols-3">
          <Input
            aria-label={t.profName}
            placeholder={t.profName}
            value={name}
            onChange={(e) => setName(e.target.value)}
          />
          <Input
            aria-label={t.nameAr}
            placeholder={t.nameAr}
            dir="auto"
            value={nameAr}
            onChange={(e) => setNameAr(e.target.value)}
          />
          <Input
            aria-label={t.nameHe}
            placeholder={t.nameHe}
            dir="auto"
            value={nameHe}
            onChange={(e) => setNameHe(e.target.value)}
          />
        </div>
        <label className="flex items-center gap-2 text-sm">
          <input
            type="checkbox"
            checked={regulated}
            onChange={(e) => setRegulated(e.target.checked)}
          />
          {t.regulated}
        </label>
        <Button size="sm" disabled={!name || add.isPending} onClick={() => add.mutate()}>
          {t.addProfession}
        </Button>
      </Card>
    </div>
  );
}
