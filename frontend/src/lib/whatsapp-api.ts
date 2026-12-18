import { rawApi } from "@/lib/api-raw";

/** Student and admin WhatsApp endpoints. Responses carry siblings next to `data`, hence the raw transport. */

export type WaGroup = {
  id: number;
  name: string;
  member_count: number;
  messages_count: number;
  first_message_at: string | null;
  last_message_at: string | null;
  attachments_count: number;
};

export type WaRun = {
  id: number;
  group_id: number;
  group_name: string | null;
  from: string;
  to: string;
  status: "queued" | "processing" | "ready" | "failed" | "no_messages";
  message_count: number;
  summary_id: number | null;
  error_code: string | null;
  error_message: string | null;
  created_at: string;
};

export type WaAttachment = {
  id: number;
  filename: string | null;
  mime_type: string | null;
  size: number | null;
  sent_at: string | null;
};

export type WaPhoneStatus = {
  phone_set: boolean;
  phone_masked: string | null;
  verified: boolean;
  verified_at: string | null;
  whatsapp_available: boolean;
};

export type WaParticipantRow = { id: number; phone: string; is_admin: boolean; state: string };
export type WaReview = {
  id: number;
  group_id: number;
  group: string | null;
  reason: string;
  phone: string;
  candidates: { id: number; name: string; email: string }[];
};

export const whatsappStudentApi = {
  phone: () => rawApi<{ data: WaPhoneStatus }>("/student/whatsapp/phone"),
  startPhone: () =>
    rawApi<{ data: { sent_to: string; expires_in_minutes: number } }>(
      "/student/whatsapp/phone/verify",
      {
        method: "POST",
      },
    ),
  confirmPhone: (code: string) =>
    rawApi<{ data: { verified: boolean; groups_joined: number } }>(
      "/student/whatsapp/phone/confirm",
      {
        method: "POST",
        body: { code },
      },
    ),
  groups: () =>
    rawApi<{ data: WaGroup[]; enabled: boolean; max_days?: number }>("/student/whatsapp/groups"),
  history: () => rawApi<{ data: WaRun[] }>("/student/whatsapp/summaries"),
  request: (body: { group_id: number; from: string; to: string }) =>
    rawApi<{ data: WaRun }>("/student/whatsapp/summaries", { method: "POST", body }),
  retry: (id: number) =>
    rawApi<{ data: WaRun }>(`/student/whatsapp/summaries/${id}/retry`, { method: "POST" }),
  attachments: (groupId: number) =>
    rawApi<{ data: WaAttachment[] }>(`/student/whatsapp/groups/${groupId}/attachments`),
  attachmentLink: (id: number) =>
    rawApi<{ download_url: string }>(`/student/whatsapp/attachments/${id}/link`, {
      method: "POST",
    }),
};

export type AdminWaStatus = {
  enabled: boolean;
  credentials_configured: boolean;
  webhook_token_configured: boolean;
  webhook_url: string;
  webhook_auth: string;
  integration_tab: string;
  history_note: string;
  groups: number;
  approved_groups: number;
  messages: number;
  attachments_pending: number;
  attachments_failed: number;
  runs_failed: number;
  last_message_at: string | null;
};

export type AdminWaGroup = {
  id: number;
  chat_id: string;
  name: string;
  member_count: number;
  admin_approved: boolean;
  active: boolean;
  approved_at: string | null;
  approver: string | null;
  messages_count: number;
  members_count: number;
  last_message_at: string | null;
  last_sync_at: string | null;
  last_sync_error: string | null;
  attachments: { downloaded: number; pending: number; failed: number };
  courses: {
    approval_id: number;
    course_id: number;
    course: string | null;
    student_id: number | null;
  }[];
};

export type AdminWaRun = {
  id: number;
  group: string | null;
  student: string | null;
  from: string;
  to: string;
  status: string;
  message_count: number;
  attempts: number;
  error_code: string | null;
  error_message: string | null;
  summary_id: number | null;
  created_at: string;
};

