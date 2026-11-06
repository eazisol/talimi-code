import { errorMessage, tx } from "@/lib/i18n-app";
import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
  type ReactNode,
} from "react";
import { toast } from "sonner";
import { useAuth } from "@/lib/auth";
import {
  mergeNotification,
  NOTIFICATIONS_CHANGED_EVENT,
  notificationsApi,
  type AppNotificationDto,
  type NotificationChangedDetail,
} from "@/lib/notifications-api";
import { subscribeToUserNotifications } from "@/lib/notifications-socket";
import type { SocketStatus } from "@/lib/realtime";

/**
 * Single source of truth for notifications.
 *
 * One fetch and one websocket subscription per session, shared by every badge
 * and list in the app, so the header bell, the sidebar counter and the
 * notifications page can never drift apart.
 */

const LIST_LIMIT = 100;
/** Fallback poll used only while the socket is not delivering. */
const POLL_INTERVAL_MS = 30_000;

export type NotificationsContextValue = {
  notifications: AppNotificationDto[];
  unreadCount: number;
  loading: boolean;
  error: string;
  status: SocketStatus | "idle";
  /** True while updates arrive over the websocket rather than polling. */
  live: boolean;
  refresh: () => Promise<void>;
  markRead: (id: number) => Promise<void>;
  markAllRead: () => Promise<void>;
};

const NotificationsContext = createContext<NotificationsContextValue | null>(null);

const EMPTY: NotificationsContextValue = {
  notifications: [],
  unreadCount: 0,
  loading: false,
  error: "",
  status: "idle",
  live: false,
  refresh: async () => undefined,
  markRead: async () => undefined,
  markAllRead: async () => undefined,
};

export function NotificationsProvider({ children }: { children: ReactNode }) {
  const auth = useAuth();
  const userId = Number(auth.user?.id);
  const enabled = auth.isAuthenticated && Number.isFinite(userId) && userId > 0;

  const [notifications, setNotifications] = useState<AppNotificationDto[]>([]);
  const [unreadCount, setUnreadCount] = useState(0);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [status, setStatus] = useState<SocketStatus | "idle">("idle");

  /** Ids already toasted, so a refetch never re-announces an old notification. */
  const announced = useRef<Set<number>>(new Set());
  const seeded = useRef(false);

  const applyPayload = useCallback((incoming: AppNotificationDto[], count: number) => {
    setNotifications(incoming);
    setUnreadCount(count);
    if (!seeded.current) {
      // First load is history, not news — never toast it.
      incoming.forEach((notification) => announced.current.add(notification.id));
      seeded.current = true;
    }
  }, []);

  const refresh = useCallback(async () => {
    if (!enabled) return;
    try {
      const payload = await notificationsApi.list({ limit: LIST_LIMIT });
      applyPayload(payload.notifications, payload.unread_count);
      setError("");
    } catch (cause) {
      setError(errorMessage(cause, tx("Could not load notifications.")));
    }
  }, [applyPayload, enabled]);

  // Initial load / reset on sign-out.
  useEffect(() => {
    if (!enabled) {
      setNotifications([]);
      setUnreadCount(0);
      setStatus("idle");
      setError("");
      announced.current.clear();
      seeded.current = false;
      return;
    }

    let active = true;
    setLoading(true);
    notificationsApi
      .list({ limit: LIST_LIMIT })
      .then((payload) => {
        if (!active) return;
        applyPayload(payload.notifications, payload.unread_count);
        setError("");
      })
      .catch((cause) => {
        if (active) setError(errorMessage(cause, tx("Could not load notifications.")));
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [applyPayload, enabled, userId]);

  // Realtime: one private user channel for the whole app.
  useEffect(() => {
    if (!enabled) return;

    const unsubscribe = subscribeToUserNotifications(
      userId,
      (payload) => {
        const incoming = payload.notification;

        if (incoming) {
          setNotifications((current) => mergeNotification(current, incoming).slice(0, LIST_LIMIT));

          if (!announced.current.has(incoming.id) && !incoming.read_at) {
            announced.current.add(incoming.id);
            toast(incoming.title, { description: incoming.body ?? undefined });
          }
        }

        if (typeof payload.unread_count === "number") {
          setUnreadCount(payload.unread_count);
        } else if (incoming && !incoming.read_at) {
          setUnreadCount((count) => count + 1);
        }
      },
      setStatus,
    );

    return () => {
      unsubscribe?.();
    };
  }, [enabled, userId]);

  const live = status === "subscribed";

  // Fallback polling whenever the socket is not carrying updates, so a badge
  // still appears when Reverb is unreachable.
  useEffect(() => {
    if (!enabled || live) return;

    const timer = window.setInterval(() => {
      void refresh();
    }, POLL_INTERVAL_MS);

    return () => window.clearInterval(timer);
  }, [enabled, live, refresh]);

  // Refresh on tab focus — cheap catch-up for anything missed while hidden.
  useEffect(() => {
    if (!enabled) return;

    const onVisible = () => {
      if (document.visibilityState === "visible") void refresh();
    };

    document.addEventListener("visibilitychange", onVisible);
    window.addEventListener("focus", onVisible);
    return () => {
      document.removeEventListener("visibilitychange", onVisible);
      window.removeEventListener("focus", onVisible);
    };
  }, [enabled, refresh]);

  // Keep in step with any direct notificationsApi call elsewhere in the app.
  useEffect(() => {
    const onChanged = (event: Event) => {
      const detail = (event as CustomEvent<NotificationChangedDetail>).detail;
      if (!detail) return;
      if (typeof detail.unread_count === "number") setUnreadCount(detail.unread_count);
      if (detail.notification) {
        setNotifications((current) => mergeNotification(current, detail.notification!));
      }
    };

    window.addEventListener(NOTIFICATIONS_CHANGED_EVENT, onChanged);
    return () => window.removeEventListener(NOTIFICATIONS_CHANGED_EVENT, onChanged);
  }, []);

  const markRead = useCallback(
    async (id: number) => {
      // Optimistic: the badge should drop the moment the row is opened.
      let wasUnread = false;
      setNotifications((current) =>
        current.map((notification) => {
          if (notification.id !== id || notification.read_at) return notification;
          wasUnread = true;
          return { ...notification, read_at: new Date().toISOString() };
        }),
      );
      if (wasUnread) setUnreadCount((count) => Math.max(0, count - 1));

      try {
        const result = await notificationsApi.markRead(id);
        setNotifications((current) => mergeNotification(current, result.notification));
        setUnreadCount(result.unread_count);
      } catch {
        void refresh();
      }
    },
    [refresh],
  );

  const markAllRead = useCallback(async () => {
    const now = new Date().toISOString();
    setUnreadCount(0);
    setNotifications((current) =>
      current.map((notification) => ({ ...notification, read_at: notification.read_at ?? now })),
    );

    try {
      const result = await notificationsApi.markAllRead();
      setUnreadCount(result.unread_count);
    } catch (cause) {
      toast.error(errorMessage(cause, tx("Could not mark notifications read.")));
      void refresh();
    }
  }, [refresh]);

  const value = useMemo<NotificationsContextValue>(
    () => ({
      notifications,
      unreadCount,
      loading,
      error,
      status,
      live,
      refresh,
      markRead,
      markAllRead,
    }),
    [notifications, unreadCount, loading, error, status, live, refresh, markRead, markAllRead],
  );

  return <NotificationsContext.Provider value={value}>{children}</NotificationsContext.Provider>;
}

export function useNotifications(): NotificationsContextValue {
  return useContext(NotificationsContext) ?? EMPTY;
}
