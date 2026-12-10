import { useState } from "react";
import { useMutation } from "@tanstack/react-query";
import { Check, Copy, ExternalLink, Loader2, Eye, Wand2 } from "lucide-react";
import { toast } from "sonner";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api";
import { integrationsApi, type IntegrationDetail } from "@/lib/integrations-api";
import { useAppT } from "@/lib/i18n-app";
import { useWithReauth } from "./ReauthProvider";

/** Copies text and tells the person it worked (or that the browser refused). */
export function useCopy() {
  const { t } = useAppT();
  const [done, setDone] = useState<string | null>(null);
  return {
    done,
    copy: async (id: string, text: string) => {
      try {
        await navigator.clipboard.writeText(text);
        setDone(id);
        toast.success(t.integrationsAdmin.guide.copied);
        window.setTimeout(() => setDone((d) => (d === id ? null : d)), 2000);
      } catch {
        toast.error(t.integrationsAdmin.guide.copyFailed);
      }
    },
  };
}

const TONE: Record<string, string> = {
  operational: "bg-success/15 text-success",
  connection_verified: "bg-primary/10 text-primary",
  end_to_end_pending: "bg-warning/20 text-warning-foreground",
  pending_configuration: "bg-warning/20 text-warning-foreground",
  external_setup_required: "bg-warning/20 text-warning-foreground",
  missing_credentials: "bg-warning/20 text-warning-foreground",
  not_configured: "bg-muted text-muted-foreground",
  failed: "bg-destructive/15 text-destructive",
  disabled: "bg-muted text-muted-foreground",
};

