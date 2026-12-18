import { apiRequest, toItem, toList } from "@/lib/api";
import { fetchEnvelope } from "@/lib/api-envelope";
import { formatDateOnly } from "@/lib/i18n-lang";

export type ForumAuthor = {
  id?: string | number;
  name: string;
  level?: string | null;
  study_year?: number | null;
  role?: "student" | "mentor" | "admin" | string | null;
  /** True only for mentors whose profile was approved (drives the Mentor badge). */
  mentor_verified?: boolean;
};

export type ForumReplyDto = {
  id: string | number;
  thread_id?: string | number;
  body: string;
  author: ForumAuthor;
  can_delete?: boolean;
  created_at?: string;
};

export type ForumThreadDto = {
  id: string | number;
  title: string;
  category: string;
  body?: string | null;
  pinned?: boolean;
  author: ForumAuthor;
  upvotes: number;
  likes: number;
  saves: number;
  replies_count?: number;
  viewer?: { upvoted?: boolean; liked?: boolean; saved?: boolean };
  replies?: ForumReplyDto[];
  can_delete?: boolean;
  can_edit?: boolean;
  last_activity_at?: string;
  created_at?: string;
};

export type ForumReportTargetType = "thread" | "reply" | "post" | "group";

export type ReactionType = "upvote" | "like" | "save";

export type ForumSort = "latest" | "active";

export type ForumThreadPage = {
  data: ForumThreadDto[];
  current_page: number;
  last_page: number;
  total: number;
};

export const forumApi = {
  threads: async (
    params: {
      category?: string;
      q?: string;
      sort?: ForumSort;
      saved?: boolean;
      page?: number;
      per_page?: number;
    } = {},
  ): Promise<ForumThreadPage> => {
    const search = new URLSearchParams();
    if (params.category && params.category !== "all") search.set("category", params.category);
    if (params.q?.trim()) search.set("q", params.q.trim());
    if (params.sort && params.sort !== "latest") search.set("sort", params.sort);
    if (params.saved) search.set("saved", "1");
    if (params.page && params.page > 1) search.set("page", String(params.page));
    if (params.per_page) search.set("per_page", String(params.per_page));
    const qs = search.toString();
    // Raw envelope: apiRequest would drop current_page/last_page/total (no "Load more").
    const payload = await fetchEnvelope<Partial<ForumThreadPage>>(
      `/forum/threads${qs ? `?${qs}` : ""}`,
    );
    const data = toList<ForumThreadDto>(payload as never);
    return {
      data,
      current_page: payload.current_page ?? params.page ?? 1,
      last_page: payload.last_page ?? 1,
      total: payload.total ?? data.length,
    };
  },
  thread: async (id: string | number) =>
    toItem<ForumThreadDto>(await apiRequest<unknown>(`/forum/threads/${id}`), "thread"),
  createThread: async (body: { title: string; category: string; body?: string }) =>
    toItem<ForumThreadDto>(
      await apiRequest<unknown>("/forum/threads", { method: "POST", body }),
      "thread",
    ),
  updateThread: async (
    id: string | number,
    body: { title?: string; category?: string; body?: string | null },
  ) =>
    toItem<ForumThreadDto>(
      await apiRequest<unknown>(`/forum/threads/${id}`, { method: "PUT", body }),
      "thread",
    ),
  deleteThread: (id: string | number) => apiRequest(`/forum/threads/${id}`, { method: "DELETE" }),
  deleteReply: (id: string | number) => apiRequest(`/forum/replies/${id}`, { method: "DELETE" }),
  reply: async (id: string | number, body: string) =>
    toItem<ForumReplyDto>(
      await apiRequest<unknown>(`/forum/threads/${id}/replies`, { method: "POST", body: { body } }),
      "reply",
    ),
  react: (id: string | number, type: ReactionType) =>
    apiRequest<{ type: ReactionType; active: boolean; count: number }>(
      `/forum/threads/${id}/reactions`,
      { method: "POST", body: { type } },
    ),
  /**
   * thread/reply use `target_id`; community group pages (no backend model yet)
   * use `target_type` post|group with a stable `target_ref` ("<group>[:<post>]").
   */
  report: (body: {
    target_type: ForumReportTargetType;
    target_id?: string | number;
    target_ref?: string;
    target_title?: string;
    reason: string;
    note?: string;
  }) => apiRequest(`/forum/reports`, { method: "POST", body }),
};

export function initialsOf(name: string) {
  return (
    name
      .split(/\s+/)
      .filter(Boolean)
      .slice(0, 2)
      .map((p) => p[0]?.toUpperCase() ?? "")
      .join("") || "?"
  );
}

