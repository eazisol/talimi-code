import { useMemo } from "react";
import { Badge } from "@/components/ui/badge";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Textarea } from "@/components/ui/textarea";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import type { IntegrationFieldDef } from "@/lib/integrations-api";
import { useAppT } from "@/lib/i18n-app";
import { useEnvText } from "@/lib/i18n/integration-environments";

const NO_GROUPS: string[] = [];
import { FieldStatusIndicator, resolveFieldIndicator } from "./FieldStatus";

/**
 * Generic, schema-driven configuration form. It knows nothing about any provider: every field, type,
 * option list, requirement, visibility rule and "how does a change take effect" badge comes from the
 * integration registry on the server. A newly registered integration therefore renders here with no
 * front-end change. The server validates everything again; this only guides the person typing.
 *
 * Secrets are write-only: the form shows the masked preview the server sent and an EMPTY input. Whatever
 * the admin types lives in `secrets` until the save request is made and is then cleared by the parent.
 */
export type SchemaFormState = {
  values: Record<string, unknown>;
  secrets: Record<string, string>;
  clear: Record<string, boolean>;
};

/** Groups that belong under Advanced settings by default. */
export const ADVANCED_FIELD_GROUPS = new Set([
  "limits",
  "infrastructure",
  "policy",
  "queue",
  "capabilities",
]);

/** True when a field should stay under Advanced (timeouts, fallbacks, infra, policy). */
export function isAdvancedField(f: IntegrationFieldDef): boolean {
  if (ADVANCED_FIELD_GROUPS.has(f.group)) return true;
  if (/fallback/i.test(f.name)) return true;
  if (f.group === "models" && /fallback|allow_general|poll/i.test(f.name)) return true;
  return false;
}

type Props = {
  integrationKey: string;
  fields: IntegrationFieldDef[];
  state: SchemaFormState;
  onChange: (next: SchemaFormState) => void;
  errors?: Record<string, string[]>;
  disabled?: boolean;
  onRequestClear: (field: IntegrationFieldDef) => void;
  /** essential = everyday fields; advanced = limits/infra/policy/queue; all = everything. */
  groupsFilter?: "essential" | "advanced" | "all";
  /** Saved pending values (non-secret), the base the form is compared with to detect unsaved edits. */
  pendingValues?: Record<string, unknown>;
  /** Field groups to hide (for example the other environment's credentials while one environment tab is open). */
  hiddenGroups?: string[];
};

function isVisible(field: IntegrationFieldDef, values: Record<string, unknown>) {
  const rule = field.visible_when;
  if (!rule) return true;
  const current = values[rule.field];
  if (rule.notEmpty) return current !== undefined && current !== null && current !== "";
  return current === rule.equals;
}

