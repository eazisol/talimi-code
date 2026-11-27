import { rawApi as apiRequest } from "@/lib/api-raw";

/**
 * Admin > Integrations API. Nothing here ever receives a stored secret: the server only sends a masked
 * preview ("abcd••••••••••wxyz") and a has_value flag. A secret the admin types is sent once, in the body
 * of the save request, and is dropped from component state straight after.
 */

export type IntegrationFieldType =
  | "text"
  | "secret"
  | "password"
  | "email"
  | "url"
  | "number"
  | "boolean"
  | "select"
  | "multiselect"
  | "radio"
  | "csv"
  | "model"
  | "readonly";

export type IntegrationFieldDef = {
  name: string;
  label: string;
  type: IntegrationFieldType;
  description: string;
  placeholder: string;
  required: boolean;
  min: number | null;
  max: number | null;
  options: { value: string; label: string }[];
  sensitive: boolean;
  editable: boolean;
  visible_when: { field: string; equals?: unknown; notEmpty?: boolean } | null;
  activation: "runtime" | "restart" | "rebuild" | "external";
  help: string;
  setup: string;
  group: string;
  env_var: string | null;
  value?: unknown;
  has_value?: boolean;
  masked?: string;
};

export type IntegrationMeta = {
  key: string;
  name: string;
  description: string;
  category: string;
  icon: string;
  order: number;
  features: string[];
  criticality: "critical" | "optional";
  supports_enable: boolean;
  supports_test: boolean;
  supports_test_email?: boolean;
  documentation: string;
  runtime_updates: boolean;
  restart_note?: string;
  external_setup: string;
  schema_version: number;
  status: "supported" | "partial" | "disabled" | "unsupported";
  limitations?: string;
  impact_warning?: string;
  dependencies: string[];
};

export type IntegrationHealth = {
  status: string;
  reason: string;
  stale: boolean;
  configured: boolean;
  enabled: boolean;
  last_tested_at: string | null;
  last_success_at: string | null;
  last_failure_at: string | null;
  latency_ms: number | null;
  consecutive_failures: number;
  last_error_category: string | null;
  tested_version: number | null;
  checks: { name: string; status: string; message: string }[];
};

export type IntegrationListItem = IntegrationMeta & { health: IntegrationHealth; enabled: boolean };

export type IntegrationList = {
  data: IntegrationListItem[];
  permissions: string[];
  reauthenticated: boolean;
  encryption_available: boolean;
  environment: string;
  categories: string[];
};

export type RequiredAction = {
  type: "restart" | "rebuild" | "external" | "reconnect";
  message: string;
};

export type VersionRow = {
  id: number;
  version: number;
  status: "pending" | "active" | "superseded" | "failed" | "revoked";
  source: string;
  test_status: string | null;
  tested_at: string | null;
  created_at: string | null;
  activated_at: string | null;
  created_by: string | null;
  secrets_retained: boolean;
  restorable: boolean;
  changed_fields?: string[];
};

export type IntegrationDetail = {
  key: string;
  meta: IntegrationMeta;
  fields: IntegrationFieldDef[];
  health: IntegrationHealth;
  config: {
    source: string;
    enabled: boolean;
    active_version: number | null;
    pending_version: number | null;
    lock_version: number;
    state: string;
    updated_at: string | null;
    updated_by: string | null;
    managed: boolean;
  };
  missing_required: string[];
  pending:
    | (VersionRow & {
        values: Record<string, unknown>;
        masked: Record<string, string>;
        required_actions: RequiredAction[];
      })
    | null;
  dependencies: { key: string; name: string; status: string }[];
  encryption_available: boolean;
  can_test: boolean;
};

export type TestOutcome = {
  status: string;
  checks: { name: string; status: string; message: string }[];
  latency_ms: number | null;
  error_category: string | null;
  message: string | null;
  version: number | null;
  tested_at: string;
};

export type AuditRow = {
  id: number;
  integration: string | null;
  admin: string | null;
  action: string;
  status: string;
  changed_fields: string[] | null;
  config_version: number | null;
  detail: string | null;
  created_at: string;
};

export type ErrorRow = {
  operation: string;
  category: string;
  message: string;
  occurrences: number;
  last_seen_at: string;
  first_seen_at: string;
  reference: string;
  config_version: number | null;
  resolution: string | null;
};

export type HealthOverview = {
  items: {
    key: string;
    name: string;
    category: string;
    criticality: string;
    status: string;
    stale: boolean;
    enabled: boolean;
    link: string;
  }[];
  critical_failures: string[];
  optional_failures: string[];
  pending_changes: number;
  active_ai_provider: string;
  ai_ready: boolean;
  generated_at: string;
};

const base = "/admin/integrations";

export const integrationsApi = {
  list: () => apiRequest<IntegrationList>(base),
  detail: (key: string) =>
    apiRequest<{ data: IntegrationDetail; permissions: string[] }>(`${base}/${key}`),
  overview: () => apiRequest<{ data: HealthOverview }>(`${base}/overview`),
  versions: (key: string) => apiRequest<{ data: VersionRow[] }>(`${base}/${key}/versions`),
  errors: (key: string) => apiRequest<{ data: ErrorRow[] }>(`${base}/${key}/errors`),
  audit: (params: Record<string, string>) =>
    apiRequest<{ data: AuditRow[]; total: number; page: number; last_page: number }>(
      `${base}/audit?${new URLSearchParams(params).toString()}`,
    ),
  reauth: (password: string) =>
    apiRequest<{ message: string; valid_for_seconds: number }>(`${base}/reauth`, {
      method: "POST",
      body: { password },
    }),
  savePending: (
    key: string,
    body: {
      fields: Record<string, unknown>;
      clear?: string[];
      confirm_clear?: boolean;
      lock_version?: number;
    },
  ) =>
    apiRequest<{ data: IntegrationDetail; version: number }>(`${base}/${key}/pending`, {
      method: "PUT",
      body,
    }),
  test: (key: string, target: "active" | "pending", sendTestEmail = false) =>
    apiRequest<{ data: TestOutcome; health: IntegrationHealth }>(`${base}/${key}/test`, {
      method: "POST",
      body: { target, send_test_email: sendTestEmail },
    }),
  activate: (key: string, versionId: number, approveUntested: boolean, lockVersion?: number) =>
    apiRequest<{ data: IntegrationDetail; required_actions: RequiredAction[] }>(
      `${base}/${key}/activate`,
      {
        method: "POST",
        body: {
          version_id: versionId,
          approve_untested: approveUntested,
          lock_version: lockVersion,
        },
      },
    ),
  setEnabled: (key: string, enabled: boolean, lockVersion?: number) =>
    apiRequest<{ data: IntegrationDetail }>(`${base}/${key}/${enabled ? "enable" : "disable"}`, {
      method: "POST",
      body: { lock_version: lockVersion },
    }),
  rollback: (key: string, versionId: number, lockVersion?: number) =>
    apiRequest<{ data: IntegrationDetail }>(`${base}/${key}/rollback`, {
      method: "POST",
      body: { version_id: versionId, lock_version: lockVersion },
    }),
  revoke: (key: string, versionId: number) =>
    apiRequest<{ data: IntegrationDetail }>(`${base}/${key}/revoke`, {
      method: "POST",
      body: { version_id: versionId },
    }),
};
