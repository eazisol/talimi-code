import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Loader2 } from "lucide-react";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { dateLocale } from "@/lib/i18n-lang";
import { useAppT } from "@/lib/i18n-app";
import { integrationsApi } from "@/lib/integrations-api";
import { StatusBadge } from "./IntegrationPanel";

export function HealthTab({ onOpen }: { onOpen: (key: string) => void }) {
  const { t } = useAppT();
  const a = t.integrationsAdmin;
  const query = useQuery({
    queryKey: ["admin", "integrations", "overview"],
    queryFn: integrationsApi.overview,
    staleTime: 0,
  });

  if (query.isLoading) {
    return (
      <div className="flex items-center gap-2 py-10 text-sm text-muted-foreground">
        <Loader2 className="h-4 w-4 animate-spin" /> {a.loading}
      </div>
    );
  }
  if (query.isError || !query.data) {
    return (
      <Alert variant="destructive">
        <AlertDescription>{a.loadFailed}</AlertDescription>
      </Alert>
    );
  }
  const o = query.data.data;
  const name = (key: string, fallback: string) => a.providers[key]?.name ?? fallback;

  return (
    <div className="space-y-4" data-testid="health-tab">
      <div className="grid gap-3 sm:grid-cols-3">
        <Card className="p-4">
          <p className="text-xs text-muted-foreground">{a.labels.activeAi}</p>
          <p className="mt-1 font-bold capitalize">{o.active_ai_provider}</p>
        </Card>
        <Card className="p-4">
          <p className="text-xs text-muted-foreground">{a.labels.criticalFailures}</p>
          <p className="mt-1 text-2xl font-extrabold" data-testid="critical-count">
            {o.critical_failures.length}
          </p>
        </Card>
        <Card className="p-4">
          <p className="text-xs text-muted-foreground">{a.labels.pendingChanges}</p>
          <p className="mt-1 text-2xl font-extrabold" data-testid="pending-count">
            {o.pending_changes}
          </p>
        </Card>
      </div>

      {o.critical_failures.length === 0 && o.optional_failures.length === 0 ? (
        <p className="text-sm text-success" data-testid="all-healthy">
          {a.labels.allHealthy}
        </p>
      ) : null}

      <Card className="border-border/70 shadow-soft">
        <ul className="divide-y divide-border">
          {o.items.map((i) => (
            <li
              key={i.key}
              className="flex flex-wrap items-center justify-between gap-2 px-4 py-3"
              data-testid={`health-${i.key}`}
            >
              <div className="min-w-0">
                <button
                  type="button"
                  className="font-medium text-primary underline-offset-2 hover:underline"
                  onClick={() => onOpen(i.key)}
                >
                  {name(i.key, i.name)}
                </button>
                <span className="ms-2 text-xs text-muted-foreground">
                  {a.categories[i.category] ?? i.category} · {a.criticality[i.criticality]}
                </span>
              </div>
              <StatusBadge status={i.status} stale={i.stale} />
            </li>
          ))}
        </ul>
      </Card>
    </div>
  );
}

