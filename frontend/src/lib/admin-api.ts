import { API_BASE_URL, ApiError, apiRequest, getAuthToken, toList } from "@/lib/api";
import { fetchEnvelope } from "@/lib/api-envelope";
import type { AdminPerson } from "@/lib/admin";

const PALETTE = ["bg-chart-1", "bg-chart-2", "bg-chart-3", "bg-chart-4", "bg-chart-5"];

/** Stable avatar tint derived from the record id so lists don't flicker between fetches. */
export function tintFor(id: string | number) {
  const n = String(id)
    .split("")
    .reduce((s, c) => s + c.charCodeAt(0), 0);
  return PALETTE[n % PALETTE.length];
}

/* --------------------------------- Stats --------------------------------- */

export type AdminStats = {
  users_total: number;
  users_new_this_month: number;
  mentors_active: number;
  mentors_pending: number;
  mrr_cents: number;
  sessions_total: number;
  sessions_this_month: number;
  summaries_total: number;
  growth: { month: string; value: number }[];
  system?: {
    queue_healthy: boolean | null;
    queue_message: string;
    gemini_configured: boolean;
    openai_configured: boolean;
    summary_provider: string;
    recordings_bytes: number;
    database_ok?: boolean;
    scheduler?: string;
    /** Registry-driven integration health; null when the admin may not view integrations. */
    integrations?: {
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
    } | null;
  };
  reports: {
    id: number;
    type: string;
    detail: string;
    when: string;
    status: string;
    target_type?: string;
    created_at?: string;
  }[];
};

export function fetchAdminStats() {
  return apiRequest<AdminStats>("/admin/stats");
}

/* --------------------------------- People -------------------------------- */

type PersonPayload = {
  id: number;
  name: string;
  email: string;
  phone: string;
  initials: string;
  role: AdminPerson["role"];
  joined: string;
  active: boolean;
  subscription?: string;
  plan_code?: string;
  field?: string | null;
  university?: string | null;
  location?: string | null;
  level?: number | null;
  rating?: number | null;
  sessions?: number | null;
  approval_status?: string | null;
  mentor_profile_id?: number | null;
  provider_plan_active?: boolean;
  uploads_used?: number;
  uploads_limit?: number;
  uploads_remaining?: number | null;
};

/** A people row plus the mentor-only provider-plan flag the admin can toggle. */
export type AdminPersonRow = AdminPerson & { providerPlanActive?: boolean; planCode?: string };

function toPerson(p: PersonPayload): AdminPersonRow {
  return {
    id: String(p.id),
    name: p.name,
    email: p.email,
    phone: p.phone ?? "—",
    initials: p.initials,
    color: tintFor(p.id),
    joined: p.joined,
    active: p.active,
    role: p.role,
    subscription: (p.subscription as AdminPerson["subscription"]) ?? "Free",
    planCode: p.plan_code ?? "free",
    field: p.field ?? undefined,
    university: p.university ?? undefined,
    location: p.location ?? undefined,
    rating: p.rating ?? undefined,
    sessions: p.sessions ?? undefined,
    approvalStatus: (p.approval_status as AdminPerson["approvalStatus"]) ?? undefined,
    providerPlanActive: p.provider_plan_active ?? false,
    uploadsUsed: p.uploads_used ?? 0,
    uploadsLimit: p.uploads_limit,
    uploadsRemaining: p.uploads_remaining ?? null,
  };
}

export async function fetchPeople(role: "student" | "mentor" | "admin") {
  const payload = await apiRequest<PersonPayload[]>(`/admin/users?role=${role}&per_page=200`);
  return toList<PersonPayload>(payload as never).map(toPerson);
}

export async function createPerson(input: {
  name: string;
  email: string;
  phone?: string;
  role: "student" | "mentor" | "admin";
  country?: string;
}) {
  const payload = await apiRequest<PersonPayload>("/admin/users", { method: "POST", body: input });
  return toPerson(payload);
}

export async function updatePerson(
  id: string,
  input: Partial<{
    name: string;
    email: string;
    phone: string;
    status: "active" | "suspended";
    provider_plan_active: boolean;
    plan_code: string;
    suspension_reason: string | null;
    suspended_until: string | null;
  }>,
) {
  const payload = await apiRequest<PersonPayload>(`/admin/users/${id}`, {
    method: "PUT",
    body: input,
  });
  return toPerson(payload);
}

export function deletePerson(id: string) {
  return apiRequest(`/admin/users/${id}`, { method: "DELETE" });
}

/* ---------------------------- Stuck processing ---------------------------- */

export type UnprocessedLecture = {
  id: number;
  title: string;
  student: string;
  student_email: string | null;
  course: string;
  status: "uploaded" | "queued" | "transcribing" | "summarizing" | "failed";
  progress: number;
  progress_stage: string | null;
  processing_state: "running" | "waiting" | "stalled" | "failed" | "ready";
  started_at: string | null;
  heartbeat_at: string | null;
  failure_reason: string | null;
  stalled: boolean;
  can_retry: boolean;
  retry_blocked_reason: string | null;
  has_audio: boolean;
  created_at: string | null;
  updated_at: string | null;
};