/** One-line status + optional next action (only when action is needed). */
export function GuideStatusBar({
  detail,
  compact = false,
}: {
  detail: IntegrationDetail;
  compact?: boolean;
}) {
  const { t } = useAppT();
  const g = t.integrationsAdmin.guide;
  const s = detail.status_detail;
  if (!s) return null;
  const hasPending = !!detail.pending;
  const stateLabel =
    s.state === "pending_configuration" && !hasPending
      ? g.states.configuredNotTested
      : ((g.states as Record<string, string>)[s.state] ?? s.state);
  const showAction =
    s.state !== "operational" &&
    !!s.next_action &&
    !/^No action needed\.?/i.test(s.next_action) &&
    !/^Nothing to do:/i.test(s.next_action);
  return (
    <div
      data-testid="status-detail"
      data-state={s.state}
      className={compact ? "flex flex-wrap items-center gap-2" : "space-y-1.5"}
    >
      <span
        className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${TONE[s.state] ?? "bg-muted"}`}
        data-testid="status-detail-state"
      >
        {stateLabel}
      </span>
      {showAction ? (
        <p className="text-sm text-muted-foreground" data-testid="status-next-action">
          <span className="font-medium text-foreground">{g.nextAction}: </span>
          {s.next_action}
        </p>
      ) : (
        <span className="sr-only" data-testid="status-next-action">
          {s.next_action}
        </span>
      )}
    </div>
  );
}

function CopyButton({ id, text }: { id: string; text: string }) {
  const { t } = useAppT();
  const c = useCopy();
  return (
    <Button
      type="button"
      size="sm"
      variant="outline"
      className="h-7 gap-1 px-2 text-xs"
      onClick={() => void c.copy(id, text)}
      aria-label={t.integrationsAdmin.guide.copy}
      data-testid={`copy-${id}`}
    >
      {c.done === id ? <Check className="h-3.5 w-3.5" /> : <Copy className="h-3.5 w-3.5" />}
      {c.done === id ? t.integrationsAdmin.guide.copied : t.integrationsAdmin.guide.copy}
    </Button>
  );
}

/** Compact copyable provider values + console link (no long prose). */
export function CompactCopyValues({
  detail,
  canConfigure,
}: {
  detail: IntegrationDetail;
  canConfigure: boolean;
}) {
  const { t } = useAppT();
  const g = t.integrationsAdmin.guide;
  const withReauth = useWithReauth();
  const c = useCopy();
  const guide = detail.guide;
  const [generated, setGenerated] = useState<string | null>(null);

  const generate = useMutation({
    mutationFn: (field: string) =>
      withReauth(() => integrationsApi.generateSecret(detail.key, field)),
    onSuccess: (res) => {
      setGenerated(res.value);
      toast.success(g.generatedToast);
    },
    onError: (e) => {
      if (e instanceof ApiError && e.code === "cancelled") return;
      toast.error(e instanceof ApiError ? e.message : g.generateFailed);
    },
  });
  const reveal = useMutation({
    mutationFn: (field: string) =>
      withReauth(() => integrationsApi.revealSecret(detail.key, field)),
    onSuccess: async (res, field) => {
      await c.copy(`secret-${field}`, res.value);
    },
    onError: (e) => {
      if (e instanceof ApiError && e.code === "cancelled") return;
      toast.error(e instanceof ApiError ? e.message : g.revealFailed);
    },
  });

  if (!guide) return null;
  const blocks = guide.external.filter((b) => b.values.length > 0 || b.console_url);
  if (blocks.length === 0) return null;

  // One button per destination URL (first label wins).
  const seenConsole = new Set<string>();

  return (
    <div className="space-y-2" data-testid="guide-external">
      <h3 className="text-sm font-semibold">{g.copyableTitle}</h3>
      {blocks.map((block) => {
        const consoleUrl = (block.console_url ?? "").trim();
        const showConsole =
          consoleUrl !== "" && !seenConsole.has(consoleUrl) && (seenConsole.add(consoleUrl), true);
        const label = block.console_label?.trim() || g.openConsole;
        return (
          <div key={block.id} className="space-y-1.5" data-testid={`external-${block.id}`}>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <p className="text-xs font-medium text-muted-foreground" dir="auto">
                {block.title}
              </p>
              {showConsole ? (
                <Button asChild size="sm" variant="outline" className="h-7 gap-1 text-xs">
                  <a
                    href={consoleUrl}
                    target="_blank"
                    rel="noopener noreferrer"
                    data-testid={`console-link-${block.id}`}
                  >
                    <ExternalLink className="h-3.5 w-3.5" /> {label}
                  </a>
                </Button>
              ) : null}
            </div>
            {block.values.map((v) => (
              <div
                key={v.name}
                className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border/60 bg-muted/20 px-2.5 py-1.5"
                data-testid={`value-${v.name}`}
              >
                <div className="min-w-0 flex-1">
                  <span className="text-sm font-medium" dir="ltr">
                    {v.name}
                  </span>
                  {v.value ? (
                    <code
                      className="mt-0.5 block break-all text-xs text-muted-foreground"
                      dir="ltr"
                    >
                      {v.value}
                    </code>
                  ) : v.secret_field ? (
                    <p className="mt-0.5 text-xs text-muted-foreground">{g.secretHidden}</p>
                  ) : null}
                </div>
                {v.secret_field ? (
                  <div className="flex flex-wrap gap-1.5">
                    {canConfigure && guide.generate.includes(v.secret_field) ? (
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        className="h-7 gap-1 px-2 text-xs"
                        disabled={generate.isPending}
                        onClick={() => generate.mutate(v.secret_field!)}
                        data-testid="generate-secret"
                      >
                        {generate.isPending ? (
                          <Loader2 className="h-3.5 w-3.5 animate-spin" />
                        ) : (
                          <Wand2 className="h-3.5 w-3.5" />
                        )}
                        {g.generate}
                      </Button>
                    ) : null}
                    {canConfigure ? (
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        className="h-7 gap-1 px-2 text-xs"
                        disabled={reveal.isPending}
                        onClick={() => reveal.mutate(v.secret_field!)}
                        data-testid="reveal-secret"
                      >
                        {reveal.isPending ? (
                          <Loader2 className="h-3.5 w-3.5 animate-spin" />
                        ) : (
                          <Eye className="h-3.5 w-3.5" />
                        )}
                        {g.copySecret}
                      </Button>
                    ) : null}
                  </div>
                ) : v.copy && v.value ? (
                  <CopyButton id={`${block.id}-${v.name}`} text={v.value} />
                ) : null}
              </div>
            ))}
          </div>
        );
      })}
      {generated ? (
        <Alert data-testid="generated-token">
          <AlertTitle>{g.generatedTitle}</AlertTitle>
          <AlertDescription>
            <p className="text-xs">{g.generatedHelp}</p>
            <code className="mt-2 block break-all rounded bg-muted p-2 text-xs" dir="ltr">
              {generated}
            </code>
            <div className="mt-2 flex gap-2">
              <CopyButton id="generated" text={generated} />
              <Button type="button" size="sm" variant="ghost" onClick={() => setGenerated(null)}>
                {g.hide}
              </Button>
            </div>
          </AlertDescription>
        </Alert>
      ) : null}
    </div>
  );
}

/** Short setup help: 3–5 steps + docs on demand. */
export function SetupHelp({ detail }: { detail: IntegrationDetail }) {
  const { t } = useAppT();
  const g = t.integrationsAdmin.guide;
  const guide = detail.guide;
  const [more, setMore] = useState(false);
  if (!guide) return null;

  const primary = [
    ...guide.internal_steps.slice(0, 3),
    ...guide.external.flatMap((b) => b.navigation).slice(0, 2),
  ].slice(0, 5);
  const extra = [
    ...guide.internal_steps.slice(3),
    ...guide.external.flatMap((b) => [...b.navigation.slice(2), ...b.steps, ...b.verify]),
    ...guide.verification,
  ];
  // Skip docs that duplicate a console destination already shown above.
  const consoleUrls = new Set(
    guide.external.map((b) => (b.console_url ?? "").trim()).filter(Boolean),
  );
  const docs: { title: string; url: string }[] = [];
  const seenDocs = new Set<string>();
  for (const b of guide.external) {
    const url = (b.docs_url ?? "").trim();
    if (!url || consoleUrls.has(url) || seenDocs.has(url)) continue;
    seenDocs.add(url);
    docs.push({ title: b.title, url });
  }
  const metaDocs = (detail.meta.documentation ?? "").trim();
  if (metaDocs && !consoleUrls.has(metaDocs) && !seenDocs.has(metaDocs)) {
    docs.push({ title: t.integrationsAdmin.labels.docs, url: metaDocs });
  }

  return (
    <div className="space-y-3" data-testid="guide-internal">
      {guide.credentials.length > 0 ? (
        <ul className="space-y-1.5 text-sm" data-testid="guide-credentials">
          {guide.credentials
            .filter((c) => c.required || c.where)
            .slice(0, 6)
            .map((c) => (
              <li key={c.field} data-testid={`cred-${c.field}`}>
                <span className="font-medium">
                  {t.integrationsAdmin.fields[`${detail.key}.${c.field}`] ?? c.label}
                </span>
                {c.required ? (
                  <Badge variant="secondary" className="ms-1 text-[10px]">
                    {g.required}
                  </Badge>
                ) : null}
                {c.where ? (
                  <span className="mt-0.5 block text-xs text-muted-foreground" dir="auto">
                    {c.where}
                  </span>
                ) : null}
                {c.env_var ? (
                  <code
                    className="mt-0.5 block font-mono text-[10px] text-muted-foreground"
                    dir="ltr"
                  >
                    {c.env_var}
                  </code>
                ) : null}
              </li>
            ))}
        </ul>
      ) : null}

      {primary.length > 0 ? (
        <ol className="list-decimal space-y-1 ps-5 text-sm">
          {primary.map((step, i) => (
            <li key={i} dir="auto">
              {step}
            </li>
          ))}
        </ol>
      ) : (
        <p className="text-sm text-muted-foreground">{g.noExternal}</p>
      )}

      {docs.length > 0 ? (
        <div className="flex flex-wrap gap-2">
          {docs.map((d) => (
            <Button key={d.url} asChild size="sm" variant="outline" className="h-7 gap-1 text-xs">
              <a href={d.url} target="_blank" rel="noopener noreferrer">
                <ExternalLink className="h-3.5 w-3.5" /> {d.title}
              </a>
            </Button>
          ))}
        </div>
      ) : null}

      {extra.length > 0 ? (
        <div>
          <Button
            type="button"
            variant="link"
            className="h-auto px-0 text-xs"
            onClick={() => setMore((v) => !v)}
            data-testid="show-more-steps"
          >
            {more ? g.showLess : g.showMore}
          </Button>
          {more ? (
            <ol className="mt-1 list-decimal space-y-1 ps-5 text-sm text-muted-foreground">
              {extra.map((step, i) => (
                <li key={i} dir="auto">
                  {step}
                </li>
              ))}
            </ol>
          ) : null}
        </div>
      ) : null}
    </div>
  );
}

/** @deprecated kept for any residual imports — prefer CompactCopyValues / SetupHelp */
export function GuideInternal({ detail }: { detail: IntegrationDetail; embedded?: boolean }) {
  return <SetupHelp detail={detail} />;
}

/** @deprecated kept for any residual imports */
export function GuideExternal({
  detail,
  canConfigure,
}: {
  detail: IntegrationDetail;
  canConfigure: boolean;
  embedded?: boolean;
}) {
  return <CompactCopyValues detail={detail} canConfigure={canConfigure} />;
}
