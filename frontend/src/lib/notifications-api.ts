import { apiRequest } from "@/lib/api";

export type AppNotificationDto = {
  id: number;
  type: string;
  title: string;
  body?: string | null;
  action_url?: string | null;
  data?: Record<string, unknown>;
  read_at?: string | null;
  created_at?: string;
  actor?: { id: number; name?: string; role?: string } | null;
};

export type NotificationsPayload = {
  notifications: AppNotificationDto[];
  unread_count: number;
};

export type NotificationChangedDetail = {
  unread_count?: number;
  notification?: AppNotificationDto;
};

export const NOTIFICATIONS_CHANGED_EVENT = "talimi:notifications:changed";

function emitNotificationsChanged(detail: NotificationChangedDetail) {
  if (typeof window === "undefined") return;
  window.dispatchEvent(
    new CustomEvent<NotificationChangedDetail>(NOTIFICATIONS_CHANGED_EVENT, { detail }),
  );
}

export const notificationsApi = {
  list: (params: { limit?: number; unread?: boolean } = {}) => {
    const search = new URLSearchParams();
    if (params.limit) search.set("limit", String(params.limit));
    if (params.unread) search.set("unread", "1");
    const query = search.toString();
    return apiRequest<NotificationsPayload>(`/notifications${query ? `?${query}` : ""}`);
  },
  unreadCount: () => apiRequest<{ unread_count: number }>("/notifications/unread-count"),
  markRead: async (id: number) => {
    const result = await apiRequest<{ notification: AppNotificationDto; unread_count: number }>(
      `/notifications/${id}/read`,
      { method: "POST" },
    );
    emitNotificationsChanged({
      unread_count: result.unread_count,
      notification: result.notification,
    });
    return result;
  },
  markAllRead: async () => {
    const result = await apiRequest<{ unread_count: number }>("/notifications/read-all", {
      method: "POST",
    });
    emitNotificationsChanged({ unread_count: result.unread_count });
    return result;
  },
};

export function mergeNotification(current: AppNotificationDto[], incoming: AppNotificationDto) {
  const byId = new Map(current.map((notification) => [notification.id, notification]));
  byId.set(incoming.id, { ...byId.get(incoming.id), ...incoming });
  return [...byId.values()].sort((a, b) => b.id - a.id);
}
