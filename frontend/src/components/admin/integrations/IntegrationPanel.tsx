import { useEffect, useMemo, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import {
  AlertTriangle,
  CheckCircle2,
  CircleDashed,
  Cloud,
  FlaskConical,
  HardDrive,
  Loader2,
  KeyRound,
  Mail,
  MessageCircle,
  Video,
  Plug,
  Radio,
  Send,
  SlidersHorizontal,
  Sparkles,
  CreditCard,
  Calendar,
  Bot,
  XCircle,
} from "lucide-react";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import {
  Accordion,
  AccordionContent,
  AccordionItem,
  AccordionTrigger,
} from "@/components/ui/accordion";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Switch } from "@/components/ui/switch";
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/components/ui/alert-dialog";
import { ApiError } from "@/lib/api";
import { dateLocale } from "@/lib/i18n-lang";
import { useAppT } from "@/lib/i18n-app";
import {
  integrationsApi,
  type IntegrationFieldDef,
  type IntegrationHealth,
  type RequiredAction,
  type TestOutcome,
} from "@/lib/integrations-api";
import { CompactCopyValues, GuideStatusBar, SetupHelp } from "./GuidePanel";
import { FunctionalTests } from "./FunctionalTests";
import { EnvironmentsPanel } from "./EnvironmentsPanel";
import { isAdvancedField, SchemaForm, type SchemaFormState } from "./SchemaForm";
import { ConfigSummaryBar } from "./FieldStatus";
import { useWithReauth } from "./ReauthProvider";

const ICONS: Record<string, typeof Plug> = {
  sparkles: Sparkles,
  bot: Bot,
  sliders: SlidersHorizontal,
  key: KeyRound,
  calendar: Calendar,
  "hard-drive": HardDrive,
  mail: Mail,
  send: Send,
  radio: Radio,
  "message-circle": MessageCircle,
  video: Video,
  cloud: Cloud,
  "credit-card": CreditCard,
  flask: FlaskConical,
};

export const providerIcon = (name: string) => ICONS[name] ?? Plug;

export function statusTone(status: string): "ok" | "warn" | "bad" | "muted" {
  if (status === "connected") return "ok";
  if (
    [
      "restart_required",
      "external_setup_required",
      "reauthorization_required",
      "stale",
      "degraded",
      "not_tested",
    ].includes(status)
  )
    return "warn";
  if (
    [
      "invalid_credentials",
      "permission_denied",
      "rate_limited",
      "quota_exceeded",
      "provider_unavailable",
      "timeout",
      "network_error",
    ].includes(status)
  )
    return "bad";
  return "muted";
}

export function StatusBadge({ status, stale }: { status: string; stale?: boolean }) {
  const { t } = useAppT();
  const tone = statusTone(status);
  const cls =
    tone === "ok"
      ? "border-success/30 bg-success/10 text-success"
      : tone === "warn"
        ? "border-warning/40 bg-warning/10 text-warning-foreground"
        : tone === "bad"
          ? "border-destructive/30 bg-destructive/10 text-destructive"
          : "border-border bg-muted text-muted-foreground";
  return (
    <Badge
      variant="outline"
      className={`gap-1 ${cls}`}
      data-testid="status-badge"
      data-status={status}
    >
      {tone === "ok" ? (
        <CheckCircle2 className="h-3 w-3" />
      ) : tone === "bad" ? (
        <XCircle className="h-3 w-3" />
      ) : tone === "warn" ? (
        <AlertTriangle className="h-3 w-3" />
      ) : (
        <CircleDashed className="h-3 w-3" />
      )}
      {t.integrationsAdmin.status[status] ?? status}
      {stale ? ` · ${t.integrationsAdmin.status.stale}` : ""}
    </Badge>
  );
}

function when(iso: string | null | undefined, never: string) {
  if (!iso) return never;
  return new Date(iso).toLocaleString(dateLocale(), { dateStyle: "medium", timeStyle: "short" });
}

type Props = { integrationKey: string; permissions: string[]; encryptionAvailable: boolean };

