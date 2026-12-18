import { dateLocale } from "@/lib/i18n-lang";
import { apiRequest, toList } from "@/lib/api";

export type SessionType = "zoom" | "chat";
export type SessionStatusApi = "pending" | "upcoming" | "completed" | "cancelled" | "declined";

export type SessionDto = {
  id: number;
  type: SessionType;
  status: SessionStatusApi;
  scheduled_at: string;
  date: string;
  time: string;
  duration_minutes: number;
  timezone?: string;
  topic?: string | null;
  note?: string | null;
  meeting_url?: string | null;
  price: number;
  payment_status?: string;
  currency?: string;
  cancel_reason?: string | null;
  mentor: { id: number; slug?: string; name?: string };
  student: { id: number; name?: string; email?: string };
  review?: { id: number; rating: number; comment?: string | null; status: string } | null;
};

export type MentorStudentDto = {
  id: number;
  name: string;
  email?: string | null;
  level?: number | null;
  sessions_count: number;
  /** Upcoming + completed sessions: a student is "active" when this is above 0. */
  confirmed_count?: number;
  completed_count: number;
  total_spent: number;
  /** Net earnings after the platform fee (same figure as the Earnings page). */
  earned_net?: number;
  last_session_at?: string | null;
  next_session_at?: string | null;
};

export type ReviewDto = {
  id: number;
  session_id: number;
  rating: number;
  comment?: string | null;
  tags?: string[];
  status: "published" | "archived" | "flagged";
  admin_reviewed?: boolean;
  student: { id: number; name?: string };
  mentor_slug?: string | null;
  created_at?: string;
};

export type ConversationDto = {
  id: number;
  subject?: string | null;
  last_message_at?: string | null;
  mentor_slug?: string | null;
  counterpart: { id: number; name?: string; role?: string };
  unread_count: number;
  last_message?: { id: number; body: string; sender_id: number; created_at: string } | null;
};

export type MessageDto = {
  id: number;
  conversation_id: number;
  sender_id: number;
  sender_name?: string;
  body: string;
  read_at?: string | null;
  created_at: string;
  /** Present on send responses: false when Reverb/broadcast threw (message still saved). */
  broadcasted?: boolean;
  /** A provider's booking offer or payment request shown as a card (the body is only a short label). */
  offer?: import("@/lib/offers-api").ChatOfferDto | null;
  /** A Zoom video meeting card (never contains a join or host link). */
  meeting?: import("@/lib/meetings-api").MeetingDto | null;
};

export type DueCardDto = {
  id: number;
  deck_id: number;
  front: string;
  back: string;
  repetitions: number;
  interval_days: number;
  ease_factor: number;
  due_at?: string | null;
  last_reviewed_at?: string | null;
};

export type StudyStatsDto = {
  total: number;
  due: number;
  learning: number;
  mastered: number;
  reviewed_today: number;
};

export type BookingInput = {
  mentor: string;
  date: string;
  time: string;
  type: SessionType;
  duration_minutes?: number;
  topic?: string;
  note?: string;
};

export const sessionsApi = {
  list: async (
    params: { scope?: "student" | "mentor"; status?: string; upcoming?: boolean } = {},
  ) => {
    const search = new URLSearchParams();
    if (params.scope) search.set("scope", params.scope);
    if (params.status) search.set("status", params.status);
    if (params.upcoming) search.set("upcoming", "1");
    const query = search.toString();
    return toList<SessionDto>(
      (await apiRequest<unknown>(`/sessions${query ? `?${query}` : ""}`)) as never,
    );
  },
  book: (body: BookingInput) => apiRequest<SessionDto>("/sessions", { method: "POST", body }),
  act: (
    id: number,
    action: "accept" | "decline" | "cancel" | "complete",
    extra: { reason?: string; meeting_url?: string } = {},
  ) => apiRequest<SessionDto>(`/sessions/${id}`, { method: "POST", body: { action, ...extra } }),
  get: (id: number | string) => apiRequest<SessionDto>(`/sessions/${id}`),
  /** The provider sends the session's meeting link (or a pasted https link) to the student in chat. */
  shareLink: (id: number, meetingUrl?: string) =>
    apiRequest<{ conversation_id: number; message: MessageDto; session: SessionDto }>(
      `/sessions/${id}/share-link`,
      { method: "POST", body: meetingUrl ? { meeting_url: meetingUrl } : {} },
    ),
  students: async () =>
    toList<MentorStudentDto>((await apiRequest<unknown>("/mentor/students")) as never),
};