export function SchemaForm({
  integrationKey,
  fields,
  state,
  onChange,
  errors = {},
  disabled,
  onRequestClear,
  groupsFilter = "all",
  hiddenGroups = NO_GROUPS,
  pendingValues,
}: Props) {
  const { t } = useAppT();
  const a = t.integrationsAdmin;

  const env = useEnvText();
  const label = (f: IntegrationFieldDef) =>
    a.fields[`${integrationKey}.${f.name}`] ?? env.fields[f.name] ?? f.label;

  const groups = useMemo(() => {
    const map = new Map<string, IntegrationFieldDef[]>();
    for (const f of fields) {
      const advanced = isAdvancedField(f);
      if (groupsFilter === "essential" && advanced) continue;
      if (groupsFilter === "advanced" && !advanced) continue;
      if (hiddenGroups.includes(f.group)) continue;
      if (!map.has(f.group)) map.set(f.group, []);
      map.get(f.group)!.push(f);
    }
    return [...map.entries()];
  }, [fields, groupsFilter, hiddenGroups]);

  const setValue = (name: string, value: unknown) =>
    onChange({ ...state, values: { ...state.values, [name]: value } });

  return (
    <div className="space-y-4" data-testid="schema-form" data-filter={groupsFilter}>
      {groups.map(([group, groupFields]) => {
        const visible = groupFields.filter((f) => isVisible(f, state.values));
        if (visible.length === 0) return null;
        return (
          <fieldset key={group} className="space-y-3" data-testid={`field-group-${group}`}>
            {groups.length > 1 ? (
              <legend className="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                {a.groups[group] ?? env.groups[group] ?? group}
              </legend>
            ) : null}
            <div className="grid gap-3 sm:grid-cols-2">
              {visible.map((f) => {
                const id = `${integrationKey}-${f.name}`;
                const fieldErrors = errors[f.name];
                const wide =
                  f.type === "multiselect" ||
                  f.type === "radio" ||
                  f.name.endsWith("_models") ||
                  f.type === "csv";
                return (
                  <div
                    key={f.name}
                    className={wide ? "sm:col-span-2" : ""}
                    data-testid={`field-${f.name}`}
                  >
                    <div className="mb-1.5 flex flex-wrap items-center gap-2">
                      <Label htmlFor={id} className="text-sm font-medium">
                        {label(f)}
                        {f.required && f.editable ? (
                          <span className="ms-1 text-destructive">*</span>
                        ) : null}
                      </Label>
                      {!f.editable ? (
                        <Badge variant="secondary" className="text-[10px]">
                          {a.labels.readOnly}
                        </Badge>
                      ) : null}
                      <FieldStatusIndicator field={f} state={state} pendingValues={pendingValues} />
                    </div>

                    {renderControl(f, id, state, setValue, onChange, disabled, onRequestClear, a, pendingValues)}

                    {(f.help || f.description) && groupsFilter !== "advanced" ? (
                      <p className="mt-1 text-xs text-muted-foreground">{f.help || f.description}</p>
                    ) : null}
                    {f.description && groupsFilter === "advanced" ? (
                      <p className="mt-1 text-xs text-muted-foreground">{f.description}</p>
                    ) : null}
                    {f.env_var && groupsFilter === "advanced" ? (
                      <p className="mt-1 font-mono text-[11px] text-muted-foreground" dir="ltr">
                        {f.env_var}
                      </p>
                    ) : null}
                    {fieldErrors?.length ? (
                      <p role="alert" className="mt-1 text-xs text-destructive">
                        {fieldErrors[0]}
                      </p>
                    ) : null}
                  </div>
                );
              })}
            </div>
          </fieldset>
        );
      })}
    </div>
  );
}

