import { apiRequest } from "@/lib/api";
import type { MessageDto } from "@/lib/sessions-api";

/** Zoom video meetings inside a chat. The join and host links come only from the dedicated endpoints below. */
export type MeetingStatus =
  | "requested"
  | "scheduled"
  | "ready"
  | "in_progress"
  | "completed"
  | "cancelled"
  | "failed"
  | "declined";

export type MeetingDto = {
  id: string;
  conversation_id: number;
  session_id: number | null;
  kind: "instant" | "scheduled";
  status: MeetingStatus;
  topic: string | null;
  scheduled_at: string | null;
  ends_at: string | null;
  join_opens_at: string | null;
  duration_minutes: number;
  timezone: string;
  provider_id: number;
  student_id: number;
  provider_name: string | null;
  student_name: string | null;
  started_at: string | null;
  ended_at: string | null;
  cancel_reason: string | null;
  failed: boolean;
};

export type MeetingOptions = {
  available: boolean;
  role: "provider" | "student";
  max_duration_minutes: number;
  sessions: {
    id: number;
    scheduled_at: string;
    duration_minutes: number;
    topic: string | null;
    timezone: string | null;
  }[];
  message: string | null;
};

export type CreateMeetingBody = {
  mode?: "instant" | "scheduled";
  scheduled_at?: string;
  duration_minutes?: number;
  topic?: string;
  session_id?: number;
  timezone?: string;
  idempotency_key?: string;
};

export type MeetingResult = { meeting: MeetingDto; message: MessageDto | null; duplicate: boolean };

export type RecordingFile = {
  id: number;
  type: string;
  kind: string | null;
  size: number | null;
  media: boolean;
  recorded_at: string | null;
};

export type RecordingState = {
  meeting_id: string;
  enabled: boolean;
  consent: "none" | "requested" | "granted" | "denied" | "withdrawn";
  status:
    | "none"
    | "awaiting_consent"
    | "consented"
    | "recording"
    | "processing"
    | "available"
    | "blocked"
    | "removed"
    | "failed";
  shared: boolean;
  files: RecordingFile[];
  external_share_warning?: boolean;
  shared_at?: string | null;
  revoked_at?: string | null;
};

export type SummaryState = {
  meeting_id: string;
  status: "none" | "queued" | "processing" | "ready" | "failed" | "quota";
  stage: "fetching_transcript" | "summarizing" | null;
  error_code: string | null;
  summary_text: string | null;
  edited: boolean | null;
  shared: boolean | null;
  generated_at: string | null;
  can_generate: boolean;
};

export const meetingsApi = {
  options: (conversationId: number) =>
    apiRequest<MeetingOptions>(`/conversations/${conversationId}/meetings/options`),
  create: (conversationId: number, body: CreateMeetingBody) =>
    apiRequest<MeetingResult>(`/conversations/${conversationId}/meetings`, {
      method: "POST",
      body,
    }),
  show: (id: string) => apiRequest<MeetingDto>(`/zoom-meetings/${id}`),
  approve: (id: string, body: CreateMeetingBody = {}) =>
    apiRequest<MeetingResult>(`/zoom-meetings/${id}/approve`, { method: "POST", body }),
  decline: (id: string, reason?: string) =>
    apiRequest<MeetingDto>(`/zoom-meetings/${id}/decline`, { method: "POST", body: { reason } }),
  reschedule: (id: string, scheduled_at: string, duration_minutes?: number) =>
    apiRequest<MeetingDto>(`/zoom-meetings/${id}/reschedule`, {
      method: "POST",
      body: { scheduled_at, duration_minutes },
    }),
  cancel: (id: string, reason?: string) =>
    apiRequest<MeetingDto>(`/zoom-meetings/${id}/cancel`, { method: "POST", body: { reason } }),
  join: (id: string) => apiRequest<{ url: string }>(`/zoom-meetings/${id}/join`, { method: "POST" }),
  start: (id: string) =>
    apiRequest<{ url: string }>(`/zoom-meetings/${id}/start`, { method: "POST" }),
  history: (id: string) =>
    apiRequest<{ type: string; at: string }[]>(`/zoom-meetings/${id}/history`),
  recording: (id: string) => apiRequest<RecordingState>(`/zoom-meetings/${id}/recording`),
  requestRecordingConsent: (id: string) =>
    apiRequest<RecordingState>(`/zoom-meetings/${id}/recording/request-consent`, {
      method: "POST",
    }),
  answerRecordingConsent: (id: string, decision: "grant" | "deny" | "withdraw") =>
    apiRequest<RecordingState>(`/zoom-meetings/${id}/recording/consent`, {
      method: "POST",
      body: { decision },
    }),
  shareRecording: (id: string) =>
    apiRequest<RecordingState>(`/zoom-meetings/${id}/recording/share`, { method: "POST" }),
  revokeRecording: (id: string) =>
    apiRequest<RecordingState>(`/zoom-meetings/${id}/recording/revoke`, { method: "POST" }),
  recordingLink: (id: string, file: number, download = false) =>
    apiRequest<{ url: string }>(
      `/zoom-meetings/${id}/recording/files/${file}/link${download ? "?download=1" : ""}`,
    ),
  summary: (id: string) => apiRequest<SummaryState>(`/zoom-meetings/${id}/summary`),
  generateSummary: (id: string, regenerate = false) =>
    apiRequest<SummaryState>(`/zoom-meetings/${id}/summary/generate`, {
      method: "POST",
      body: { regenerate },
    }),
  editSummary: (id: string, summary_text: string) =>
    apiRequest<SummaryState>(`/zoom-meetings/${id}/summary`, {
      method: "PUT",
      body: { summary_text },
    }),
  shareSummary: (id: string) =>
    apiRequest<SummaryState>(`/zoom-meetings/${id}/summary/share`, { method: "POST" }),
  revokeSummary: (id: string) =>
    apiRequest<SummaryState>(`/zoom-meetings/${id}/summary/revoke`, { method: "POST" }),
};