export const reviewsApi = {
  list: async (params: { mentor?: string; mine?: boolean } = {}) => {
    const search = new URLSearchParams();
    if (params.mentor) search.set("mentor", params.mentor);
    if (params.mine) search.set("mine", "1");
    const query = search.toString();
    // The public profile is rendered for guests (and on the server), so it uses the open endpoint.
    if (params.mentor && !params.mine) {
      return toList<ReviewDto>(
        (await apiRequest<unknown>(
          `/mentors/${encodeURIComponent(params.mentor)}/reviews`,
        )) as never,
      );
    }
    return toList<ReviewDto>(
      (await apiRequest<unknown>(`/reviews${query ? `?${query}` : ""}`)) as never,
    );
  },
  create: (
    sessionId: number | string,
    body: { rating: number; comment?: string; tags?: string[]; recommend?: boolean },
  ) => apiRequest<ReviewDto>(`/sessions/${sessionId}/review`, { method: "POST", body }),
  setStatus: (id: number, status: "published" | "archived" | "flagged") =>
    apiRequest<ReviewDto>(`/reviews/${id}`, { method: "PUT", body: { status } }),
};

export type StudentRatingDto = {
  id: number;
  session_id: number;
  rating: number;
  comment: string | null;
  status: string | null;
};

/** Provider -> student rating. Private by default (provider and admins only). */
export const studentRatingsApi = {
  get: (sessionId: number | string) =>
    apiRequest<StudentRatingDto | null>(`/sessions/${sessionId}/student-rating`),
  /** Ratings other providers gave this student; only providers who work with the student may read them. */
  forStudent: (studentId: number | string) =>
    apiRequest<{
      count: number;
      average: number | null;
      ratings: { id: number; rating: number; comment: string | null; mine: boolean }[];
    }>(`/mentor/students/${studentId}/ratings`),
  save: (sessionId: number | string, body: { rating: number; comment?: string }) =>
    apiRequest<StudentRatingDto>(`/sessions/${sessionId}/student-rating`, {
      method: "POST",
      body,
    }),
};

export const feedbackApi = {
  send: (body: {
    message: string;
    about_user_id?: number;
    category?: "general" | "complaint" | "suggestion";
  }) => apiRequest<{ id: number }>("/feedback", { method: "POST", body }),
};

export type InsightsDto = {
  consent_required: boolean;
  workload: {
    exams_next_7_days: number;
    items_due_next_7_days: number;
    busy_period: boolean;
  } | null;
  study_plan: {
    kind: string;
    id: number;
    title: string;
    days_left: number;
    suggested_minutes_per_day: number;
  }[];
  suggestions: { type: string }[];
  time_management?: { key: string; data: Record<string, string | number> }[];
  recommendations_opted_out?: boolean;
  providers: {
    slug: string;
    name: string | null;
    profession: string | null;
    languages: string[];
    rating_avg: number;
    rating_count: number;
    has_availability: boolean;
    book_path: string;
  }[];
};

export type RecommendationPrefsDto = {
  enabled: boolean;
  expertise: string | null;
  language: string | null;
  available_only: boolean;
  max_price: number | null;
  gender_preference: string | null;
  reminder_frequency: string | null;
  recommendation_frequency: string | null;
  sensitive_filters_enabled: boolean;
  saved: boolean;
};

export const recommendationPrefsApi = {
  get: () => apiRequest<RecommendationPrefsDto>("/assistant/recommendation-preferences"),
  save: (body: Partial<Omit<RecommendationPrefsDto, "sensitive_filters_enabled" | "saved">>) =>
    apiRequest<RecommendationPrefsDto>("/assistant/recommendation-preferences", {
      method: "PUT",
      body,
    }),
  erase: () =>
    apiRequest<RecommendationPrefsDto>("/assistant/recommendation-preferences", {
      method: "DELETE",
    }),
};