export const whatsappAdminApi = {
  syncParticipants: (id: number) =>
    rawApi<{
      ok: boolean;
      participants: number;
      matched: number;
      revoked: number;
      reviews: number;
    }>(`/admin/whatsapp/groups/${id}/sync-participants`, { method: "POST" }),
  participants: (id: number) =>
    rawApi<{ data: WaParticipantRow[]; counts: Record<string, number> }>(
      `/admin/whatsapp/groups/${id}/participants`,
    ),
  reviews: () => rawApi<{ data: WaReview[] }>("/admin/whatsapp/match-reviews"),
  assignReview: (id: number, userId: number) =>
    rawApi<{ ok: boolean }>(`/admin/whatsapp/match-reviews/${id}/assign`, {
      method: "POST",
      body: { user_id: userId },
    }),
  dismissReview: (id: number) =>
    rawApi<{ ok: boolean }>(`/admin/whatsapp/match-reviews/${id}/dismiss`, { method: "POST" }),
  setPhoneVerified: (studentId: number, verified: boolean) =>
    rawApi<{ ok: boolean }>(`/admin/whatsapp/students/${studentId}/phone`, {
      method: "POST",
      body: { verified },
    }),
  status: () => rawApi<{ data: AdminWaStatus }>("/admin/whatsapp/status"),
  groups: () => rawApi<{ data: AdminWaGroup[] }>("/admin/whatsapp/groups"),
  syncGroups: () =>
    rawApi<{ ok: boolean; synced: number }>("/admin/whatsapp/groups/sync", { method: "POST" }),
  approve: (id: number) =>
    rawApi<{ ok: boolean }>(`/admin/whatsapp/groups/${id}/approve`, { method: "PUT" }),
  reject: (id: number) =>
    rawApi<{ ok: boolean }>(`/admin/whatsapp/groups/${id}/reject`, { method: "PUT" }),
  syncMessages: (id: number) =>
    rawApi<{ ok: boolean }>(`/admin/whatsapp/groups/${id}/sync-messages`, { method: "POST" }),
  members: (id: number) =>
    rawApi<{
      data: {
        id: number;
        status: string;
        user_id: number;
        name: string | null;
        email: string | null;
      }[];
    }>(`/admin/whatsapp/groups/${id}/members`),
  addMember: (id: number, email: string) =>
    rawApi<{ ok: boolean }>(`/admin/whatsapp/groups/${id}/members`, {
      method: "POST",
      body: { email },
    }),
  removeMember: (memberId: number) =>
    rawApi<{ ok: boolean }>(`/admin/whatsapp/members/${memberId}`, { method: "DELETE" }),
  students: (q: string) =>
    rawApi<{ data: { id: number; name: string; email: string }[] }>(
      `/admin/whatsapp/students?q=${encodeURIComponent(q)}`,
    ),
  studentCourses: (userId: number) =>
    rawApi<{ data: { id: number; name: string }[] }>(`/admin/whatsapp/students/${userId}/courses`),
  mapCourse: (groupId: number, courseId: number) =>
    rawApi<{ ok: boolean }>("/admin/whatsapp/approvals", {
      method: "POST",
      body: { whatsapp_group_id: groupId, course_id: courseId },
    }),
  unmapCourse: (approvalId: number) =>
    rawApi<{ ok: boolean }>(`/admin/whatsapp/approvals/${approvalId}`, { method: "DELETE" }),
  attachments: (id: number) =>
    rawApi<{
      data: {
        id: number;
        filename: string | null;
        mime_type: string | null;
        size: number | null;
        status: string;
        error: string | null;
        sent_at: string | null;
      }[];
    }>(`/admin/whatsapp/groups/${id}/attachments`),
  retryAttachment: (id: number) =>
    rawApi<{ ok: boolean }>(`/admin/whatsapp/attachments/${id}/retry`, { method: "POST" }),
  runs: (status = "") =>
    rawApi<{ data: AdminWaRun[] }>(`/admin/whatsapp/runs${status ? `?status=${status}` : ""}`),
  retryRun: (id: number) =>
    rawApi<{ ok: boolean }>(`/admin/whatsapp/runs/${id}/retry`, { method: "POST" }),
  audit: () =>
    rawApi<{
      data: {
        id: number;
        action: string;
        group: string | null;
        actor: string | null;
        detail: string | null;
        created_at: string;
      }[];
    }>("/admin/whatsapp/audit"),
};
