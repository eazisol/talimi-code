import { useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import { AppShell } from "@/components/app/AppShell";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { ErrorState } from "@/components/app/StateViews";
import { apiDownload, apiRequest, errorMessage } from "@/lib/api";
import { f, useN7 } from "@/lib/i18n/n7";

export const Route = createFileRoute("/admin/expenses")({
  head: () => ({ meta: [{ title: "Expenses — Admin — Talimi" }] }),
  component: AdminExpenses,
});

type Group = {
  key: string;
  requests: number;
  tokens: number;
  cost_micros: number | null;
  unpriced: number;
  cost_known: boolean;
};
type Point = { period: string; requests: number; tokens: number; cost: Record<string, number> };
type Summary = {
  totals: {
    requests: number;
    tokens: number;
    input_tokens: number;
    output_tokens: number;
    audio_seconds: number;
    failed: number;
  };
  cost_by_currency: Record<string, number>;
  cost_status_counts: Record<string, number>;
  by_provider: Group[];
  by_feature: Group[];
  by_model: Group[];
  daily: Point[];
  weekly: Point[];
  monthly: Point[];
  infrastructure: {
    id: number;
    label: string;
    amount_minor: number;
    currency: string;
    incurred_on: string;
    source: string;
  }[];
};
type Rate = {
  id: number;
  provider: string;
  model: string;
  unit: string;
  price_micros_per_million: number;
  currency: string;
  status: string;
  effective_from: string;
};
type Rec = {
  id: number;
  created_at: string;
  provider: string;
  model: string;
  feature: string | null;
  tokens_used: number;
  status: string;
  cost_micros: number | null;
  cost_currency: string | null;
  cost_status: string;
};

function qs(filters: Record<string, string>) {
  const p = new URLSearchParams();
  for (const [k, v] of Object.entries(filters)) if (v) p.set(k, v);
  const s = p.toString();
  return s ? `?${s}` : "";
}

function AdminExpenses() {
  const n = useN7();
  const e = n.expenses;
  const qc = useQueryClient();
  const [filters, setFilters] = useState({
    from: "",
    to: "",
    provider: "",
    feature: "",
    model: "",
    status: "",
  });
  const [grain, setGrain] = useState<"daily" | "weekly" | "monthly">("daily");
  const query = qs(filters);

  const summary = useQuery({
    queryKey: ["admin-expenses", query],
    queryFn: () => apiRequest<Summary>(`/admin/expenses/summary${query}`),
  });
  const records = useQuery({
    queryKey: ["admin-expenses-records", query],
    queryFn: () => apiRequest<Rec[]>(`/admin/expenses/records${query}`),
  });
  const rates = useQuery({
    queryKey: ["admin-expenses-rates"],
    queryFn: () => apiRequest<Rate[]>("/admin/expenses/rates"),
  });

  const [rate, setRate] = useState({
    provider: "gemini",
    model: "",
    unit: "input_token",
    price: "",
    currency: "USD",
    status: "calculated",
    effective_from: "",
    source_url: "",
  });
  const addRate = useMutation({
    mutationFn: () =>
      apiRequest("/admin/expenses/rates", {
        method: "POST",
        body: {
          provider: rate.provider,
          model: rate.model.trim(),
          unit: rate.unit,
          // The admin enters the price per 1,000,000 units exactly as printed on the official page; stored in millionths of the currency.
          price_micros_per_million: Math.round(Number(rate.price) * 1_000_000),
          currency: rate.currency,
          status: rate.status,
          effective_from: rate.effective_from,
          source_url: rate.source_url.trim() || undefined,
        },
      }),
    onSuccess: () => {
      toast.success(e.rateSaved);
      void qc.invalidateQueries({ queryKey: ["admin-expenses-rates"] });
    },
    onError: (err) => toast.error(errorMessage(err, e.rateFailed)),
  });

  const [infra, setInfra] = useState({
    label: "",
    amount: "",
    currency: "USD",
    incurred_on: "",
    source: "manual",
  });
  const addInfra = useMutation({
    mutationFn: () =>
      apiRequest("/admin/expenses/infrastructure", {
        method: "POST",
        body: {
          label: infra.label.trim(),
          amount_minor: Math.round(Number(infra.amount) * 100),
          currency: infra.currency,
          incurred_on: infra.incurred_on,
          source: infra.source,
        },
      }),
    onSuccess: () => {
      toast.success(e.infraSaved);
      setInfra({ ...infra, label: "", amount: "" });
      void qc.invalidateQueries({ queryKey: ["admin-expenses"] });
    },
    onError: (err) => toast.error(errorMessage(err, e.infraFailed)),
  });

  const costText = (
    g: { cost_micros: number | null; unpriced: number; requests: number },
    currency = "USD",
  ) =>
    g.cost_micros === null
      ? e.unknown
      : `${(g.cost_micros / 1_000_000).toFixed(4)} ${currency}${g.unpriced > 0 ? ` (${f(e.partial, { n: g.unpriced })})` : ""}`;

  const series = (summary.data?.[grain] ?? []).map((p) => ({
    period: p.period,
    requests: p.requests,
    tokens: p.tokens,
  }));
  const set = (k: keyof typeof filters) => (ev: React.ChangeEvent<HTMLInputElement>) =>
    setFilters({ ...filters, [k]: ev.target.value });

  return (
    <AppShell title={e.title} role="admin" activeLabel="Expenses">
      <p className="mb-4 text-sm text-muted-foreground">{e.help}</p>

      <Card
        className="mb-6 grid gap-3 p-4 sm:grid-cols-3 lg:grid-cols-6"
        data-testid="expense-filters"
      >
        {(["from", "to"] as const).map((k) => (
          <div key={k}>
            <Label className="text-xs">{e[k]}</Label>
            <Input type="date" value={filters[k]} onChange={set(k)} />
          </div>
        ))}
        {(["provider", "feature", "model", "status"] as const).map((k) => (
          <div key={k}>
            <Label className="text-xs">{e[k]}</Label>
            <Input value={filters[k]} onChange={set(k)} placeholder={e.all} />
          </div>
        ))}
      </Card>

      {summary.isLoading && <Loader2 className="h-5 w-5 animate-spin" />}
      {summary.isError && <ErrorState message={e.loadFailed} />}
      {summary.data && (
        <>
          <div
            className="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-5"
            data-testid="expense-totals"
          >
            <Stat label={e.requests} value={summary.data.totals.requests} />
            <Stat label={e.tokens} value={summary.data.totals.tokens} />
            <Stat label={e.failed} value={Number(summary.data.totals.failed ?? 0)} />
            <Stat label={e.audioMin} value={Math.round(summary.data.totals.audio_seconds / 60)} />
            <Card className="p-4">
              <p className="text-xs text-muted-foreground">{e.cost}</p>
              {Object.keys(summary.data.cost_by_currency).length === 0 ? (
                <p className="text-lg font-bold">{e.unknown}</p>
              ) : (
                Object.entries(summary.data.cost_by_currency).map(([c, v]) => (
                  <p key={c} className="text-lg font-bold">
                    {v.toFixed(4)} {c}
                  </p>
                ))
              )}
              {(summary.data.cost_status_counts.unknown ?? 0) > 0 && (
                <p className="text-xs text-muted-foreground">
                  {f(e.unpriced, { n: summary.data.cost_status_counts.unknown })}
                </p>
              )}
            </Card>
          </div>

          <Card className="mb-6 p-4">
            <div className="mb-3 flex gap-2">
              {(["daily", "weekly", "monthly"] as const).map((g) => (
                <Button
                  key={g}
                  size="sm"
                  variant={grain === g ? "default" : "outline"}
                  onClick={() => setGrain(g)}
                >
                  {e[g]}
                </Button>
              ))}
            </div>
            {series.length === 0 ? (
              <p className="text-sm text-muted-foreground">{e.noData}</p>
            ) : (
              <div className="h-64" data-testid="expense-chart">
                <ResponsiveContainer width="100%" height="100%">
                  <BarChart data={series}>
                    <CartesianGrid strokeDasharray="3 3" />
                    <XAxis dataKey="period" tick={{ fontSize: 11 }} />
                    <YAxis allowDecimals={false} tick={{ fontSize: 11 }} />
                    <Tooltip />
                    <Bar
                      dataKey="requests"
                      name={e.requests}
                      fill="var(--color-chart-1, #6366f1)"
                    />
                  </BarChart>
                </ResponsiveContainer>
              </div>
            )}
          </Card>

          <div className="mb-6 grid gap-4 lg:grid-cols-3">
            {(
              [
                ["byProvider", summary.data.by_provider],
                ["byFeature", summary.data.by_feature],
                ["byModel", summary.data.by_model],
              ] as const
            ).map(([k, rows]) => (
              <Card key={k} className="p-4">
                <h3 className="mb-2 font-semibold">{e[k]}</h3>
                <ul className="space-y-1 text-sm">
                  {rows.map((g) => (
                    <li key={g.key ?? "none"} className="flex justify-between gap-2">
                      <span className="truncate">
                        {g.key ?? "—"} · {g.requests}
                      </span>
                      <span className="shrink-0 text-muted-foreground">{costText(g)}</span>
                    </li>
                  ))}
                </ul>
              </Card>
            ))}
          </div>
        </>
      )}

      <Card className="mb-6 p-4">
        <div className="mb-3 flex items-center justify-between">
          <h3 className="font-semibold">{e.records}</h3>
          <Button
            size="sm"
            variant="outline"
            onClick={() =>
              apiDownload(`/admin/expenses/export${query}`, "ai-expenses.csv", "text/csv").catch(
                (err) => toast.error(errorMessage(err, e.exportFailed)),
              )
            }
          >
            {e.export}
          </Button>
        </div>
        <div className="overflow-x-auto">
          <table className="w-full min-w-[640px] text-sm">
            <thead>
              <tr className="text-start text-muted-foreground">
                {[e.colTime, e.provider, e.model, e.feature, e.tokens, e.status, e.cost].map(
                  (h) => (
                    <th key={h} className="p-2 text-start font-medium">
                      {h}
                    </th>
                  ),
                )}
              </tr>
            </thead>
            <tbody>
              {(records.data ?? []).map((r) => (
                <tr key={r.id} className="border-t border-border">
                  <td className="p-2">{r.created_at.slice(0, 16).replace("T", " ")}</td>
                  <td className="p-2">{r.provider}</td>
                  <td className="p-2">{r.model}</td>
                  <td className="p-2">{r.feature ?? "—"}</td>
                  <td className="p-2">{r.tokens_used}</td>
                  <td className="p-2">{r.status}</td>
                  <td className="p-2">
                    {r.cost_micros === null
                      ? e.unknown
                      : `${(r.cost_micros / 1_000_000).toFixed(6)} ${r.cost_currency}`}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {records.data?.length === 0 && (
            <p className="p-3 text-sm text-muted-foreground">{e.noData}</p>
          )}
        </div>
      </Card>

      <div className="grid gap-6 lg:grid-cols-2">
        <Card className="space-y-3 p-4" data-testid="rates-card">
          <h3 className="font-semibold">{e.ratesTitle}</h3>
          <p className="text-sm text-muted-foreground">{e.ratesHelp}</p>
          <div className="grid gap-2 sm:grid-cols-2">
            <div>
              <Label className="text-xs">{e.provider}</Label>
              <select
                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                value={rate.provider}
                onChange={(ev) => setRate({ ...rate, provider: ev.target.value })}
              >
                <option value="gemini">gemini</option>
                <option value="openai">openai</option>
              </select>
            </div>
            <div>
              <Label className="text-xs">{e.model}</Label>
              <Input
                value={rate.model}
                onChange={(ev) => setRate({ ...rate, model: ev.target.value })}
              />
            </div>
            <div>
              <Label className="text-xs">{e.unit}</Label>
              <select
                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                value={rate.unit}
                onChange={(ev) => setRate({ ...rate, unit: ev.target.value })}
              >
                {["input_token", "output_token", "audio_second", "request"].map((u) => (
                  <option key={u} value={u}>
                    {u}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <Label className="text-xs">{e.pricePerMillion}</Label>
              <Input
                inputMode="numeric"
                value={rate.price}
                onChange={(ev) => setRate({ ...rate, price: ev.target.value })}
              />
            </div>
            <div>
              <Label className="text-xs">{e.currency}</Label>
              <select
                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                value={rate.currency}
                onChange={(ev) => setRate({ ...rate, currency: ev.target.value })}
              >
                <option>USD</option>
                <option>ILS</option>
              </select>
            </div>
            <div>
              <Label className="text-xs">{e.rateStatus}</Label>
              <select
                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                value={rate.status}
                onChange={(ev) => setRate({ ...rate, status: ev.target.value })}
              >
                <option value="calculated">calculated</option>
                <option value="free_tier">free_tier</option>
                <option value="estimated">estimated</option>
              </select>
            </div>
            <div>
              <Label className="text-xs">{e.effectiveFrom}</Label>
              <Input
                type="date"
                value={rate.effective_from}
                onChange={(ev) => setRate({ ...rate, effective_from: ev.target.value })}
              />
            </div>
            <div>
              <Label className="text-xs">{e.sourceUrl}</Label>
              <Input
                value={rate.source_url}
                onChange={(ev) => setRate({ ...rate, source_url: ev.target.value })}
              />
            </div>
          </div>
          <Button
            disabled={
              !rate.model.trim() || rate.price === "" || !rate.effective_from || addRate.isPending
            }
            onClick={() => addRate.mutate()}
          >
            {e.addRate}
          </Button>
          {(rates.data ?? []).length === 0 ? (
            <p className="text-sm text-muted-foreground">{e.noRates}</p>
          ) : (
            <ul className="space-y-1 text-xs">
              {rates.data!.map((r) => (
                <li key={r.id}>
                  {r.provider} · {r.model} · {r.unit} ·{" "}
                  {(r.price_micros_per_million / 1_000_000).toString()} {r.currency}/1M · {r.status}{" "}
                  · {r.effective_from.slice(0, 10)}
                </li>
              ))}
            </ul>
          )}
        </Card>

        <Card className="space-y-3 p-4" data-testid="infra-card">
          <h3 className="font-semibold">{e.infraTitle}</h3>
          <p className="text-sm text-muted-foreground">{e.infraHelp}</p>
          <div className="grid gap-2 sm:grid-cols-2">
            <div className="sm:col-span-2">
              <Label className="text-xs">{e.label}</Label>
              <Input
                value={infra.label}
                onChange={(ev) => setInfra({ ...infra, label: ev.target.value })}
              />
            </div>
            <div>
              <Label className="text-xs">{e.amount}</Label>
              <Input
                inputMode="decimal"
                value={infra.amount}
                onChange={(ev) => setInfra({ ...infra, amount: ev.target.value })}
              />
            </div>
            <div>
              <Label className="text-xs">{e.currency}</Label>
              <select
                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                value={infra.currency}
                onChange={(ev) => setInfra({ ...infra, currency: ev.target.value })}
              >
                <option>USD</option>
                <option>ILS</option>
              </select>
            </div>
            <div>
              <Label className="text-xs">{e.date}</Label>
              <Input
                type="date"
                value={infra.incurred_on}
                onChange={(ev) => setInfra({ ...infra, incurred_on: ev.target.value })}
              />
            </div>
            <div>
              <Label className="text-xs">{e.source}</Label>
              <select
                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                value={infra.source}
                onChange={(ev) => setInfra({ ...infra, source: ev.target.value })}
              >
                <option value="manual">{e.manual}</option>
                <option value="verified_invoice">{e.invoice}</option>
              </select>
            </div>
          </div>
          <Button
            disabled={
              !infra.label.trim() || infra.amount === "" || !infra.incurred_on || addInfra.isPending
            }
            onClick={() => addInfra.mutate()}
          >
            {e.addInfra}
          </Button>
          <ul className="space-y-1 text-sm">
            {(summary.data?.infrastructure ?? []).map((i) => (
              <li key={i.id}>
                {i.incurred_on.slice(0, 10)} · {i.label} · {(i.amount_minor / 100).toFixed(2)}{" "}
                {i.currency} · {i.source}
              </li>
            ))}
          </ul>
        </Card>
      </div>
    </AppShell>
  );
}

function Stat({ label, value }: { label: string; value: number }) {
  return (
    <Card className="p-4">
      <p className="text-xs text-muted-foreground">{label}</p>
      <p className="text-lg font-bold">{value.toLocaleString()}</p>
    </Card>
  );
}
