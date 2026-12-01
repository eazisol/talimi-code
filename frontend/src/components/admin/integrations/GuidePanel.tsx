import { useState } from "react";
import { useMutation } from "@tanstack/react-query";
import { Check, Copy, ExternalLink, KeyRound, Loader2, Eye, Wand2 } from "lucide-react";
import { toast } from "sonner";
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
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

/** The nine-state status plus the exact next action (never a generic error). */
export function GuideStatusBar({ detail }: { detail: IntegrationDetail }) {
  const { t } = useAppT();
  const g = t.integrationsAdmin.guide;
  const s = detail.status_detail;
  if (!s) return null;
  return (
    <Alert data-testid="status-detail" data-state={s.state} className="border-border/70">
      <AlertTitle className="flex flex-wrap items-center gap-2">
        {g.sections.requiredActions}
        <span
          className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${TONE[s.state] ?? "bg-muted"}`}
          data-testid="status-detail-state"
        >
          {(g.states as Record<string, string>)[s.state] ?? s.state}
        </span>
      </AlertTitle>
      <AlertDescription className="mt-1">
        <p data-testid="status-next-action">{s.next_action}</p>
      </AlertDescription>
    </Alert>
  );
}

function CopyButton({ id, text, label }: { id: string; text: string; label?: string }) {
  const { t } = useAppT();
  const c = useCopy();
  return (
    <Button
      type="button"
      size="sm"
      variant="outline"
      className="h-7 gap-1 px-2 text-xs"
      onClick={() => void c.copy(id, text)}
      aria-label={label ?? t.integrationsAdmin.guide.copy}
      data-testid={`copy-${id}`}
    >
      {c.done === id ? <Check className="h-3.5 w-3.5" /> : <Copy className="h-3.5 w-3.5" />}
      {c.done === id ? t.integrationsAdmin.guide.copied : t.integrationsAdmin.guide.copy}
    </Button>
  );
}

function Steps({ items }: { items: string[] }) {
  if (items.length === 0) return null;
  return (
    <ol className="list-decimal space-y-1.5 ps-5 text-sm">
      {items.map((step, i) => (
        <li key={i} dir="auto">
          {step}
        </li>
      ))}
    </ol>
  );
}

/** Internal configuration: purpose, the exact credentials (names, env vars, where to get them) and the in-app steps. */
export function GuideInternal({ detail }: { detail: IntegrationDetail }) {
  const { t } = useAppT();
  const a = t.integrationsAdmin;
  const g = a.guide;
  const guide = detail.guide;
  if (!guide) return null;
  return (
    <Card className="border-border/70 p-5 shadow-soft" data-testid="guide-internal">
      <h3 className="font-bold">{g.sections.internal}</h3>
      <p className="mt-1 text-sm text-muted-foreground" dir="auto">
        {guide.purpose}
      </p>

      {guide.credentials.length > 0 ? (
        <div className="mt-4 overflow-x-auto">
          <table className="w-full min-w-[520px] text-start text-sm">
            <thead className="text-xs uppercase text-muted-foreground">
              <tr>
                <th className="py-1.5 pe-3 text-start font-semibold">{g.credName}</th>
                <th className="py-1.5 pe-3 text-start font-semibold">{g.credEnv}</th>
                <th className="py-1.5 pe-3 text-start font-semibold">{g.credNeed}</th>
                <th className="py-1.5 text-start font-semibold">{g.credWhere}</th>
              </tr>
            </thead>
            <tbody>
              {guide.credentials.map((c) => (
                <tr key={c.field} className="border-t border-border/60 align-top">
                  <td className="py-2 pe-3 font-medium">
                    {a.fields[`${detail.key}.${c.field}`] ?? c.label}
                    {c.sensitive ? (
                      <KeyRound className="ms-1 inline h-3 w-3 text-muted-foreground" />
                    ) : null}
                  </td>
                  <td className="py-2 pe-3 font-mono text-xs" dir="ltr">
                    {c.env_var ?? "—"}
                  </td>
                  <td className="py-2 pe-3">
                    <Badge variant={c.required ? "default" : "secondary"}>
                      {c.required ? g.required : g.optional}
                    </Badge>
                  </td>
                  <td className="py-2 text-muted-foreground" dir="auto">
                    {c.where ?? "—"}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : null}

      {guide.scopes.length > 0 ? (
        <div className="mt-4">
          <h4 className="text-sm font-semibold">{g.scopes}</h4>
          <ul className="mt-1 list-disc space-y-1 ps-5 text-sm text-muted-foreground">
            {guide.scopes.map((s) => (
              <li key={s} dir="auto">
                {s}
              </li>
            ))}
          </ul>
        </div>
      ) : null}

      <div className="mt-4">
        <h4 className="mb-1 text-sm font-semibold">{g.internalSteps}</h4>
        <Steps items={guide.internal_steps} />
      </div>
    </Card>
  );
}

/** External configuration: copyable values, console/doc links, navigation, permissions, verification. */
export function GuideExternal({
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
  const key = detail.key;
  const [generated, setGenerated] = useState<string | null>(null);

  const generate = useMutation({
    mutationFn: (field: string) => withReauth(() => integrationsApi.generateSecret(key, field)),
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
    mutationFn: (field: string) => withReauth(() => integrationsApi.revealSecret(key, field)),
    onSuccess: async (res, field) => {
      await c.copy(`secret-${field}`, res.value);
    },
    onError: (e) => {
      if (e instanceof ApiError && e.code === "cancelled") return;
      toast.error(e instanceof ApiError ? e.message : g.revealFailed);
    },
  });

  if (!guide || guide.external.length === 0) {
    return (
      <Card className="border-border/70 p-5 shadow-soft" data-testid="guide-external">
        <h3 className="font-bold">{g.sections.external}</h3>
        <p className="mt-1 text-sm text-muted-foreground">{g.noExternal}</p>
      </Card>
    );
  }

  return (
    <div className="space-y-4" data-testid="guide-external">
      <h3 className="font-bold">{g.sections.external}</h3>
      {guide.external.map((block) => (
        <Card
          key={block.id}
          className="border-border/70 p-5 shadow-soft"
          data-testid={`external-${block.id}`}
        >
          <div className="flex flex-wrap items-start justify-between gap-3">
            <h4 className="font-semibold" dir="auto">
              {block.title}
            </h4>
            <div className="flex flex-wrap gap-2">
              {block.console_url ? (
                <Button asChild size="sm" variant="outline" className="h-8 gap-1">
                  <a href={block.console_url} target="_blank" rel="noopener noreferrer">
                    <ExternalLink className="h-3.5 w-3.5" /> {g.openConsole}
                  </a>
                </Button>
              ) : null}
              {block.docs_url ? (
                <Button asChild size="sm" variant="ghost" className="h-8 gap-1">
                  <a href={block.docs_url} target="_blank" rel="noopener noreferrer">
                    <ExternalLink className="h-3.5 w-3.5" /> {g.openDocs}
                  </a>
                </Button>
              ) : null}
            </div>
          </div>

          {block.values.length > 0 ? (
            <div className="mt-3 space-y-2">
              <p className="text-xs font-semibold uppercase text-muted-foreground">{g.values}</p>
              {block.values.map((v) => (
                <div
                  key={v.name}
                  className="rounded-lg border border-border/60 bg-muted/30 p-2.5"
                  data-testid={`value-${v.name}`}
                >
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="text-sm font-medium" dir="ltr">
                      {v.name}
                    </span>
                    {v.secret_field ? (
                      <div className="flex flex-wrap gap-2">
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
                  {v.value ? (
                    <code className="mt-1 block break-all text-xs" dir="ltr">
                      {v.value}
                    </code>
                  ) : v.secret_field ? (
                    <p className="mt-1 text-xs text-muted-foreground">{g.secretHidden}</p>
                  ) : null}
                  {v.note ? (
                    <p className="mt-1 text-xs text-muted-foreground" dir="auto">
                      {v.note}
                    </p>
                  ) : null}
                </div>
              ))}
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
                      <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        onClick={() => setGenerated(null)}
                      >
                        {g.hide}
                      </Button>
                    </div>
                  </AlertDescription>
                </Alert>
              ) : null}
            </div>
          ) : null}

          {block.navigation.length > 0 ? (
            <div className="mt-4">
              <p className="mb-1 text-xs font-semibold uppercase text-muted-foreground">
                {g.navigation}
              </p>
              <Steps items={block.navigation} />
            </div>
          ) : null}
          {block.permissions.length > 0 ? (
            <div className="mt-4">
              <p className="mb-1 text-xs font-semibold uppercase text-muted-foreground">
                {g.permissions}
              </p>
              <ul className="list-disc space-y-1 ps-5 text-sm text-muted-foreground">
                {block.permissions.map((p) => (
                  <li key={p} dir="auto">
                    {p}
                  </li>
                ))}
              </ul>
            </div>
          ) : null}
          {block.steps.length > 0 ? (
            <div className="mt-4">
              <p className="mb-1 text-xs font-semibold uppercase text-muted-foreground">
                {g.notes}
              </p>
              <Steps items={block.steps} />
            </div>
          ) : null}
          {block.verify.length > 0 ? (
            <div className="mt-4">
              <p className="mb-1 text-xs font-semibold uppercase text-muted-foreground">
                {g.howToVerify}
              </p>
              <ul className="list-disc space-y-1 ps-5 text-sm">
                {block.verify.map((p) => (
                  <li key={p} dir="auto">
                    {p}
                  </li>
                ))}
              </ul>
            </div>
          ) : null}
        </Card>
      ))}

      {guide.verification.length > 0 ? (
        <Card className="border-border/70 p-5 shadow-soft" data-testid="guide-verification">
          <h4 className="font-semibold">{g.endToEnd}</h4>
          <ul className="mt-2 list-disc space-y-1 ps-5 text-sm">
            {guide.verification.map((p) => (
              <li key={p} dir="auto">
                {p}
              </li>
            ))}
          </ul>
        </Card>
      ) : null}
    </div>
  );
}