export function IntegrationPanel({ integrationKey, permissions, encryptionAvailable }: Props) {
  const { t } = useAppT();
  const a = t.integrationsAdmin;
  const g = a.guide;
  const queryClient = useQueryClient();
  const withReauth = useWithReauth();
  const can = (p: string) => permissions.includes(p);

  const detailQuery = useQuery({
    queryKey: ["admin", "integration", integrationKey],
    queryFn: () => integrationsApi.detail(integrationKey),
    staleTime: 0,
  });
  const versionsQuery = useQuery({
    queryKey: ["admin", "integration", integrationKey, "versions"],
    queryFn: () => integrationsApi.versions(integrationKey),
  });
  const errorsQuery = useQuery({
    queryKey: ["admin", "integration", integrationKey, "errors"],
    queryFn: () => integrationsApi.errors(integrationKey),
  });

  const detail = detailQuery.data?.data;
  const [state, setState] = useState<SchemaFormState>({ values: {}, secrets: {}, clear: {} });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [outcome, setOutcome] = useState<TestOutcome | null>(null);
  const [sendTestEmail, setSendTestEmail] = useState(false);
  const [approveUntested, setApproveUntested] = useState(false);
  const [clearTarget, setClearTarget] = useState<IntegrationFieldDef | null>(null);
  const [actions, setActions] = useState<RequiredAction[]>([]);
  const [showOutcomeDetail, setShowOutcomeDetail] = useState(false);
  const [envTab, setEnvTab] = useState<string>("");

  useEffect(() => {
    if (!detail) return;
    const values: Record<string, unknown> = {};
    for (const f of detail.fields) {
      if (f.sensitive) continue;
      values[f.name] = detail.pending?.values?.[f.name] ?? f.value ?? "";
    }
    setState({ values, secrets: {}, clear: {} });
    setErrors({});
  }, [detail]);

  const refresh = async () => {
    await queryClient.invalidateQueries({ queryKey: ["admin", "integration", integrationKey] });
    await queryClient.invalidateQueries({ queryKey: ["admin", "integrations"] });
  };

  const changedFields = useMemo(() => {
    if (!detail) return {} as Record<string, unknown>;
    const out: Record<string, unknown> = {};
    for (const f of detail.fields) {
      if (!f.editable || f.type === "readonly") continue;
      if (f.sensitive) {
        if ((state.secrets[f.name] ?? "") !== "") out[f.name] = state.secrets[f.name];
        continue;
      }
      const base = detail.pending?.values?.[f.name] ?? f.value ?? "";
      if (JSON.stringify(state.values[f.name] ?? "") !== JSON.stringify(base))
        out[f.name] = state.values[f.name];
    }
    return out;
  }, [detail, state]);
  const clearList = Object.keys(state.clear).filter((k) => state.clear[k]);
  const dirty = Object.keys(changedFields).length > 0 || clearList.length > 0;

  function describeError(cause: unknown): string {
    if (cause instanceof ApiError) {
      if (cause.status === 409) return a.messages.conflict;
      if (cause.status === 429) return a.messages.rateLimited;
      if (cause.status === 403) return a.messages.forbidden;
      if (cause.status === 422 && cause.errors) {
        setErrors(cause.errors);
        return a.messages.validation;
      }
      return cause.message;
    }
    return a.messages.testFailed;
  }

  const save = useMutation({
    mutationFn: () =>
      withReauth(() =>
        integrationsApi.savePending(integrationKey, {
          fields: changedFields,
          clear: clearList,
          confirm_clear: clearList.length > 0,
          lock_version: detail?.config.lock_version,
        }),
      ),
    onSuccess: async () => {
      setState((s) => ({ ...s, secrets: {}, clear: {} }));
      toast.success(a.messages.saved);
      setOutcome(null);
      await refresh();
    },
    onError: (cause) => {
      if (cause instanceof ApiError && cause.code === "cancelled") return;
      toast.error(describeError(cause));
    },
  });

  const test = useMutation({
    mutationFn: (target: "active" | "pending") =>
      integrationsApi.test(integrationKey, target, sendTestEmail),
    onSuccess: async (res) => {
      setOutcome(res.data);
      setShowOutcomeDetail(false);
      if (res.data.status === "connected") toast.success(a.messages.tested);
      else toast.error(a.messages.testFailed);
      await refresh();
      await queryClient.invalidateQueries({
        queryKey: ["admin", "integration", integrationKey, "errors"],
      });
    },
    onError: (cause) => toast.error(describeError(cause)),
  });

  const activate = useMutation({
    mutationFn: () =>
      withReauth(() =>
        integrationsApi.activate(
          integrationKey,
          detail!.pending!.id,
          approveUntested,
          detail?.config.lock_version,
        ),
      ),
    onSuccess: async (res) => {
      setActions(res.required_actions);
      setApproveUntested(false);
      toast.success(a.messages.activated);
      await refresh();
      await queryClient.invalidateQueries({
        queryKey: ["admin", "integration", integrationKey, "versions"],
      });
    },
    onError: (cause) => {
      if (cause instanceof ApiError && cause.code === "cancelled") return;
      toast.error(describeError(cause));
    },
  });

  const toggle = useMutation({
    mutationFn: (enabled: boolean) =>
      withReauth(() =>
        integrationsApi.setEnabled(integrationKey, enabled, detail?.config.lock_version),
      ),
    onSuccess: async (_res, enabled) => {
      toast.success(enabled ? a.messages.enabled : a.messages.disabled);
      await refresh();
    },
    onError: (cause) => {
      if (cause instanceof ApiError && cause.code === "cancelled") return;
      toast.error(describeError(cause));
    },
  });

  const rollback = useMutation({
    mutationFn: (versionId: number) =>
      withReauth(() =>
        integrationsApi.rollback(integrationKey, versionId, detail?.config.lock_version),
      ),
    onSuccess: async () => {
      toast.success(a.messages.restored);
      await refresh();
      await queryClient.invalidateQueries({
        queryKey: ["admin", "integration", integrationKey, "versions"],
      });
    },
    onError: (cause) => {
      if (cause instanceof ApiError && cause.code === "cancelled") return;
      toast.error(describeError(cause));
    },
  });

  const revoke = useMutation({
    mutationFn: (versionId: number) =>
      withReauth(() => integrationsApi.revoke(integrationKey, versionId)),
    onSuccess: async () => {
      toast.success(a.messages.revoked);
      await queryClient.invalidateQueries({
        queryKey: ["admin", "integration", integrationKey, "versions"],
      });
    },
    onError: (cause) => {
      if (cause instanceof ApiError && cause.code === "cancelled") return;
      toast.error(describeError(cause));
    },
  });

  if (detailQuery.isLoading) {
    return (
      <div
        className="flex items-center gap-2 py-12 text-sm text-muted-foreground"
        data-testid="integration-loading"
      >
        <Loader2 className="h-4 w-4 animate-spin" /> {a.loading}
      </div>
    );
  }
  if (detailQuery.isError || !detail) {
    return (
      <Alert variant="destructive" data-testid="integration-error">
        <AlertTitle>{a.loadFailed}</AlertTitle>
        <AlertDescription>
          <Button
            variant="outline"
            size="sm"
            className="mt-2"
            onClick={() => void detailQuery.refetch()}
          >
            {a.buttons.refresh}
          </Button>
        </AlertDescription>
      </Alert>
    );
  }

  const meta = detail.meta;
  const Icon = providerIcon(meta.icon);
  const name = a.providers[integrationKey]?.name ?? meta.name;
  const description = a.providers[integrationKey]?.description ?? meta.description;
  const health: IntegrationHealth = detail.health;
  const pending = detail.pending;
  // while one environment tab is open, the other environment's credential fields are hidden (they stay saved)
  const envList = detail.environments ?? [];
  const activeEnv = envList.find((e) => e.id === envTab) ?? envList.find((e) => e.selected) ?? envList[0];
  const otherEnvGroups = envList.filter((e) => e.id !== activeEnv?.id).flatMap((e) => e.groups);
  const never = a.labels.never;
  const pendingActions = pending?.required_actions ?? [];
  const scopeDisabled = meta.status === "disabled" || meta.status === "unsupported";
  const editable =
    !scopeDisabled &&
    detail.fields.some((f) => f.editable && f.type !== "readonly");
  const mayConfigure = can("integrations.configure") && editable;
  const hasAdvanced = detail.fields.some((f) => isAdvancedField(f));
  const hasEssential = detail.fields.some(
    (f) => !isAdvancedField(f) && (f.editable || f.type === "readonly"),
  );
  const hasCopyValues = (detail.guide?.external ?? []).some(
    (b) => b.values.length > 0 || b.console_url,
  );
  const checkRows = outcome?.checks?.length ? outcome.checks : health.checks;
  const dependsOnOauth =
    integrationKey === "google_calendar" || integrationKey === "google_drive";

  return (
    <div className="space-y-4" data-testid={`integration-panel-${integrationKey}`}>
      {/* Compact header */}
      <div
        className="flex flex-wrap items-start justify-between gap-3"
        data-testid="integration-summary"
      >
        <div className="flex min-w-0 flex-1 items-start gap-3">
          <span className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-gradient-brand text-primary-foreground">
            <Icon className="h-4 w-4" />
          </span>
          <div className="min-w-0 flex-1 space-y-1">
            <h2 className="font-display text-lg font-bold leading-tight" data-testid="integration-name">
              {name}
            </h2>
            <p className="text-sm text-muted-foreground" dir="auto">
              {detail.guide?.purpose ?? description}
            </p>
            <GuideStatusBar detail={detail} compact />
          </div>
        </div>
        {meta.supports_enable && !scopeDisabled ? (
          <label className="flex items-center gap-2 text-sm font-medium">
            {a.labels.enabled}
            <Switch
              checked={detail.config.enabled}
              disabled={!can("integrations.activate") || toggle.isPending}
              onCheckedChange={(c) => toggle.mutate(c)}
              data-testid="enabled-switch"
            />
          </label>
        ) : null}
      </div>

      {scopeDisabled ? (
        <Alert data-testid="payments-disabled-note">
          <AlertDescription className="text-sm">{g.paymentsPending}</AlertDescription>
        </Alert>
      ) : null}

      {!encryptionAvailable && editable ? (
        <Alert variant="destructive" data-testid="encryption-missing">
          <AlertTriangle className="h-4 w-4" />
          <AlertDescription>{a.encryptionMissing}</AlertDescription>
        </Alert>
      ) : null}

      {pending ? (
        <p className="text-xs text-muted-foreground" data-testid="pending-banner">
          {a.labels.pendingBanner} ({a.labels.version} {pending.version}
          {pending.test_status
            ? ` · ${a.status[pending.test_status] ?? pending.test_status}`
            : ` · ${a.labels.notTestedYet}`}
          )
        </p>
      ) : null}

      {!scopeDisabled && editable ? (
        <ConfigSummaryBar
          summary={detail.config_summary}
          fields={detail.fields}
          state={state}
          pendingValues={pending?.values}
          connectionLabel={a.status[health.status] ?? health.status}
        />
      ) : null}

      {/* Independent environments (test / live), only for providers that declare them */}
      {!scopeDisabled && (detail.environments?.length ?? 0) > 0 ? (
        <EnvironmentsPanel
          detail={detail}
          tab={envTab || (detail.environments!.find((e) => e.selected) ?? detail.environments![0]).id}
          onTab={setEnvTab}
          canTest={can("integrations.test")}
        />
      ) : null}

      {/* Main form */}
      {!scopeDisabled && hasEssential ? (
        <div className="rounded-lg border border-border/60 p-3" data-testid="section-setup-talimi">
          <SchemaForm
            integrationKey={integrationKey}
            fields={detail.fields}
            hiddenGroups={otherEnvGroups}
            state={state}
            onChange={setState}
            errors={errors}
            disabled={!mayConfigure || save.isPending}
            onRequestClear={setClearTarget}
            groupsFilter="essential"
            pendingValues={pending?.values}
          />
        </div>
      ) : null}

      {!scopeDisabled && dependsOnOauth && detail.dependencies.length > 0 ? (
        <div className="flex flex-wrap items-center gap-2 text-sm" data-testid="dependencies">
          <span className="text-muted-foreground">{a.labels.dependencies}:</span>
          {detail.dependencies.map((d) => (
            <span key={d.key} className="flex items-center gap-1">
              {a.providers[d.key]?.name ?? d.name} <StatusBadge status={d.status} />
            </span>
          ))}
        </div>
      ) : null}

      {/* Status bar already names missing credentials; keep a hook for e2e without a second list. */}
      {!scopeDisabled && detail.missing_required.length > 0 ? (
        <span className="sr-only" data-testid="missing-required">
          {detail.missing_required.join(", ")}
        </span>
      ) : null}

      {/* Copyable values */}
      {!scopeDisabled && hasCopyValues ? (
        <CompactCopyValues detail={detail} canConfigure={mayConfigure} />
      ) : null}

      {/* Smart actions */}
      {!scopeDisabled ? (
        <div
          className="flex flex-wrap items-center gap-2"
          data-testid="quick-actions"
        >
          {mayConfigure ? (
            <Button
              variant="brand"
              size="sm"
              disabled={!dirty || save.isPending || !encryptionAvailable}
              onClick={() => save.mutate()}
              data-testid="save-pending"
            >
              {save.isPending ? a.buttons.saving : a.buttons.save}
            </Button>
          ) : null}
          {dirty ? (
            <Button variant="ghost" size="sm" onClick={() => void detailQuery.refetch()}>
              {a.buttons.reset}
            </Button>
          ) : null}
          {meta.supports_test && can("integrations.test") && detail.config.enabled ? (
            <>
              {pending ? (
                <Button
                  variant="outline"
                  size="sm"
                  disabled={test.isPending || dirty}
                  onClick={() => test.mutate("pending")}
                  data-testid="test-pending"
                >
                  {test.isPending ? a.buttons.testing : g.actions.testPending}
                </Button>
              ) : null}
              <Button
                variant="outline"
                size="sm"
                disabled={test.isPending || dirty}
                onClick={() => test.mutate("active")}
                data-testid="test-active"
              >
                {g.actions.testActive}
              </Button>
            </>
          ) : null}
          {pending && can("integrations.activate") && detail.config.enabled ? (
            <Button
              variant="hero"
              size="sm"
              disabled={activate.isPending || dirty}
              onClick={() => activate.mutate()}
              data-testid="activate"
            >
              {activate.isPending ? a.buttons.activating : g.actions.activate}
            </Button>
          ) : null}
          {meta.supports_test_email && can("integrations.test") ? (
            <label className="flex items-center gap-2 text-xs">
              <Checkbox
                checked={sendTestEmail}
                onCheckedChange={(c) => setSendTestEmail(Boolean(c))}
                data-testid="send-test-email"
              />
              {a.labels.sendTestEmail}
            </label>
          ) : null}
          {pending &&
          pending.test_status !== "connected" &&
          can("integrations.activate") ? (
            <label className="flex items-center gap-2 text-xs" data-testid="approve-untested-row">
              <Checkbox
                checked={approveUntested}
                onCheckedChange={(c) => setApproveUntested(Boolean(c))}
                data-testid="approve-untested"
              />
              {a.labels.approveUntested}
            </label>
          ) : null}
        </div>
      ) : null}

      {outcome ? (
        <div className="rounded-lg border border-border/60 p-3" data-testid="test-outcome">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <StatusBadge status={outcome.status} />
            <Button
              type="button"
              variant="link"
              className="h-auto px-0 text-xs"
              onClick={() => setShowOutcomeDetail((v) => !v)}
            >
              {showOutcomeDetail ? g.showLess : g.showDetails}
            </Button>
          </div>
          {outcome.message ? (
            <p className="mt-1 text-sm text-muted-foreground">{outcome.message}</p>
          ) : null}
          {showOutcomeDetail ? (
            <ul className="mt-2 space-y-1 text-sm">
              {outcome.checks.map((c, i) => (
                <li key={i} className="flex items-start gap-2">
                  {c.status === "ok" ? (
                    <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-success" />
                  ) : c.status === "failed" ? (
                    <XCircle className="mt-0.5 h-4 w-4 shrink-0 text-destructive" />
                  ) : (
                    <CircleDashed className="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground" />
                  )}
                  <span>
                    <span className="font-medium">{c.name}</span> — {c.message}
                  </span>
                </li>
              ))}
            </ul>
          ) : null}
        </div>
      ) : null}

      {/* Functional testing — compact, only when the provider declares tests */}
      {!scopeDisabled && can("integrations.test") && (detail.functional?.length ?? 0) > 0 ? (
        <div
          className="rounded-lg border border-border/60 p-3"
          data-testid="section-functional"
        >
          <h3 className="mb-2 text-sm font-semibold">{g.sections.functional}</h3>
          <FunctionalTests detail={detail} embedded />
        </div>
      ) : null}

      {/* Three optional sections — all collapsed */}
      <Accordion
        type="multiple"
        defaultValue={[]}
        className="rounded-lg border border-border/60 px-3"
        data-testid="integration-sections"
      >
        <AccordionItem value="help" data-testid="section-help">
          <AccordionTrigger className="py-3 text-sm">{g.sections.help}</AccordionTrigger>
          <AccordionContent>
            <SetupHelp detail={detail} />
          </AccordionContent>
        </AccordionItem>

        <AccordionItem value="advanced" data-testid="section-advanced">
          <AccordionTrigger className="py-3 text-sm">{g.sections.advanced}</AccordionTrigger>
          <AccordionContent>
            {hasAdvanced && editable ? (
              <div className="mb-3" data-testid="advanced-fields">
                <SchemaForm
                  integrationKey={integrationKey}
                  fields={detail.fields}
                  state={state}
                  onChange={setState}
                  errors={errors}
                  disabled={!mayConfigure || save.isPending}
                  onRequestClear={setClearTarget}
                  groupsFilter="advanced"
                  pendingValues={pending?.values}
                />
              </div>
            ) : (
              <p className="text-sm text-muted-foreground">{g.helpers.noAdvanced}</p>
            )}
            <dl className="mt-2 grid gap-2 text-sm sm:grid-cols-2">
              <div className="rounded-md bg-muted/40 px-2.5 py-1.5">
                <dt className="text-[10px] font-semibold uppercase text-muted-foreground">
                  {a.labels.source}
                </dt>
                <dd className="mt-0.5 font-medium">
                  {a.source[detail.config.source] ?? detail.config.source}
                </dd>
              </div>
              <div className="rounded-md bg-muted/40 px-2.5 py-1.5">
                <dt className="text-[10px] font-semibold uppercase text-muted-foreground">
                  {a.labels.active}
                </dt>
                <dd className="mt-0.5 font-medium">
                  {detail.config.active_version
                    ? `${a.labels.version} ${detail.config.active_version}`
                    : a.labels.none}
                </dd>
              </div>
            </dl>
            {(detail.guide?.scopes?.length ?? 0) > 0 ? (
              <ul className="mt-2 list-disc space-y-1 ps-5 text-xs text-muted-foreground">
                {detail.guide!.scopes.map((s) => (
                  <li key={s} dir="auto">
                    {s}
                  </li>
                ))}
              </ul>
            ) : null}
          </AccordionContent>
        </AccordionItem>

        <AccordionItem value="activity" data-testid="section-activity">
          <AccordionTrigger className="py-3 text-sm">{g.sections.activity}</AccordionTrigger>
          <AccordionContent>
            <div className="space-y-4">
              {[...actions, ...pendingActions].length > 0 ? (
                <div data-testid="required-actions">
                  <h4 className="mb-2 text-xs font-semibold uppercase text-muted-foreground">
                    {a.labels.requiredActions}
                  </h4>
                  <ul className="list-disc space-y-1 ps-5 text-sm">
                    {[...actions, ...pendingActions].map((act, i) => (
                      <li key={i}>
                        <strong>{a.actionType[act.type] ?? act.type}:</strong> {act.message}
                      </li>
                    ))}
                  </ul>
                </div>
              ) : null}
              <div data-testid="section-history">
                <h4 className="mb-2 text-xs font-semibold uppercase text-muted-foreground">
                  {g.sections.history}
                </h4>
                <div data-testid="versions">
                  {(versionsQuery.data?.data ?? []).length === 0 ? (
                    <p className="text-sm text-muted-foreground">{a.labels.noVersions}</p>
                  ) : (
                    <div className="overflow-x-auto">
                      <table className="w-full min-w-[28rem] text-start text-sm">
                        <thead>
                          <tr className="border-b border-border text-xs text-muted-foreground">
                            <th className="py-1.5 pe-2 text-start font-medium">{a.labels.version}</th>
                            <th className="py-1.5 pe-2 text-start font-medium">
                              {a.labels.filterStatus}
                            </th>
                            <th className="py-1.5 text-start font-medium" />
                          </tr>
                        </thead>
                        <tbody>
                          {versionsQuery.data!.data.map((v) => (
                            <tr
                              key={v.id}
                              className="border-b border-border/50 align-top"
                              data-testid={`version-${v.version}`}
                            >
                              <td className="py-1.5 pe-2 font-medium">
                                {v.version}
                                <div className="text-[11px] font-normal text-muted-foreground">
                                  {when(v.created_at, never)}
                                </div>
                              </td>
                              <td className="py-1.5 pe-2">
                                {a.versionStatus[v.status] ?? v.status}
                              </td>
                              <td className="py-1.5">
                                <div className="flex flex-wrap gap-1">
                                  {v.restorable && can("integrations.rollback") ? (
                                    <Button
                                      size="sm"
                                      variant="outline"
                                      disabled={rollback.isPending}
                                      onClick={() => rollback.mutate(v.id)}
                                      data-testid={`rollback-${v.version}`}
                                    >
                                      {a.buttons.rollback}
                                    </Button>
                                  ) : null}
                                  {v.status !== "active" &&
                                  v.status !== "revoked" &&
                                  v.secrets_retained &&
                                  can("integrations.rollback") ? (
                                    <Button
                                      size="sm"
                                      variant="ghost"
                                      className="text-destructive"
                                      disabled={revoke.isPending}
                                      onClick={() => revoke.mutate(v.id)}
                                    >
                                      {a.buttons.revoke}
                                    </Button>
                                  ) : null}
                                </div>
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </div>
              </div>

              <div data-testid="section-errors">
                <h4 className="mb-2 text-xs font-semibold uppercase text-muted-foreground">
                  {g.sections.errors}
                </h4>
                <div data-testid="errors">
                  {(errorsQuery.data?.data ?? []).length === 0 ? (
                    <p className="text-sm text-muted-foreground">{a.labels.noErrors}</p>
                  ) : (
                    <ul className="space-y-2 text-sm">
                      {errorsQuery.data!.data.map((e) => (
                        <li key={e.reference} className="rounded-md border border-border/60 p-2">
                          <div className="flex flex-wrap items-center gap-2">
                            <Badge variant="outline">{e.category}</Badge>
                            <span className="text-xs text-muted-foreground">
                              {when(e.last_seen_at, never)}
                            </span>
                          </div>
                          <p className="mt-1">{e.message}</p>
                          {e.resolution ? (
                            <p className="mt-1 text-xs text-muted-foreground">
                              {a.labels.suggestion}: {e.resolution}
                            </p>
                          ) : null}
                        </li>
                      ))}
                    </ul>
                  )}
                </div>
              </div>

              <div data-testid="section-troubleshooting">
                <h4 className="mb-2 text-xs font-semibold uppercase text-muted-foreground">
                  {g.sections.troubleshooting}
                </h4>
                {checkRows.length > 0 ? (
                  <ul className="space-y-1 text-sm" data-testid="troubleshooting-checks">
                    {checkRows.map((c, i) => (
                      <li key={i} className="flex items-start gap-2">
                        {c.status === "ok" ? (
                          <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-success" />
                        ) : c.status === "failed" ? (
                          <XCircle className="mt-0.5 h-4 w-4 shrink-0 text-destructive" />
                        ) : (
                          <CircleDashed className="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground" />
                        )}
                        <span>
                          <span className="font-medium">{c.name}</span> — {c.message}
                        </span>
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p className="text-sm text-muted-foreground">{a.labels.noErrors}</p>
                )}
                <dl className="mt-3 grid gap-2 text-xs text-muted-foreground sm:grid-cols-2">
                  <div>
                    {a.labels.lastTested}: {when(health.last_tested_at, never)}
                  </div>
                  <div>
                    {a.labels.lastSuccess}: {when(health.last_success_at, never)}
                  </div>
                  <div>
                    {a.labels.lastFailure}: {when(health.last_failure_at, never)}
                  </div>
                  <div>
                    {a.labels.updatedBy}: {detail.config.updated_by ?? a.labels.none}
                  </div>
                </dl>
              </div>
            </div>
          </AccordionContent>
        </AccordionItem>
      </Accordion>

      <AlertDialog
        open={clearTarget !== null}
        onOpenChange={(o) => (!o ? setClearTarget(null) : undefined)}
      >
        <AlertDialogContent data-testid="clear-dialog">
          <AlertDialogHeader>
            <AlertDialogTitle>{a.labels.clearConfirmTitle}</AlertDialogTitle>
            <AlertDialogDescription>{a.labels.clearConfirmBody}</AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{a.buttons.cancel}</AlertDialogCancel>
            <AlertDialogAction
              data-testid="clear-confirm"
              onClick={() => {
                if (clearTarget)
                  setState((s) => ({
                    ...s,
                    clear: { ...s.clear, [clearTarget.name]: true },
                    secrets: { ...s.secrets, [clearTarget.name]: "" },
                  }));
                setClearTarget(null);
              }}
            >
              {a.buttons.confirm}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  );
}