export type QueueSnapshot = {
  driver: string;
  observable: boolean;
  healthy: boolean | null;
  message: string;
  pending?: number;
  reserved?: number;
  failed?: number;
  oldest_wait_seconds?: number;
};

export type UnprocessedLectures = {
  rows: UnprocessedLecture[];
  counts: Record<string, number>;
  queue: QueueSnapshot | null;
};

/** Lectures that never produced a summary — failed or stuck part-way. */
export async function fetchUnprocessedLectures(status?: string): Promise<UnprocessedLectures> {
  const query =
    status && status !== "all"
      ? `?status=${encodeURIComponent(status)}&per_page=200`
      : "?per_page=200";
  const payload = await apiRequest<{
    rows?: UnprocessedLecture[];
    counts?: Record<string, number>;
    queue?: QueueSnapshot;
  }>(`/admin/lectures/unprocessed${query}`);

  return {
    rows: payload?.rows ?? [],
    counts: payload?.counts ?? {},
    queue: payload?.queue ?? null,
  };
}

/** Puts a lecture back in the processing queue. */
export function retryLectureProcessing(id: number | string) {
  return apiRequest(`/lectures/${id}/retry`, { method: "POST" });
}

export type ImpersonationStart = {
  token: string;
  user: { id: number | string; name: string; email: string };
  impersonation: { id: number; by: { id: number; name: string }; expires_in_minutes: number };
};

/**
 * Mints a short-lived token that authenticates as `id`. Admin-only, refused for
 * other admins, and audited server-side.
 */
export function impersonateUser(id: string, reason?: string) {
  return apiRequest<ImpersonationStart>(`/admin/users/${id}/impersonate`, {
    method: "POST",
    body: { reason: reason?.trim() || null },
  });
}

export type ImpersonationLogRow = {
  id: number;
  admin: string | null;
  user: string | null;
  user_email: string | null;
  reason: string | null;
  ip: string | null;
  started_at: string | null;
  ended_at: string | null;
};

export async function fetchImpersonationLogs() {
  const payload = await apiRequest<ImpersonationLogRow[]>("/admin/impersonation-logs");
  return toList<ImpersonationLogRow>(payload as never);
}

/** Zeroes this month's upload/summary allowance so the user can work again. */
export async function resetPersonUsage(id: string) {
  const payload = await apiRequest<PersonPayload>(`/admin/users/${id}/reset-usage`, {
    method: "POST",
  });
  return toPerson(payload);
}

/* --------------------------------- Orders -------------------------------- */

export type AdminOrder = {
  id: number;
  reference: string;
  buyer: string;
  buyer_email?: string;
  item: string;
  type: string;
  amount: number;
  currency: string;
  status: "Paid" | "Pending" | "Refunded" | "Failed";
  date: string;
};

export async function fetchOrders() {
  const payload = await apiRequest<{ data: AdminOrder[] }>("/admin/orders?per_page=200");
  return toList<AdminOrder>(payload as never);
}

/* ------------------------------- Summaries ------------------------------- */

export type AdminSummaryRow = {
  id: number;
  title: string;
  student: string;
  course: string;
  field: string;
  words: number;
  status: string;
  date: string;
};

export async function fetchAdminSummaries() {
  const payload = await apiRequest<{ data: AdminSummaryRow[] }>("/admin/summaries?per_page=200");
  return toList<AdminSummaryRow>(payload as never);
}

export function fetchAdminSummary(id: string | number) {
  return apiRequest<
    AdminSummaryRow & { content_markdown?: string; content_html?: string; language?: string }
  >(`/admin/summaries/${id}`);
}

export function deleteAdminSummary(id: string | number) {
  return apiRequest(`/admin/summaries/${id}`, { method: "DELETE" });
}

/* -------------------------------- Reviews -------------------------------- */

export type AdminReview = {
  id: number;
  student: string;
  mentor: string;
  field?: string | null;
  rating: number;
  text?: string | null;
  tags: string[];
  topic?: string | null;
  type?: string | null;
  status: "Published" | "Archived" | "Flagged";
  date: string;
};

export async function fetchAdminReviews() {
  const payload = await apiRequest<{ data: AdminReview[] }>("/admin/reviews?per_page=200");
  return toList<AdminReview>(payload as never);
}

export function updateAdminReview(id: number, status: "published" | "archived" | "flagged") {
  return apiRequest(`/admin/reviews/${id}`, { method: "PUT", body: { status } });
}

export function deleteAdminReview(id: number) {
  return apiRequest(`/admin/reviews/${id}`, { method: "DELETE" });
}

/* ---------------------------------- Blog --------------------------------- */

export type BlogPostRow = {
  id: number;
  slug: string;
  title: string;
  excerpt?: string | null;
  body?: string | null;
  category: string;
  cover_url?: string | null;
  author?: string | null;
  read_minutes?: number | null;
  featured?: boolean;
  status: "draft" | "published" | "archived";
  published_at?: string | null;
  created_at?: string | null;
};

