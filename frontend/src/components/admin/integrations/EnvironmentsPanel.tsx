import { useState } from "react";
import { useMutation, useQueryClient } from "@tanstack/react-query";
import { AlertTriangle, CheckCircle2, CircleDashed, Copy, Loader2 } from "lucide-react";
import { toast } from "sonner";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { errorMessage } from "@/lib/api";
import { useEnvText } from "@/lib/i18n/integration-environments";
import {
  integrationsApi,
  type FunctionalResult,
  type IntegrationDetail,
} from "@/lib/integrations-api";

/**
 * Shared panel for providers that declare independent environments (test / live) in their registry metadata
 * (`environments`). It shows each environment's status with icon + text, the webhook endpoint with a copy button and
 * per-environment Test connection / Verify webhook buttons. It never shows a credential.
 */
export function EnvironmentsPanel({
  detail,
  tab,
  onTab,
  canTest,
}: {
  detail: IntegrationDetail;
  tab: string;
  onTab: (id: string) => void;
  canTest: boolean;
}) {
  const x = useEnvText();
  const qc = useQueryClient();
  const envs = detail.environments ?? [];
  const env = envs.find((e) => e.id === tab) ?? envs[0];
  const [result, setResult] = useState<{ kind: string; r: FunctionalResult } | null>(null);
  const [copied, setCopied] = useState(false);
  const target: "active" | "pending" = detail.pending ? "pending" : "active";

  const run = useMutation({
    mutationFn: async (kind: "connection" | "webhook") => {
      const tests =
        kind === "connection" ? ["connection_check"] : ["signature_selftest", "webhook_receipt"];
      let last: FunctionalResult | null = null;
      for (const id of tests) {
        const t = id === "webhook_receipt" ? "active" : target;
        const res = await integrationsApi.functional(detail.key, id, t, { mode: env!.id });
        last = res.data;
        if (res.data.status !== "connected" && id === "signature_selftest") break;
      }
      return { kind, r: last! };
    },
    onSuccess: (v) => {
      setResult(v);
      void qc.invalidateQueries({ queryKey: ["admin", "integration", detail.key] });
    },
    onError: (e) => toast.error(errorMessage(e, x.failed)),
  });

  if (!env) return null;
  const icon = (state: string) =>
    state === "ok" ? (
      <CheckCircle2 className="h-4 w-4 shrink-0 text-success" aria-hidden />
    ) : state === "warn" ? (
      <AlertTriangle className="h-4 w-4 shrink-0 text-warning" aria-hidden />
    ) : (
      <CircleDashed className="h-4 w-4 shrink-0 text-muted-foreground" aria-hidden />
    );

  return (
    <div
      className="space-y-3 rounded-lg border border-border/60 p-3"
      data-testid="environments-panel"
    >
      <div>
        <h3 className="text-sm font-semibold">{x.title}</h3>
        <p className="text-xs text-muted-foreground">{x.intro}</p>
      </div>
      <div role="tablist" className="flex gap-1" aria-label={x.title}>
        {envs.map((e) => (
          <button
            key={e.id}
            role="tab"
            type="button"
            aria-selected={e.id === env.id}
            data-testid={`env-tab-${e.id}`}
            onClick={() => {
              onTab(e.id);
              setResult(null);
            }}
            className={`rounded-full px-3 py-1.5 text-sm ${e.id === env.id ? "bg-muted font-semibold" : "text-muted-foreground"}`}
          >
            {x.tabs[e.id] ?? e.id}
          </button>
        ))}
      </div>

      <div data-testid={`env-${env.id}`} className="space-y-3">
        <div className="flex flex-wrap items-center gap-2">
          <Badge variant={env.selected ? "default" : "outline"} data-testid="env-selected">
            {env.selected ? x.usedForNew : x.notUsed}
          </Badge>
          <Badge variant={env.ready ? "default" : "secondary"} data-testid="env-ready">
            {env.ready ? x.ready : x.notReady}
          </Badge>
        </div>
        <ul className="space-y-1.5 text-sm">
          {env.rows.map((r) => (
            <li
              key={r.code}
              className="flex items-center gap-2"
              data-testid={`env-row-${r.code}`}
              data-state={r.state}
            >
              {icon(r.state)}
              <span>{x.rows[r.code] ?? r.code}</span>
              <span className="text-xs text-muted-foreground">
                — {x.states[r.state] ?? r.state}
              </span>
            </li>
          ))}
        </ul>
        {env.blockers.length > 0 ? (
          <ul
            className="list-disc space-y-0.5 ps-5 text-xs text-muted-foreground"
            data-testid="env-blockers"
          >
            {env.blockers.map((b) => (
              <li key={b}>{x.blockers[b] ?? b}</li>
            ))}
          </ul>
        ) : null}
        {env.id === "live" ? <p className="text-xs text-muted-foreground">{x.liveNote}</p> : null}

        <div className="space-y-1">
          <p className="text-xs font-medium">{x.webhookUrl}</p>
          <div className="flex items-center gap-2">
            <code
              className="min-w-0 flex-1 break-all rounded bg-muted px-2 py-1 text-xs"
              dir="ltr"
              data-testid="env-webhook-url"
            >
              {env.webhook_url}
            </code>
            <Button
              type="button"
              size="sm"
              variant="outline"
              onClick={() => {
                void navigator.clipboard?.writeText(env.webhook_url);
                setCopied(true);
                setTimeout(() => setCopied(false), 1500);
              }}
            >
              <Copy className="me-1 h-3.5 w-3.5" aria-hidden />
              {copied ? x.copied : x.copy}
            </Button>
          </div>
        </div>

        {canTest ? (
          <div className="flex flex-wrap gap-2">
            <Button
              type="button"
              size="sm"
              variant="outline"
              disabled={run.isPending}
              onClick={() => run.mutate("connection")}
              data-testid="env-test-connection"
            >
              {run.isPending && run.variables === "connection" ? (
                <Loader2 className="me-1 h-3.5 w-3.5 animate-spin" aria-hidden />
              ) : null}
              {x.testConnection}
            </Button>
            <Button
              type="button"
              size="sm"
              variant="outline"
              disabled={run.isPending}
              onClick={() => run.mutate("webhook")}
              data-testid="env-verify-webhook"
            >
              {run.isPending && run.variables === "webhook" ? (
                <Loader2 className="me-1 h-3.5 w-3.5 animate-spin" aria-hidden />
              ) : null}
              {x.verifyWebhook}
            </Button>
          </div>
        ) : null}
        {result ? (
          <div className="space-y-1 text-sm" data-testid="env-result" role="status">
            <p className="flex items-center gap-2 font-medium">
              {result.r.status === "connected" ? (
                <CheckCircle2 className="h-4 w-4 text-success" aria-hidden />
              ) : (
                <AlertTriangle className="h-4 w-4 text-warning" aria-hidden />
              )}
              {result.r.status === "connected" ? x.passed : x.failed}
              {result.r.message ? (
                <span className="text-xs font-normal text-muted-foreground">
                  — {result.r.message}
                </span>
              ) : null}
            </p>
            <ul className="space-y-0.5 text-xs text-muted-foreground">
              {result.r.checks.map((c, i) => (
                <li key={i}>
                  {c.status === "ok" ? "✓" : c.status === "failed" ? "✗" : "•"} {c.message}
                </li>
              ))}
            </ul>
          </div>
        ) : null}
        <p className="text-xs text-muted-foreground">{x.saveHint}</p>
      </div>
    </div>
  );
}
