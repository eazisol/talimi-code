import { AlertCircle, CheckCircle2, Circle, PencilLine } from "lucide-react";
import type { ConfigSummary, IntegrationFieldDef } from "@/lib/integrations-api";
import { useAppT } from "@/lib/i18n-app";
import type { SchemaFormState } from "./SchemaForm";

/**
 * Field-level configuration status, shared by every integration (driven only by the registry schema and the
 * server-computed `field.status`). It reports what is SAVED, never whether the integration works: verification
 * is a separate concern (the nine-state status and test results). No value, masked or not, is needed here.
 */
export type FieldIndicatorKind = "active" | "pending" | "unsaved" | "missing" | "optional";

export type FieldIndicator = {
  kind: FieldIndicatorKind;
  /** i18n key inside integrationsAdmin.labels */
  labelKey: string;
  /** Extra note key (e.g. replacing an existing secret) */
  noteKey?: string;
};

/** The value the form starts from: the pending value when one is saved, otherwise the active one. */
export function fieldBase(
  f: IntegrationFieldDef,
  pendingValues: Record<string, unknown> | undefined,
): unknown {
  return pendingValues?.[f.name] ?? f.value ?? "";
}

export function isFieldUnsaved(
  f: IntegrationFieldDef,
  state: SchemaFormState,
  pendingValues: Record<string, unknown> | undefined,
): boolean {
  if (f.sensitive) return (state.secrets[f.name] ?? "") !== "" || Boolean(state.clear[f.name]);
  return JSON.stringify(state.values[f.name] ?? "") !== JSON.stringify(fieldBase(f, pendingValues));
}

/** Pure: decides the indicator for one field. Unsaved edits always win over the saved status. */
export function resolveFieldIndicator(
  f: IntegrationFieldDef,
  state: SchemaFormState,
  pendingValues: Record<string, unknown> | undefined,
): FieldIndicator | null {
  if (!f.editable || f.type === "readonly") return null;
  const st = f.status;
  if (isFieldUnsaved(f, state, pendingValues)) {
    const typedSecret = f.sensitive && (state.secrets[f.name] ?? "") !== "";
    const hasExisting = st ? st.active_set || Boolean(st.pending_set) : Boolean(f.has_value);
    return {
      kind: "unsaved",
      labelKey: "fsUnsaved",
      noteKey: state.clear[f.name]
        ? "fsClearUnsaved"
        : typedSecret && hasExisting
          ? "fsReplaceUnsaved"
          : undefined,
    };
  }
  if (!st) {
    // Older payload without server status: fall back to the active flag only.
    if (f.sensitive)
      return {
        kind: f.has_value ? "active" : f.required ? "missing" : "optional",
        labelKey: f.has_value ? "fsActive" : f.required ? "fsMissing" : "fsOptional",
      };
    return null;
  }
  switch (st.state) {
    case "active":
      return { kind: "active", labelKey: "fsActive" };
    case "pending":
      return {
        kind: "pending",
        labelKey: "fsPending",
        noteKey:
          st.change === "replace"
            ? "fsReplacePending"
            : st.change === "clear"
              ? "fsClearPending"
              : undefined,
      };
    case "missing":
      return {
        kind: "missing",
        labelKey: "fsMissing",
        noteKey: st.change === "clear" ? "fsClearPending" : undefined,
      };
    default:
      return {
        kind: "optional",
        labelKey: "fsOptional",
        noteKey: st.change === "clear" ? "fsClearPending" : undefined,
      };
  }
}

const STYLE: Record<FieldIndicatorKind, { cls: string; Icon: typeof Circle }> = {
  active: { cls: "text-emerald-600 dark:text-emerald-400", Icon: CheckCircle2 },
  pending: { cls: "text-amber-600 dark:text-amber-400", Icon: CheckCircle2 },
  unsaved: { cls: "text-amber-600 dark:text-amber-400", Icon: PencilLine },
  missing: { cls: "text-destructive", Icon: AlertCircle },
  optional: { cls: "text-muted-foreground", Icon: Circle },
};

export function FieldStatusIndicator({
  field,
  state,
  pendingValues,
}: {
  field: IntegrationFieldDef;
  state: SchemaFormState;
  pendingValues: Record<string, unknown> | undefined;
}) {
  const { t } = useAppT();
  const l = t.integrationsAdmin.labels as Record<string, string>;
  const ind = resolveFieldIndicator(field, state, pendingValues);
  if (!ind) return null;
  const { cls, Icon } = STYLE[ind.kind];
  const text = l[ind.labelKey];
  const note = ind.noteKey ? l[ind.noteKey] : null;
  return (
    <span
      className={`inline-flex items-center gap-1 text-[11px] font-medium ${cls}`}
      data-testid={`fieldstatus-${field.name}`}
      data-status={ind.kind}
      title={note ? `${text}: ${note}` : text}
    >
      <Icon className="h-3.5 w-3.5 shrink-0" aria-hidden />
      <span>{text}</span>
      {note ? <span className="font-normal text-muted-foreground">· {note}</span> : null}
    </span>
  );
}

/** Compact per-integration summary. Configuration only: says nothing about the connection being proven. */
export function ConfigSummaryBar({
  summary,
  fields,
  state,
  pendingValues,
  connectionLabel,
}: {
  summary: ConfigSummary | undefined;
  fields: IntegrationFieldDef[];
  state: SchemaFormState;
  pendingValues: Record<string, unknown> | undefined;
  connectionLabel: string;
}) {
  const { t } = useAppT();
  const l = t.integrationsAdmin.labels as Record<string, string>;
  if (!summary) return null;
  const unsaved = fields.filter(
    (f) => isFieldUnsaved(f, state, pendingValues) && f.editable && f.type !== "readonly",
  ).length;
  const nameOf = (n: string) => {
    const f = fields.find((x) => x.name === n);
    return f ? ((t.integrationsAdmin.fields as Record<string, string>)[n] ?? f.label) : n;
  };
  const missing = summary.missing;
  return (
    <div
      className="rounded-lg border border-border/60 bg-muted/30 px-3 py-2"
      data-testid="config-summary"
    >
      <dl className="flex flex-wrap items-center gap-x-5 gap-y-1 text-xs">
        <div className="flex items-center gap-1.5">
          <dt className="text-muted-foreground">{l.sumRequired}</dt>
          <dd className="font-semibold" data-testid="summary-required">
            {summary.required_configured}/{summary.required_total}
          </dd>
        </div>
        <div className="flex items-center gap-1.5">
          <dt className="text-muted-foreground">{l.sumMissing}</dt>
          <dd
            className={missing.length ? "font-semibold text-destructive" : "font-semibold"}
            data-testid="summary-missing"
          >
            {missing.length ? missing.map(nameOf).join(", ") : l.sumNone}
          </dd>
        </div>
        <div className="flex items-center gap-1.5">
          <dt className="text-muted-foreground">{l.sumPending}</dt>
          <dd className="font-semibold" data-testid="summary-pending">
            {summary.pending_changes}
          </dd>
        </div>
        <div className="flex items-center gap-1.5">
          <dt className="text-muted-foreground">{l.sumUnsaved}</dt>
          <dd className="font-semibold" data-testid="summary-unsaved">
            {unsaved}
          </dd>
        </div>
        <div className="flex items-center gap-1.5">
          <dt className="text-muted-foreground">{l.sumConnection}</dt>
          <dd className="font-semibold" data-testid="summary-connection">
            {connectionLabel}
          </dd>
        </div>
      </dl>
      <p className="mt-1 text-[11px] text-muted-foreground">{l.sumNote}</p>
    </div>
  );
}