export function AuditTab({ integrations }: { integrations: { key: string; name: string }[] }) {
  const { t } = useAppT();
  const a = t.integrationsAdmin;
  const [filters, setFilters] = useState({
    integration: "all",
    admin: "",
    action: "",
    status: "all",
    from: "",
    to: "",
  });
  const [page, setPage] = useState(1);

  const params: Record<string, string> = { page: String(page), per_page: "20" };
  if (filters.integration !== "all") params.integration = filters.integration;
  if (filters.admin) params.admin = filters.admin;
  if (filters.action) params.action = filters.action;
  if (filters.status !== "all") params.status = filters.status;
  if (filters.from) params.from = filters.from;
  if (filters.to) params.to = filters.to;

  const query = useQuery({
    queryKey: ["admin", "integrations", "audit", params],
    queryFn: () => integrationsApi.audit(params),
    staleTime: 0,
  });
  const set = (patch: Partial<typeof filters>) => {
    setFilters({ ...filters, ...patch });
    setPage(1);
  };

  return (
    <div className="space-y-4" data-testid="audit-tab">
      <Card className="grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-6">
        <div>
          <Label className="text-xs">{a.labels.filterIntegration}</Label>
          <Select value={filters.integration} onValueChange={(v) => set({ integration: v })}>
            <SelectTrigger data-testid="audit-integration">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">{a.labels.allIntegrations}</SelectItem>
              {integrations.map((i) => (
                <SelectItem key={i.key} value={i.key}>
                  {i.name}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
        <div>
          <Label className="text-xs">{a.labels.filterAdmin}</Label>
          <Input
            value={filters.admin}
            onChange={(e) => set({ admin: e.target.value })}
            dir="ltr"
            data-testid="audit-admin"
          />
        </div>
        <div>
          <Label className="text-xs">{a.labels.filterAction}</Label>
          <Input
            value={filters.action}
            onChange={(e) => set({ action: e.target.value })}
            dir="ltr"
            placeholder="activate"
            data-testid="audit-action"
          />
        </div>
        <div>
          <Label className="text-xs">{a.labels.filterStatus}</Label>
          <Select value={filters.status} onValueChange={(v) => set({ status: v })}>
            <SelectTrigger data-testid="audit-status">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">—</SelectItem>
              <SelectItem value="success">success</SelectItem>
              <SelectItem value="failed">failed</SelectItem>
            </SelectContent>
          </Select>
        </div>
        <div>
          <Label className="text-xs">{a.labels.from}</Label>
          <Input type="date" value={filters.from} onChange={(e) => set({ from: e.target.value })} />
        </div>
        <div>
          <Label className="text-xs">{a.labels.to}</Label>
          <Input type="date" value={filters.to} onChange={(e) => set({ to: e.target.value })} />
        </div>
      </Card>

      {query.isLoading ? (
        <div className="flex items-center gap-2 py-8 text-sm text-muted-foreground">
          <Loader2 className="h-4 w-4 animate-spin" /> {a.loading}
        </div>
      ) : query.isError || !query.data ? (
        <Alert variant="destructive">
          <AlertDescription>{a.loadFailed}</AlertDescription>
        </Alert>
      ) : (
        <Card className="overflow-x-auto border-border/70 shadow-soft">
          <table className="w-full min-w-[40rem] text-start text-sm">
            <thead>
              <tr className="border-b border-border text-xs text-muted-foreground">
                <th className="p-3 text-start font-medium">{a.labels.updatedAt}</th>
                <th className="p-3 text-start font-medium">{a.labels.filterIntegration}</th>
                <th className="p-3 text-start font-medium">{a.labels.filterAction}</th>
                <th className="p-3 text-start font-medium">{a.labels.filterAdmin}</th>
                <th className="p-3 text-start font-medium">{a.labels.changedFields}</th>
                <th className="p-3 text-start font-medium">{a.labels.filterStatus}</th>
              </tr>
            </thead>
            <tbody data-testid="audit-rows">
              {query.data.data.map((r) => (
                <tr key={r.id} className="border-b border-border/50 align-top">
                  <td className="p-3 text-xs">
                    {new Date(r.created_at).toLocaleString(dateLocale(), {
                      dateStyle: "medium",
                      timeStyle: "short",
                    })}
                  </td>
                  <td className="p-3">
                    {r.integration ?? "—"}
                    {r.config_version ? ` v${r.config_version}` : ""}
                  </td>
                  <td className="p-3 font-mono text-xs" dir="ltr">
                    {r.action}
                  </td>
                  <td className="p-3 text-xs" dir="ltr">
                    {r.admin ?? "—"}
                  </td>
                  <td className="p-3 font-mono text-xs" dir="ltr">
                    {(r.changed_fields ?? []).join(", ") || "—"}
                  </td>
                  <td className="p-3">
                    {r.status}
                    {r.detail ? (
                      <div className="text-[11px] text-muted-foreground">{r.detail}</div>
                    ) : null}
                  </td>
                </tr>
              ))}
              {query.data.data.length === 0 ? (
                <tr>
                  <td colSpan={6} className="p-6 text-center text-muted-foreground">
                    {a.noResults}
                  </td>
                </tr>
              ) : null}
            </tbody>
          </table>
          <div className="flex items-center justify-between gap-2 p-3 text-xs text-muted-foreground">
            <span>
              {a.labels.total}: {query.data.total} · {a.labels.page} {query.data.page}/
              {query.data.last_page}
            </span>
            <div className="flex gap-2">
              <Button
                size="sm"
                variant="outline"
                disabled={page <= 1}
                onClick={() => setPage(page - 1)}
              >
                {a.buttons.prev}
              </Button>
              <Button
                size="sm"
                variant="outline"
                disabled={page >= query.data.last_page}
                onClick={() => setPage(page + 1)}
              >
                {a.buttons.next}
              </Button>
            </div>
          </div>
        </Card>
      )}
    </div>
  );
}
