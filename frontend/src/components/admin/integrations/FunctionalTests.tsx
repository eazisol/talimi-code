import { useEffect, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { CheckCircle2, CircleDashed, Loader2, Play, XCircle, AlertTriangle } from "lucide-react";
import { toast } from "sonner";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { ApiError } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { useAppT } from "@/lib/i18n-app";
import { dateLocale } from "@/lib/i18n-lang";
import { getRealtimeConnection } from "@/lib/realtime";
import {
  integrationsApi,
  type FunctionalResult,
  type FunctionalTest,
  type IntegrationDetail,
} from "@/lib/integrations-api";

const ICON: Record<string, import("react").ReactElement> = {
  ok: <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-success" />,
  failed: <XCircle className="mt-0.5 h-4 w-4 shrink-0 text-destructive" />,
  warning: <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-warning-foreground" />,
};

function ResultView({ result, label }: { result: FunctionalResult; label: string }) {
  const { t } = useAppT();
  const g = t.integrationsAdmin.guide.functional;
  const [detailOpen, setDetailOpen] = useState(false);
  const done = result.status === "connected";
  const failed = result.checks.find((c) => c.status === "failed");
  return (
    <div
      className="mt-3 rounded-lg border border-border/70 bg-muted/30 p-3"
      data-testid={`result-${result.test}`}
      data-status={result.status}
    >
      <div className="flex flex-wrap items-center gap-2 text-sm">
        <Badge variant={done ? "default" : "secondary"}>{done ? g.passed : g.notPassed}</Badge>
        <span className="text-xs text-muted-foreground">
          {label}
          {result.latency_ms != null ? ` · ${result.latency_ms} ms` : ""}
        </span>
      </div>
      {result.message ? (
        <p className="mt-1 text-sm text-muted-foreground" dir="auto">
          {result.message}
        </p>
      ) : null}
      {!done && failed ? (
        <p className="mt-1 text-xs text-muted-foreground" dir="auto">
          {failed.message}
        </p>
      ) : null}
      {result.evidence_recorded ? (
        <p className="mt-1 text-xs font-medium text-success" data-testid="evidence-recorded">
          {g.evidence}
        </p>
      ) : null}
      {result.checks.length > 0 ? (
        <div className="mt-1">
          <Button
            type="button"
            variant="link"
            className="h-auto px-0 text-xs"
            onClick={() => setDetailOpen((v) => !v)}
          >
            {detailOpen
              ? t.integrationsAdmin.guide.showLess
              : t.integrationsAdmin.guide.showDetails}
          </Button>
          {detailOpen ? (
            <ul className="mt-1 space-y-1 text-sm">
              {result.checks.map((c, i) => (
                <li
                  key={i}
                  className="flex items-start gap-2"
                  data-check={c.name}
                  data-check-status={c.status}
                >
                  {ICON[c.status] ?? (
                    <CircleDashed className="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground" />
                  )}
                  <span dir="auto">
                    <span className="font-medium">
                      {(g.checks as Record<string, string>)[c.name] ?? c.name}
                    </span>{" "}
                    — {c.message}
                  </span>
                </li>
              ))}
            </ul>
          ) : null}
        </div>
      ) : null}
    </div>
  );
}

function TestCard({
  detail,
  test,
  onDone,
}: {
  detail: IntegrationDetail;
  test: FunctionalTest;
  onDone: () => void;
}) {
  const { t } = useAppT();
  const g = t.integrationsAdmin.guide.functional;
  const auth = useAuth();
  const email = auth.user?.email ?? "";
  const hasPending = !!detail.pending;
  const [target, setTarget] = useState<"active" | "pending">(
    hasPending && test.targets.includes("pending") ? "pending" : "active",
  );
  const initial = () => {
    const v: Record<string, string> = {};
    for (const input of test.inputs) {
      const d = input.default == null ? "" : String(input.default);
      v[input.name] = d === "{admin_email}" ? email : d;
    }
    return v;
  };
  const [values, setValues] = useState<Record<string, string>>(initial);
  const [result, setResult] = useState<FunctionalResult | null>(null);
  const [phase, setPhase] = useState<string>("");

  useEffect(() => {
    setValues((prev) => {
      const next = { ...prev };
      for (const input of test.inputs) {
        if (!next[input.name]) {
          const d = input.default == null ? "" : String(input.default);
          next[input.name] = d === "{admin_email}" ? email : d;
        }
      }
      return next;
    });
  }, [email, test.inputs]);

  const failMessage = (e: unknown) => (e instanceof ApiError ? e.message : g.failed);

  const server = useMutation({
    mutationFn: () => {
      const input: Record<string, unknown> = {};
      for (const i of test.inputs) if (values[i.name] !== "") input[i.name] = values[i.name];
      return integrationsApi.functional(detail.key, test.id, target, input);
    },
    onSuccess: (res) => {
      setResult(res.data);
      onDone();
    },
    onError: (e) => toast.error(failMessage(e)),
  });

  // ---- Reverb: the BROWSER must receive the event through a real WebSocket
  const [wsBusy, setWsBusy] = useState(false);
  async function runWebsocket() {
    const echo = getRealtimeConnection();
    const userId = auth.user?.id;
    if (!echo || !userId) {
      toast.error(g.wsNoKey);
      return;
    }
    setWsBusy(true);
    setPhase(g.wsSubscribing);
    // Dedicated channel — not the notifications private-user.{id} (already subscribed by AppShell).
    const channelName = `integration.reverb-test.${userId}`;
    let settled = false;
    const channel = echo.private(channelName);
    const finish = async (body: { nonce?: string; transport?: string; error?: string }) => {
      if (settled) return;
      settled = true;
      try {
        const r = await integrationsApi.reverbReport(body);
        setResult(r.data);
        onDone();
      } catch (e) {
        toast.error(failMessage(e));
      } finally {
        channel.stopListening(".integration.reverb_test");
        echo.leave(channelName);
        setWsBusy(false);
        setPhase("");
      }
    };
    const transport = () => {
      // pusher-js reports the transport it is really using; realtime.ts allows only ws/wss (no polling).
      const conn = (
        echo as unknown as {
          connector?: {
            pusher?: { connection?: { transport?: { name?: string }; state?: string } };
          };
        }
      ).connector?.pusher?.connection;
      const name = (conn?.transport?.name ?? "").toLowerCase();
      if (name) return name;
      // Connected with polling disabled ⇒ the socket is a WebSocket even if the name is briefly unset.
      return conn?.state === "connected" ? "ws" : "unknown";
    };
    const timer = window.setTimeout(() => void finish({ error: "timeout" }), 12_000);
    channel.listen(".integration.reverb_test", (event: { nonce?: string }) => {
      window.clearTimeout(timer);
      void finish({ nonce: event.nonce, transport: transport() });
    });
    channel.subscribed(() => {
      setPhase(g.wsPublishing);
      void integrationsApi.reverbStart().catch(async (e) => {
        window.clearTimeout(timer);
        await finish({ error: "publish_failed" });
        toast.error(failMessage(e));
      });
    });
    channel.error(() => {
      window.clearTimeout(timer);
      void finish({ error: "auth_failed" });
    });
  }

  // ---- Google: interactive consent, nothing is linked
  const google = useMutation({
    mutationFn: () => integrationsApi.googleStart(),
    onSuccess: (r) => {
      window.location.href = r.authorization_url;
    },
    onError: (e) => toast.error(failMessage(e)),
  });

  const busy = server.isPending || wsBusy || google.isPending;

  return (
    <div className="rounded-lg border border-border/60 p-3" data-testid={`functional-${test.id}`}>
      <div className="flex flex-wrap items-start justify-between gap-2">
        <h4 className="text-sm font-semibold" dir="auto">
          {test.title}
        </h4>
        {test.proves_end_to_end ? (
          <Badge variant="secondary" className="text-[10px]">
            {g.provesE2e}
          </Badge>
        ) : null}
      </div>
      {test.kind === "server" || test.kind === "attestation" ? (
        <div className="mt-3 grid gap-3 sm:grid-cols-2">
          {test.targets.length > 1 && hasPending ? (
            <div className="grid gap-1.5 sm:col-span-2">
              <Label>{g.configuration}</Label>
              <div className="flex gap-2" role="radiogroup">
                {test.targets.map((tg) => (
                  <button
                    key={tg}
                    type="button"
                    role="radio"
                    aria-checked={target === tg}
                    disabled={tg === "pending" && !hasPending}
                    data-testid={`target-${tg}`}
                    onClick={() => setTarget(tg)}
                    className={`rounded-full border px-3 py-1.5 text-sm font-medium transition-colors disabled:opacity-40 ${target === tg ? "border-primary bg-primary text-primary-foreground" : "border-border"}`}
                  >
                    {tg === "active" ? g.active : g.pending}
                  </button>
                ))}
              </div>
            </div>
          ) : null}
          {test.inputs.map((input) => (
            <div
              key={input.name}
              className={`grid gap-1.5 ${input.type === "textarea" ? "sm:col-span-2" : ""}`}
            >
              <Label htmlFor={`f-${test.id}-${input.name}`}>{input.label}</Label>
              {input.type === "textarea" ? (
                <Textarea
                  id={`f-${test.id}-${input.name}`}
                  data-testid={`input-${test.id}-${input.name}`}
                  rows={3}
                  maxLength={input.max}
                  value={values[input.name] ?? ""}
                  onChange={(e) => setValues((v) => ({ ...v, [input.name]: e.target.value }))}
                />
              ) : input.type === "select" ? (
                <select
                  id={`f-${test.id}-${input.name}`}
                  data-testid={`input-${test.id}-${input.name}`}
                  className="h-10 rounded-md border border-input bg-background px-3 text-sm"
                  value={values[input.name] ?? ""}
                  onChange={(e) => setValues((v) => ({ ...v, [input.name]: e.target.value }))}
                >
                  <option value="">—</option>
                  {(input.options ?? []).map((o) => (
                    <option key={o.value} value={o.value}>
                      {o.label}
                    </option>
                  ))}
                </select>
              ) : (
                <Input
                  id={`f-${test.id}-${input.name}`}
                  data-testid={`input-${test.id}-${input.name}`}
                  type={
                    input.type === "email" ? "email" : input.type === "number" ? "number" : "text"
                  }
                  maxLength={input.max}
                  value={values[input.name] ?? ""}
                  onChange={(e) => setValues((v) => ({ ...v, [input.name]: e.target.value }))}
                />
              )}
            </div>
          ))}
        </div>
      ) : null}

      <div className="mt-4 flex flex-wrap items-center gap-3">
        <Button
          type="button"
          variant="hero"
          size="sm"
          className="gap-1"
          disabled={busy}
          data-testid={`run-${test.id}`}
          onClick={() => {
            setResult(null);
            if (test.kind === "browser") void runWebsocket();
            else if (test.kind === "interactive") google.mutate();
            else server.mutate();
          }}
        >
          {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <Play className="h-4 w-4" />}
          {test.kind === "attestation" ? g.confirm : g.run}
        </Button>
        {phase ? <span className="text-xs text-muted-foreground">{phase}</span> : null}
        <span className="text-xs text-muted-foreground">
          {g.limit
            .replace("{n}", String(test.limit.attempts))
            .replace("{m}", String(test.limit.minutes))}
        </span>
      </div>
      {result ? (
        <ResultView
          result={result}
          label={g.targets[result.target as "active" | "pending"] ?? result.target}
        />
      ) : null}
    </div>
  );
}

/** Admin functional testing center: real tests per integration, history and the e-mail / token safety notes. */
export function FunctionalTests({
  detail,
  embedded = false,
}: {
  detail: IntegrationDetail;
  embedded?: boolean;
}) {
  const { t } = useAppT();
  const g = t.integrationsAdmin.guide.functional;
  const queryClient = useQueryClient();
  const tests = detail.functional ?? [];
  const history = useQuery({
    queryKey: ["admin", "integration", detail.key, "functional-history"],
    queryFn: () => integrationsApi.tests(detail.key),
    enabled: tests.length > 0,
  });
  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ["admin", "integration", detail.key] });
    void queryClient.invalidateQueries({ queryKey: ["admin", "integrations"] });
  };

  // Back from Google's consent screen: read the outcome the server parked and show it
  const [googleResult, setGoogleResult] = useState<FunctionalResult | null>(null);
  const [historyOpen, setHistoryOpen] = useState(false);
  useEffect(() => {
    if (detail.key !== "google_oauth" || typeof window === "undefined") return;
    const diag = new URLSearchParams(window.location.search).get("diag");
    if (!diag) return;
    window.history.replaceState(null, "", "/admin/integrations?tab=google_oauth");
    integrationsApi
      .googleResult()
      .then((r) => {
        setGoogleResult(r.data);
        refresh();
      })
      .catch(() => toast.error(g.failed));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [detail.key]);

  if (tests.length === 0) return null;
  const rows = (history.data?.data ?? []).filter((r) => r.trigger.startsWith("func")).slice(0, 8);
  const isMail = detail.key === "smtp" || detail.key === "webxceed";

  return (
    <div className="space-y-3" data-testid="functional-tests">
      {!embedded ? (
        <div>
          <h3 className="font-bold">{t.integrationsAdmin.guide.sections.functional}</h3>
          <p className="mt-1 text-sm text-muted-foreground">{g.intro}</p>
        </div>
      ) : null}
      {isMail ? (
        <Alert data-testid="mail-spam-note">
          <AlertDescription className="space-y-1 text-xs text-muted-foreground">
            <p>{g.spamNote}</p>
            <p>{g.neverAutoInbox}</p>
          </AlertDescription>
        </Alert>
      ) : null}
      {tests.map((test) => (
        <TestCard
          key={test.id}
          detail={detail}
          test={test}
          onDone={() => {
            refresh();
            void history.refetch();
          }}
        />
      ))}
      {googleResult ? <ResultView result={googleResult} label={g.targets.active} /> : null}
      {rows.length > 0 ? (
        <div data-testid="functional-history">
          <Button
            type="button"
            variant="ghost"
            size="sm"
            className="h-8 px-2 text-xs"
            onClick={() => setHistoryOpen((v) => !v)}
            data-testid="functional-history-toggle"
          >
            {historyOpen ? t.integrationsAdmin.guide.showLess : g.historyToggle}
          </Button>
          {historyOpen ? (
            <div className="mt-2 rounded-md border border-border/60 p-3">
              <h4 className="text-xs font-semibold uppercase text-muted-foreground">{g.history}</h4>
              <ul className="mt-2 space-y-1.5 text-sm">
                {rows.map((r, i) => (
                  <li key={i} className="flex flex-wrap items-center gap-2">
                    <Badge variant={r.status === "connected" ? "default" : "secondary"}>
                      {r.status === "connected" ? g.passed : g.notPassed}
                    </Badge>
                    <span>{(g.triggers as Record<string, string>)[r.trigger] ?? r.trigger}</span>
                    <span className="text-xs text-muted-foreground">
                      {r.latency_ms != null ? `${r.latency_ms} ms · ` : ""}
                      {new Date(r.created_at).toLocaleString(dateLocale())}
                    </span>
                  </li>
                ))}
              </ul>
            </div>
          ) : null}
        </div>
      ) : null}
    </div>
  );
}
