import { apiRequest, toItem, toList } from "@/lib/api";

export type ForumAuthor = {
  id?: string | number;
  name: string;
  level?: string | null;
  role?: "student" | "mentor" | "admin" | string | null;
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
  last_activity_at?: string;
  created_at?: string;
};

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
      page?: number;
      per_page?: number;
    } = {},
  ): Promise<ForumThreadPage> => {
    const search = new URLSearchParams();
    if (params.category && params.category !== "all") search.set("category", params.category);
    if (params.q?.trim()) search.set("q", params.q.trim());
    if (params.sort && params.sort !== "latest") search.set("sort", params.sort);
    if (params.page && params.page > 1) search.set("page", String(params.page));
    if (params.per_page) search.set("per_page", String(params.per_page));
    const qs = search.toString();
    const payload = await apiRequest<Partial<ForumThreadPage>>(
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
  report: (body: {
    target_type: "thread" | "reply";
    target_id: string | number;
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

export function timeAgo(iso?: string) {
  if (!iso) return "just now";
  const diff = Date.now() - new Date(iso).getTime();
  if (Number.isNaN(diff)) return "just now";
  const mins = Math.floor(diff / 60000);
  if (mins < 1) return "just now";
  if (mins < 60) return `${mins}m ago`;
  const hours = Math.floor(mins / 60);
  if (hours < 24) return `${hours}h ago`;
  const days = Math.floor(hours / 24);
  if (days < 30) return `${days}d ago`;
  return new Date(iso).toLocaleDateString();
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
  target_type: "thread" | "reply";
  target_id: number;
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
  stats: async () => (await apiRequest<{ data: AdminForumStats }>("/admin/forum/stats")).data,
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
  reports: async (status = "all") =>
    toList<AdminForumReport>(
      (await apiRequest<unknown>(
        `/admin/forum/reports${status && status !== "all" ? `?status=${status}` : ""}`,
      )) as never,
    ),
  updateReport: async (
    id: number,
    body: { status: "open" | "reviewed" | "dismissed"; action?: AdminForumReportAction },
  ) =>
    toItem<AdminForumReport>(
      await apiRequest<unknown>(`/admin/forum/reports/${id}`, { method: "PUT", body }),
    ),
};