function renderControl(
  f: IntegrationFieldDef,
  id: string,
  state: SchemaFormState,
  setValue: (name: string, value: unknown) => void,
  onChange: (next: SchemaFormState) => void,
  disabled: boolean | undefined,
  onRequestClear: (field: IntegrationFieldDef) => void,
  a: ReturnType<typeof useAppT>["t"]["integrationsAdmin"],
  pendingValues: Record<string, unknown> | undefined,
) {
  const value = state.values[f.name];
  const off = disabled || !f.editable;

  if (f.type === "secret" || f.type === "password") {
    const typed = state.secrets[f.name] ?? "";
    const cleared = state.clear[f.name];
    const st = f.status;
    // A secret is "saved" when active OR pending holds one (never judged by the active flag alone).
    const pendingHas = st ? st.pending_set === true : false;
    const savedAny = st ? (st.pending_set !== null ? Boolean(st.pending_set) : st.active_set) : Boolean(f.has_value);
    const ind = resolveFieldIndicator(f, state, pendingValues);
    const savedText = pendingHas && st?.change !== "none" ? a.labels.fsSecretPending : a.labels.fsSecretActive;
    return (
      <div className="space-y-2">
        <div className="flex flex-wrap items-center gap-2 text-xs">
          {savedAny && !cleared ? (
            <>
              {f.masked && !pendingHas ? (
                <span
                  className="rounded-md bg-secondary px-2 py-1 font-mono"
                  data-testid={`masked-${f.name}`}
                  dir="ltr"
                >
                  {f.masked}
                </span>
              ) : null}
              <span className="text-muted-foreground" data-testid={`saved-${f.name}`}>
                {savedText}
              </span>
            </>
          ) : (
            <span className="text-muted-foreground">
              {cleared ? a.labels.clearSecret : ind?.kind === "unsaved" ? a.labels.secretNew : a.labels.secretNotSet}
            </span>
          )}
        </div>
        <Input
          id={id}
          type="password"
          autoComplete="new-password"
          value={typed}
          disabled={off || cleared}
          dir="ltr"
          placeholder={savedAny ? a.labels.secretKeep : a.labels.secretNew}
          data-testid={`input-${f.name}`}
          onChange={(e) =>
            onChange({ ...state, secrets: { ...state.secrets, [f.name]: e.target.value } })
          }
        />
        {savedAny && !off ? (
          <button
            type="button"
            className="text-xs text-destructive underline-offset-2 hover:underline"
            data-testid={`clear-${f.name}`}
            onClick={() =>
              cleared
                ? onChange({ ...state, clear: { ...state.clear, [f.name]: false } })
                : onRequestClear(f)
            }
          >
            {cleared ? a.buttons.reset : a.labels.clearSecret}
          </button>
        ) : null}
      </div>
    );
  }

  if (f.type === "boolean") {
    return (
      <div className="flex items-center gap-3 pt-1">
        <Switch
          id={id}
          checked={Boolean(value)}
          disabled={off}
          onCheckedChange={(c) => setValue(f.name, c)}
          data-testid={`input-${f.name}`}
        />
        <span className="text-xs text-muted-foreground">{value ? a.labels.yes : a.labels.no}</span>
      </div>
    );
  }

  if (f.type === "select") {
    return (
      <Select value={String(value ?? "")} disabled={off} onValueChange={(v) => setValue(f.name, v)}>
        <SelectTrigger id={id} data-testid={`input-${f.name}`}>
          <SelectValue />
        </SelectTrigger>
        <SelectContent>
          {f.options.map((o) => (
            <SelectItem key={o.value} value={o.value}>
              {o.label}
            </SelectItem>
          ))}
        </SelectContent>
      </Select>
    );
  }

  if (f.type === "radio") {
    return (
      <div className="flex flex-wrap gap-4 pt-1" role="radiogroup" aria-labelledby={id}>
        {f.options.map((o) => (
          <label key={o.value} className="flex cursor-pointer items-center gap-2 text-sm">
            <input
              type="radio"
              name={id}
              value={o.value}
              checked={String(value ?? "") === o.value}
              disabled={off}
              data-testid={`radio-${f.name}-${o.value}`}
              onChange={() => setValue(f.name, o.value)}
            />
            {o.label}
          </label>
        ))}
      </div>
    );
  }

  if (f.type === "multiselect") {
    const selected = Array.isArray(value) ? (value as string[]) : [];
    return (
      <div
        className="max-h-44 space-y-1 overflow-y-auto rounded-md border border-border p-2"
        data-testid={`input-${f.name}`}
      >
        {f.options.map((o) => (
          <label key={o.value} className="flex cursor-pointer items-center gap-2 text-xs" dir="ltr">
            <Checkbox
              checked={selected.includes(o.value)}
              disabled={off}
              onCheckedChange={(c) =>
                setValue(f.name, c ? [...selected, o.value] : selected.filter((v) => v !== o.value))
              }
            />
            {o.label}
          </label>
        ))}
      </div>
    );
  }

  if (f.type === "readonly") {
    return (
      <div
        className="rounded-md border border-dashed border-border bg-muted/40 px-3 py-2 font-mono text-xs"
        dir="ltr"
        data-testid={`value-${f.name}`}
      >
        {value === null || value === undefined || value === "" ? "—" : String(value)}
      </div>
    );
  }

  if (f.type === "csv") {
    return (
      <Textarea
        id={id}
        rows={2}
        value={String(value ?? "")}
        disabled={off}
        dir="ltr"
        data-testid={`input-${f.name}`}
        onChange={(e) => setValue(f.name, e.target.value)}
      />
    );
  }

  const inputType =
    f.type === "number"
      ? "number"
      : f.type === "email"
        ? "email"
        : f.type === "url"
          ? "url"
          : "text";

  return (
    <Input
      id={id}
      type={inputType}
      value={value === null || value === undefined ? "" : String(value)}
      min={f.min ?? undefined}
      max={f.max ?? undefined}
      disabled={off}
      dir={
        f.type === "text" ||
        f.type === "model" ||
        f.type === "number" ||
        f.type === "email" ||
        f.type === "url"
          ? "ltr"
          : undefined
      }
      placeholder={f.placeholder}
      data-testid={`input-${f.name}`}
      onChange={(e) =>
        setValue(
          f.name,
          f.type === "number"
            ? e.target.value === ""
              ? ""
              : Number(e.target.value)
            : e.target.value,
        )
      }
    />
  );
}