export async function fetchBlogPosts(admin = false) {
  const payload = await apiRequest<{ data: BlogPostRow[] }>(admin ? "/admin/blog" : "/blog", {
    auth: admin,
  });
  return toList<BlogPostRow>(payload as never);
}

export function fetchBlogPost(slug: string) {
  return apiRequest<BlogPostRow>(`/blog/${encodeURIComponent(slug)}`, { auth: false });
}

export function createBlogPost(input: Partial<BlogPostRow>) {
  return apiRequest<BlogPostRow>("/admin/blog", { method: "POST", body: input });
}

export function updateBlogPost(id: number, input: Partial<BlogPostRow>) {
  return apiRequest<BlogPostRow>(`/admin/blog/${id}`, { method: "PUT", body: input });
}

export function deleteBlogPost(id: number) {
  return apiRequest(`/admin/blog/${id}`, { method: "DELETE" });
}

/* ---------------------------- Mentor earnings ---------------------------- */

export type EarningRow = {
  id: number;
  student: string;
  service: string;
  type: "chat" | "zoom";
  amount: number;
  fee: number;
  net: number;
  date: string;
  status: "Paid" | "Pending" | "Scheduled";
};

export type EarningsSummary = {
  available: number;
  pending: number;
  expected?: number;
  labels?: { pending?: Record<string, string>; expected?: Record<string, string> };
  this_month: number;
  lifetime: number;
  fee_rate: number;
  monthly: { month: string; value: number }[];
};

export async function fetchMentorEarnings() {
  const payload = await apiRequest<{ data: EarningRow[] }>("/mentor/earnings");
  return toList<EarningRow>(payload as never);
}

export function fetchMentorEarningsSummary() {
  return apiRequest<EarningsSummary>("/mentor/earnings/summary");
}

/* ------------------------------ Feedbacks -------------------------------- */

export type AdminFeedback = {
  id: number;
  student: string;
  student_initials: string;
  mentor: string;
  mentor_profile_id: number | null;
  mentor_user_id: number | null;
  mentor_suspended: boolean;
  topic: string;
  type: "chat" | "zoom";
  rating: number;
  recommend: boolean;
  comment: string;
  date: string | null;
  reasons: string[];
  repeat_count: number;
};

export type AdminFeedbackStats = {
  total: number;
  flagged: number;
  avg_rating: number | null;
  recommend_pct: number;
};

export function fetchAdminFeedbacks() {
  return fetchEnvelope<{ data: AdminFeedback[]; stats: AdminFeedbackStats }>("/admin/feedbacks");
}

/* ---------------------------- Problem reports ---------------------------- */

export type SupportReportStatus = "open" | "in_progress" | "resolved";

export type AdminSupportReport = {
  id: number;
  user: { id: number; name: string; email: string; role: string } | null;
  description: string;
  page: string | null;
  has_screenshot: boolean;
  user_agent: string | null;
  status: SupportReportStatus;
  admin_note: string | null;
  created_at: string | null;
};

export type AdminSupportReportStats = { open: number; in_progress: number; resolved: number };

export function fetchSupportReports() {
  return fetchEnvelope<{ data: AdminSupportReport[]; stats: AdminSupportReportStats }>(
    "/admin/support-reports",
  );
}

export function updateSupportReport(
  id: number,
  body: { status?: SupportReportStatus; admin_note?: string | null },
) {
  return apiRequest<{ report: AdminSupportReport }>(`/admin/support-reports/${id}`, {
    method: "PUT",
    body,
  });
}

/** Screenshots live on the private disk, so they are fetched with the bearer token and shown as an object URL. */
export async function fetchSupportReportScreenshot(id: number) {
  const token = getAuthToken();
  const response = await fetch(`${API_BASE_URL}/admin/support-reports/${id}/screenshot`, {
    headers: token ? { Authorization: `Bearer ${token}` } : undefined,
  });
  if (!response.ok) throw new ApiError("Could not load the screenshot.", response.status);
  return URL.createObjectURL(await response.blob());
}

/* -------------------------- Student directory ---------------------------- */

export type DirectoryStudent = {
  id: number;
  name: string;
  initials: string;
  university: string | null;
  field: string | null;
  study_year: number | null;
  country: string | null;
};

export async function fetchStudentDirectory() {
  const payload = await apiRequest<{ data: DirectoryStudent[] }>("/students");
  return toList<DirectoryStudent>(payload as never);
}

export type AdminContactMessage = {
  id: number;
  name: string;
  email: string;
  subject: string | null;
  message: string;
  status: "new" | "handled";
  email_status: string | null;
  created_at: string | null;
};

export function fetchContactMessages() {
  return fetchEnvelope<{ data: AdminContactMessage[]; stats: { new: number } }>(
    "/admin/contact-messages",
  );
}

export function updateContactMessage(id: number, status: "new" | "handled") {
  return apiRequest(`/admin/contact-messages/${id}`, { method: "PUT", body: { status } });
}