const AVATAR_COLORS = ["bg-chart-1", "bg-chart-2", "bg-chart-3", "bg-chart-4", "bg-chart-5"];

export function colorFor(name: string) {
  let hash = 0;
  for (let i = 0; i < name.length; i += 1) hash = (hash * 31 + name.charCodeAt(i)) % 997;
  return AVATAR_COLORS[hash % AVATAR_COLORS.length];
}

export type TimeAgoLabels = { justNow: string; minutes: string; hours: string; days: string };

const EN_TIME: TimeAgoLabels = {
  justNow: "just now",
  minutes: "{n}m ago",
  hours: "{n}h ago",
  days: "{n}d ago",
};

/** Relative time; pass the dictionary's `communityB4.time` to localise it. */
export function timeAgo(iso?: string, labels: TimeAgoLabels = EN_TIME, locale?: string) {
  if (!iso) return labels.justNow;
  const diff = Date.now() - new Date(iso).getTime();
  if (Number.isNaN(diff)) return labels.justNow;
  const mins = Math.floor(diff / 60000);
  if (mins < 1) return labels.justNow;
  if (mins < 60) return labels.minutes.replace("{n}", String(mins));
  const hours = Math.floor(mins / 60);
  if (hours < 24) return labels.hours.replace("{n}", String(hours));
  const days = Math.floor(hours / 24);
  if (days < 30) return labels.days.replace("{n}", String(days));
  return formatDateOnly(iso);
}

/** The Mentor badge is shown only for mentors whose profile is approved. */
export function isVerifiedMentor(author?: ForumAuthor | null) {
  return author?.role === "mentor" && author.mentor_verified === true;
}

/* ----------------------------- Admin moderation ---------------------------- */

export type AdminForumStats = {
  threads: number;
  replies: number;
  hidden: number;
  open_reports: number;
};

export type AdminForumThread = {
  id: number;
  title: string;
  category: string;
  author: string;
  replies: number;
  pinned: boolean;
  status: "published" | "hidden";
  reported: boolean;
  last_activity: string | null;
  created_at?: string;
};

export type AdminForumReport = {
  id: number;
  target_type: ForumReportTargetType;
  target_id: number;
  /** Stable reference for group pages ("<group-id>[:<post-id>]"). */
  target_ref?: string | null;
  target_title: string | null;
  reason: string;
  note: string | null;
  status: "open" | "reviewed" | "dismissed";
  /** What the moderator did when resolving the report. */
  action?: AdminForumReportAction;
  reported_by: string;
  created_at?: string;
};

export type AdminForumReportAction = "none" | "hide" | "delete" | "ban";

export const adminForumApi = {
  // apiRequest already unwraps the `data` envelope.
  stats: () => apiRequest<AdminForumStats>("/admin/forum/stats"),
  threads: async (params: { q?: string; status?: string } = {}) => {
    const search = new URLSearchParams();
    if (params.q?.trim()) search.set("q", params.q.trim());
    if (params.status && params.status !== "all") search.set("status", params.status);
    const qs = search.toString();
    return toList<AdminForumThread>(
      (await apiRequest<unknown>(`/admin/forum/threads${qs ? `?${qs}` : ""}`)) as never,
    );
  },
  updateThread: (id: number, body: { pinned?: boolean; status?: "published" | "hidden" }) =>
    apiRequest(`/admin/forum/threads/${id}`, { method: "PUT", body }),
  deleteThread: (id: number) => apiRequest(`/admin/forum/threads/${id}`, { method: "DELETE" }),
  reports: async (params: { status?: string; type?: string; page?: number } = {}) => {
    const search = new URLSearchParams();
    if (params.status && params.status !== "all") search.set("status", params.status);
    if (params.type && params.type !== "all") search.set("type", params.type);
    if (params.page && params.page > 1) search.set("page", String(params.page));
    const qs = search.toString();
    const payload = await fetchEnvelope<Partial<ForumThreadPage>>(
      `/admin/forum/reports${qs ? `?${qs}` : ""}`,
    );
    const data = toList<AdminForumReport>(payload as never);
    return {
      data,
      current_page: payload.current_page ?? 1,
      last_page: payload.last_page ?? 1,
      total: payload.total ?? data.length,
    };
  },
  updateReport: async (
    id: number,
    body: { status: "open" | "reviewed" | "dismissed"; action?: AdminForumReportAction },
  ) =>
    toItem<AdminForumReport>(
      await apiRequest<unknown>(`/admin/forum/reports/${id}`, { method: "PUT", body }),
    ),
};
