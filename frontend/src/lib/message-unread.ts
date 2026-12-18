import { useEffect } from "react";
import { useQuery, useQueryClient } from "@tanstack/react-query";

import { useAuth } from "@/lib/auth";
import { messagesApi } from "@/lib/sessions-api";
import { useNotifications } from "@/lib/notifications-store";

/** Shared with the provider dashboard card so the sidebar badge and the card can never disagree. */
export const CONVERSATIONS_UNREAD_KEY = ["mentor", "dash", "conversations"] as const;

/**
 * Total unread chat messages for the signed-in user (PROVIDER-M-2 / D-4). It refreshes when a new
 * notification arrives over the realtime channel (every message creates one), on window focus, when
 * a thread is opened, and on a 30 s safety poll so a missed socket event reconciles by itself.
 */
export function useMessageUnread(): number {
  const auth = useAuth();
  const qc = useQueryClient();
  const { notifications, unreadCount } = useNotifications();
  const enabled = !!auth.user && auth.user.role !== "admin";
  const q = useQuery({
    queryKey: CONVERSATIONS_UNREAD_KEY,
    queryFn: messagesApi.conversations,
    enabled,
    refetchInterval: 30_000,
    refetchOnWindowFocus: true,
    staleTime: 5_000,
  });
  const newest = notifications[0]?.id ?? 0;
  useEffect(() => {
    if (enabled) void qc.invalidateQueries({ queryKey: CONVERSATIONS_UNREAD_KEY });
  }, [enabled, newest, unreadCount, qc]);
  return (q.data ?? []).reduce((sum, c) => sum + (c.unread_count ?? 0), 0);
}
