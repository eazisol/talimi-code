import { useMemo, useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { AlertTriangle, Check, History, Loader2, Pencil, RotateCcw, Search } from "lucide-react";
import { AppShell } from "@/components/app/AppShell";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { Label } from "@/components/ui/label";
import { ErrorState } from "@/components/app/StateViews";
import { apiRequest, errorMessage } from "@/lib/api";
import { f } from "@/lib/i18n/n7";
import { groupText, optionText, settingText } from "@/lib/i18n/platform-settings-texts";
import { useI18n } from "@/lib/i18n";
import { usePlatformSettingsText } from "@/lib/i18n/platform-settings";

export const Route = createFileRoute("/admin/settings")({
  head: () => ({ meta: [{ title: "Platform Settings — Admin — Talimi" }] }),
  component: AdminSettings,
});

type Value = string | number | boolean | string[] | null;
type Setting = {
  key: string;
  group: string;
  type: "bool" | "int" | "decimal" | "enum" | "multi" | "string" | "text";
  label: string;
  help: string;
  options: Record<string, string> | null;
  min: number | null;
  max: number | null;
  impact: "normal" | "financial" | "privacy";
  provisional: boolean;
  default: Value;
  value: Value;
  saved: boolean;
  is_default: boolean;
  version: number;
  updated_at: string | null;
  updated_by: string | null;
  scheduled_value: Value;
  scheduled_at: string | null;
};
type Payload = { groups: Record<string, string>; settings: Setting[] };
type Version = {
  version: number;
  old: Value;
  new: Value;
  action: string;
  reason: string | null;
  created_at: string;
  changed_by: string | null;
};

const show = (s: Setting, v: Value, on: string, off: string) => {
  if (typeof v === "boolean") return v ? on : off;
  if (Array.isArray(v)) return v.join(", ");
  if (s.options && typeof v === "string") return s.options[v] ?? v;
  return String(v ?? "");
};

function AdminSettings() {
  const t = usePlatformSettingsText();
  const q = useQuery({
    queryKey: ["admin-platform-settings"],
    queryFn: () => apiRequest<Payload>("/admin/settings"),
  });
  const { lang } = useI18n();
  const [search, setSearch] = useState("");
  const [group, setGroup] = useState("all");

  // Arabic/Hebrew wording for the server's English labels, help texts and option names (English stays the fallback).
  const settings = useMemo(
    () =>
      (q.data?.settings ?? []).map((s) => ({
        ...s,
        ...settingText(lang, s.key, s),
        options: s.options
          ? Object.fromEntries(
              Object.entries(s.options).map(([k, l]) => [k, optionText(lang, s.key, k, l)]),
            )
          : s.options,
      })),
    [q.data, lang],
  );
  const groups = useMemo(
    () =>
      Object.fromEntries(
        Object.entries(q.data?.groups ?? {}).map(([k, l]) => [k, groupText(lang, k, l)]),
      ),
    [q.data, lang],
  );

  const rows = useMemo(() => {
    const needle = search.trim().toLowerCase();
    return settings.filter(
      (s) =>
        (group === "all" || s.group === group) &&
        (!needle || `${s.label} ${s.help} ${s.key}`.toLowerCase().includes(needle)),
    );
  }, [settings, search, group]);

  return (
    <AppShell title={t.title} role="admin" activeLabel="Platform Settings">
      <div className="mx-auto max-w-4xl space-y-4 p-4" data-testid="platform-settings">
        <div>
          <h1 className="text-2xl font-bold">{t.title}</h1>
          <p className="text-sm text-muted-foreground">{t.intro}</p>
        </div>
        <div className="relative">
          <Search className="absolute start-3 top-2.5 h-4 w-4 text-muted-foreground" aria-hidden />
          <Input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder={t.search}
            className="ps-9"
            aria-label={t.search}
          />
        </div>
        <div className="flex flex-wrap gap-2" role="tablist">
          {[["all", t.all], ...Object.entries(groups)].map(([k, label]) => (
            <Button
              key={k}
              size="sm"
              variant={group === k ? "default" : "outline"}
              onClick={() => setGroup(k)}
              role="tab"
              aria-selected={group === k}
            >
              {label}
            </Button>
          ))}
        </div>
        {(group === "all" || group === "payments") && !search.trim() && <RefundPreview />}
        {q.isLoading ? (
          <Loader2 className="mx-auto h-6 w-6 animate-spin" />
        ) : q.isError ? (
          <ErrorState message={t.loadFailed} />
        ) : rows.length === 0 ? (
          <p className="text-sm text-muted-foreground">{t.none}</p>
        ) : (
          rows.map((s) => <SettingRow key={s.key} s={s} />)
        )}
      </div>
    </AppShell>
  );
}

function SettingRow({ s }: { s: Setting }) {
  const t = usePlatformSettingsText();
  const qc = useQueryClient();
  const [draft, setDraft] = useState<Value>(s.value);
  const [reason, setReason] = useState("");
  const [confirm, setConfirm] = useState(false);
  const [effective, setEffective] = useState("");
  const [open, setOpen] = useState(false);
  const dirty = JSON.stringify(draft) !== JSON.stringify(s.value);
  const needsConfirm = s.impact !== "normal";
  const area = s.impact === "financial" ? t.financial.toLowerCase() : t.privacy.toLowerCase();

  const refresh = () => qc.invalidateQueries({ queryKey: ["admin-platform-settings"] });
  const save = useMutation({
    mutationFn: () =>
      apiRequest(`/admin/settings/${s.key}`, {
        method: "PUT",
        body: {
          value: draft,
          reason: reason || undefined,
          confirm: needsConfirm ? confirm : undefined,
          effective_at: effective ? new Date(effective).toISOString() : undefined,
        },
      }),
    onSuccess: () => {
      toast.success(t.saveOk);
      setConfirm(false);
      setReason("");
      setEffective("");
      void refresh();
    },
    onError: (e) => toast.error(errorMessage(e, t.saveFailed)),
  });
  const reset = useMutation({
    mutationFn: () =>
      apiRequest(`/admin/settings/${s.key}/reset`, {
        method: "POST",
        body: { confirm: needsConfirm ? true : undefined },
      }),
    onSuccess: () => {
      toast.success(t.resetOk);
      setDraft(s.default);
      void refresh();
    },
    onError: (e) => toast.error(errorMessage(e, t.saveFailed)),
  });

  const status = dirty
    ? { icon: <Pencil className="h-4 w-4 text-amber-600" aria-hidden />, text: t.unsavedBadge }
    : s.saved && !s.is_default
      ? { icon: <Check className="h-4 w-4 text-green-600" aria-hidden />, text: t.savedBadge }
      : {
          icon: <Check className="h-4 w-4 text-muted-foreground" aria-hidden />,
          text: t.defaultBadge,
        };

  return (
    <Card className="space-y-3 p-4" data-testid={`setting-${s.key}`}>
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="min-w-0 flex-1">
          <Label htmlFor={`f-${s.key}`} className="text-base font-semibold">
            {s.label}
          </Label>
          <p className="text-sm text-muted-foreground">{s.help}</p>
        </div>
        <span className="inline-flex items-center gap-1 text-xs" data-testid={`status-${s.key}`}>
          {status.icon}
          {status.text}
        </span>
      </div>
      <div className="flex flex-wrap gap-2 text-xs">
        {s.provisional && (
          <span className="inline-flex items-center gap-1 rounded bg-amber-100 px-2 py-0.5 text-amber-900">
            <AlertTriangle className="h-3 w-3" aria-hidden />
            {t.provisional}
          </span>
        )}
        {s.impact !== "normal" && (
          <span className="rounded bg-muted px-2 py-0.5">
            {s.impact === "financial" ? t.financial : t.privacy}
          </span>
        )}
        <span className="rounded bg-muted px-2 py-0.5">
          {f(t.recommended, { value: show(s, s.default, t.on, t.off) })}
        </span>
      </div>

      <Control s={s} value={draft} onChange={setDraft} />

      {dirty && needsConfirm && (
        <div
          className="space-y-2 rounded border border-amber-300 bg-amber-50 p-3 text-sm"
          role="group"
          aria-label={t.confirmTitle}
        >
          <p className="font-medium">{t.confirmTitle}</p>
          <p>{f(t.confirmText, { area })}</p>
          <label className="flex items-center gap-2">
            <input
              type="checkbox"
              checked={confirm}
              onChange={(e) => setConfirm(e.target.checked)}
            />
            {t.confirmCheck}
          </label>
          <div>
            <Label htmlFor={`e-${s.key}`}>{t.effectiveAt}</Label>
            <Input
              id={`e-${s.key}`}
              type="datetime-local"
              value={effective}
              onChange={(e) => setEffective(e.target.value)}
            />
          </div>
        </div>
      )}
      {dirty && (
        <Input
          value={reason}
          onChange={(e) => setReason(e.target.value)}
          placeholder={t.reason}
          aria-label={t.reason}
          maxLength={500}
        />
      )}
      {s.scheduled_at && (
        <p className="text-xs text-amber-800">
          {f(t.scheduled, {
            value: show(s, s.scheduled_value, t.on, t.off),
            date: new Date(s.scheduled_at).toLocaleString(),
          })}
        </p>
      )}
      <div className="flex flex-wrap items-center gap-2">
        <Button
          size="sm"
          disabled={!dirty || save.isPending || (needsConfirm && !confirm)}
          onClick={() => save.mutate()}
        >
          {save.isPending && <Loader2 className="me-1 h-3 w-3 animate-spin" />}
          {t.save}
        </Button>
        <Button size="sm" variant="outline" disabled={!dirty} onClick={() => setDraft(s.value)}>
          {t.cancel}
        </Button>
        <Button
          size="sm"
          variant="ghost"
          disabled={s.is_default || reset.isPending}
          onClick={() => reset.mutate()}
        >
          <RotateCcw className="me-1 h-3 w-3" aria-hidden />
          {t.reset}
        </Button>
        <Button size="sm" variant="ghost" onClick={() => setOpen((v) => !v)}>
          <History className="me-1 h-3 w-3" aria-hidden />
          {open ? t.hideHistory : t.history}
        </Button>
        <span className="ms-auto text-xs text-muted-foreground">
          {s.updated_by && s.saved && s.version > 0
            ? f(t.updated, {
                date: new Date(s.updated_at ?? "").toLocaleDateString(),
                name: s.updated_by,
              })
            : t.neverUpdated}
        </span>
      </div>
      {open && <HistoryList s={s} onChanged={refresh} />}
    </Card>
  );
}

function Control({
  s,
  value,
  onChange,
}: {
  s: Setting;
  value: Value;
  onChange: (v: Value) => void;
}) {
  const t = usePlatformSettingsText();
  const id = `f-${s.key}`;
  if (s.type === "bool")
    return (
      <label className="flex items-center gap-2 text-sm">
        <input
          id={id}
          type="checkbox"
          role="switch"
          checked={value === true}
          onChange={(e) => onChange(e.target.checked)}
        />
        {value === true ? t.on : t.off}
      </label>
    );
  if (s.type === "enum")
    return (
      <select
        id={id}
        className="w-full rounded border bg-background p-2 text-sm"
        value={String(value)}
        onChange={(e) => onChange(e.target.value)}
      >
        {Object.entries(s.options ?? {}).map(([k, l]) => (
          <option key={k} value={k}>
            {l}
          </option>
        ))}
      </select>
    );
  if (s.type === "multi") {
    const cur = Array.isArray(value) ? value : [];
    return (
      <div className="flex flex-wrap gap-3 text-sm">
        {Object.entries(s.options ?? {}).map(([k, l]) => (
          <label key={k} className="flex items-center gap-1">
            <input
              type="checkbox"
              checked={cur.includes(k)}
              onChange={(e) =>
                onChange(e.target.checked ? [...cur, k] : cur.filter((x) => x !== k))
              }
            />
            {l}
          </label>
        ))}
      </div>
    );
  }
  if (s.type === "text")
    return (
      <Textarea
        id={id}
        rows={4}
        maxLength={3000}
        value={String(value ?? "")}
        onChange={(e) => onChange(e.target.value)}
      />
    );
  if (s.type === "string")
    return <Input id={id} value={String(value ?? "")} onChange={(e) => onChange(e.target.value)} />;
  return (
    <Input
      id={id}
      type="number"
      inputMode="decimal"
      className="max-w-48"
      min={s.min ?? undefined}
      max={s.max ?? undefined}
      step={s.type === "decimal" ? "0.01" : "1"}
      value={value === null ? "" : String(value)}
      onChange={(e) =>
        onChange(
          e.target.value === ""
            ? null
            : s.type === "int"
              ? parseInt(e.target.value, 10)
              : Number(e.target.value),
        )
      }
    />
  );
}

function HistoryList({ s, onChanged }: { s: Setting; onChanged: () => void }) {
  const t = usePlatformSettingsText();
  const h = useQuery({
    queryKey: ["admin-platform-settings-history", s.key, s.version],
    queryFn: () => apiRequest<Version[]>(`/admin/settings/${s.key}/history`),
  });
  const rollback = useMutation({
    mutationFn: (version: number) =>
      apiRequest(`/admin/settings/${s.key}/rollback`, {
        method: "POST",
        body: { version, confirm: s.impact !== "normal" ? true : undefined },
      }),
    onSuccess: () => {
      toast.success(t.rollbackOk);
      onChanged();
    },
    onError: (e) => toast.error(errorMessage(e, t.saveFailed)),
  });
  if (h.isLoading) return <Loader2 className="h-4 w-4 animate-spin" />;
  const items = h.data ?? [];
  if (items.length === 0) return <p className="text-xs text-muted-foreground">{t.noHistory}</p>;
  return (
    <ul className="space-y-1 border-s ps-3 text-xs">
      {items.map((v) => (
        <li key={v.version} className="flex flex-wrap items-center gap-2">
          <span className="font-medium">{f(t.version, { n: v.version })}</span>
          <span>
            {show(s, v.old, t.on, t.off)} → {show(s, v.new, t.on, t.off)}
          </span>
          <span className="text-muted-foreground">
            {new Date(v.created_at).toLocaleString()}{" "}
            {v.changed_by ? f(t.by, { name: v.changed_by }) : ""}
            {v.reason ? ` — ${v.reason}` : ""}
          </span>
          <Button
            size="sm"
            variant="link"
            className="h-auto p-0"
            onClick={() => rollback.mutate(v.version)}
          >
            {t.rollback}
          </Button>
        </li>
      ))}
    </ul>
  );
}

type Preview = {
  refund: {
    decision: "refund" | "manual_review" | "not_eligible";
    note: string | null;
    currency: string;
    buyer_refund_minor: number;
    commission_returned_minor: number;
    provider_clawback_minor: number;
  };
};

function RefundPreview() {
  const t = usePlatformSettingsText();
  const p = t.preview;
  const [price, setPrice] = useState("100");
  const [currency, setCurrency] = useState("ILS");
  const [reason, setReason] = useState("provider_cancelled");
  const [days, setDays] = useState("0");
  const [unused, setUnused] = useState("100");
  const run = useMutation({
    mutationFn: () =>
      apiRequest<Preview>("/admin/settings/refund-preview", {
        method: "POST",
        body: {
          price_minor: Math.round(Number(price) * 100),
          currency,
          reason,
          days_since_payment: Number(days) || 0,
          unused_share_percent: Number(unused),
        },
      }),
    onError: (e) => toast.error(errorMessage(e, p.failed)),
  });
  const money = (minor: number) =>
    `${(minor / 100).toFixed(2)} ${run.data?.refund.currency ?? currency}`;
  return (
    <Card className="space-y-3 p-4" data-testid="refund-preview">
      <div>
        <h2 className="text-base font-semibold">{p.title}</h2>
        <p className="text-sm text-muted-foreground">{p.help}</p>
      </div>
      <div className="grid gap-3 sm:grid-cols-4">
        <div>
          <Label htmlFor="rp-price">{p.price}</Label>
          <Input
            id="rp-price"
            type="number"
            min="0"
            step="0.01"
            value={price}
            onChange={(e) => setPrice(e.target.value)}
          />
        </div>
        <div>
          <Label htmlFor="rp-cur">{p.currency}</Label>
          <select
            id="rp-cur"
            className="w-full rounded border bg-background p-2 text-sm"
            value={currency}
            onChange={(e) => setCurrency(e.target.value)}
          >
            <option value="ILS">ILS</option>
            <option value="USD">USD</option>
          </select>
        </div>
        <div>
          <Label htmlFor="rp-reason">{p.reason}</Label>
          <select
            id="rp-reason"
            className="w-full rounded border bg-background p-2 text-sm"
            value={reason}
            onChange={(e) => setReason(e.target.value)}
          >
            {Object.entries(p.reasons).map(([k, l]) => (
              <option key={k} value={k}>
                {l}
              </option>
            ))}
          </select>
        </div>
        <div>
          <Label htmlFor="rp-days">{p.days}</Label>
          <Input
            id="rp-days"
            type="number"
            min="0"
            value={days}
            onChange={(e) => setDays(e.target.value)}
          />
        </div>
        {reason === "chat_package" && (
          <div>
            <Label htmlFor="rp-unused">{p.unused}</Label>
            <Input
              id="rp-unused"
              type="number"
              min="0"
              max="100"
              value={unused}
              onChange={(e) => setUnused(e.target.value)}
            />
          </div>
        )}
      </div>
      <Button size="sm" onClick={() => run.mutate()} disabled={run.isPending}>
        {p.run}
      </Button>
      {run.data && (
        <dl className="grid gap-1 text-sm sm:grid-cols-2" data-testid="refund-result">
          <dt>{p.decision}</dt>
          <dd className="font-medium">{p.decisions[run.data.refund.decision]}</dd>
          <dt>{p.buyerGets}</dt>
          <dd>{money(run.data.refund.buyer_refund_minor)}</dd>
          <dt>{p.commission}</dt>
          <dd>{money(run.data.refund.commission_returned_minor)}</dd>
          <dt>{p.clawback}</dt>
          <dd>{money(run.data.refund.provider_clawback_minor)}</dd>
          {run.data.refund.note && (
            <dd className="sm:col-span-2 text-muted-foreground">{run.data.refund.note}</dd>
          )}
          <dd className="sm:col-span-2 text-xs text-amber-800">{p.provisional}</dd>
        </dl>
      )}
    </Card>
  );
}