export const insightsApi = {
  get: (params: { expertise?: string; language?: string } = {}) => {
    const q = new URLSearchParams();
    if (params.expertise) q.set("expertise", params.expertise);
    if (params.language) q.set("language", params.language);
    return apiRequest<InsightsDto>(`/assistant/insights${q.size ? `?${q}` : ""}`);
  },
  feedback: (type: string, action: "accepted" | "dismissed") =>
    apiRequest("/assistant/suggestions/feedback", { method: "POST", body: { type, action } }),
};

export const messagesApi = {
  conversations: async () =>
    toList<ConversationDto>((await apiRequest<unknown>("/conversations")) as never),
  start: (body: { mentor?: string; user_id?: number; subject?: string; body?: string }) =>
    apiRequest<ConversationDto>("/conversations", { method: "POST", body }),
  thread: (id: number) =>
    apiRequest<{ conversation: ConversationDto; messages: MessageDto[]; me?: number }>(
      `/conversations/${id}`,
    ),
  poll: (id: number, afterId: number, signal?: AbortSignal) =>
    apiRequest<{ messages: MessageDto[]; me?: number }>(
      `/conversations/${id}/poll?after_id=${afterId}`,
      { signal },
    ),
  send: (id: number, text: string) =>
    apiRequest<MessageDto>(`/conversations/${id}/messages`, {
      method: "POST",
      body: { body: text },
    }),
};

export const studyApi = {
  due: async (params: { deckId?: string | number; limit?: number } = {}) => {
    const search = new URLSearchParams();
    if (params.deckId !== undefined) search.set("deck_id", String(params.deckId));
    if (params.limit) search.set("limit", String(params.limit));
    const query = search.toString();
    return toList<DueCardDto>(
      (await apiRequest<unknown>(`/study/due${query ? `?${query}` : ""}`)) as never,
    );
  },
  stats: () => apiRequest<StudyStatsDto>("/study/stats"),
  review: (id: number, grade: 0 | 3 | 4 | 5) =>
    apiRequest<DueCardDto>(`/study/cards/${id}/review`, { method: "POST", body: { grade } }),
};

/**
 * "2026-08-21T14:00:00Z" -> { date: "Aug 21, 2026", time: "5:00 PM", tz: "GMT+3" }
 *
 * With a booking timezone (the provider's) the time is shown in that zone, matching the
 * booking widget; without one it falls back to the viewer's zone. Either way the zone is
 * returned as a label so a time is never shown without saying whose clock it is.
 */
export function formatSession(iso?: string | null, timeZone?: string | null) {
  if (!iso) return { date: "—", time: "—", tz: "" };
  const d = new Date(iso);
  const zone = (candidate?: string | null) => {
    if (!candidate) return undefined;
    try {
      new Intl.DateTimeFormat(undefined, { timeZone: candidate });
      return candidate;
    } catch {
      return undefined;
    }
  };
  const tz = zone(timeZone);
  const dateOpts = { month: "short", day: "numeric", year: "numeric", timeZone: tz } as const;
  const timeOpts = { hour: "numeric", minute: "2-digit", timeZone: tz } as const;
  const label =
    new Intl.DateTimeFormat(dateLocale(), { timeZoneName: "short", timeZone: tz })
      .formatToParts(d)
      .find((part) => part.type === "timeZoneName")?.value ?? "";
  return {
    date: d.toLocaleDateString(dateLocale(), dateOpts),
    time: d.toLocaleTimeString(dateLocale(), timeOpts),
    tz: label,
  };
}

/** True while the session start is still in the future (it cannot be completed yet). */
export function sessionNotStarted(iso?: string | null, now: number = Date.now()) {
  return !!iso && new Date(iso).getTime() > now;
}

export function initialsOf(name?: string | null) {
  return (
    (name ?? "")
      .split(/\s+/)
      .slice(0, 2)
      .map((p) => p[0]?.toUpperCase() ?? "")
      .join("") || "?"
  );
}

export const AVATAR_TINTS = ["bg-chart-1", "bg-chart-2", "bg-chart-3", "bg-chart-4", "bg-chart-5"];
