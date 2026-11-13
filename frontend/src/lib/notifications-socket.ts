import { getRealtimeConnection, type SocketStatus } from "@/lib/realtime";
import type { AppNotificationDto } from "@/lib/notifications-api";

export type NotificationCreatedPayload = {
  notification?: AppNotificationDto;
  unread_count?: number;
};

export function subscribeToUserNotifications(
  userId: number,
  onNotification: (payload: NotificationCreatedPayload) => void,
  onStatus?: (status: SocketStatus) => void,
) {
  const connection = getRealtimeConnection();
  if (!connection) {
    onStatus?.("unavailable");
    return null;
  }

  const channelName = `user.${userId}`;
  let subscribed = false;
  onStatus?.("connecting");

  const timeout = window.setTimeout(() => {
    if (!subscribed) onStatus?.("timeout");
  }, 6000);

  const stopConnectionStatus = connection.connector.onConnectionChange((status) => {
    if (status === "failed" || status === "disconnected") onStatus?.("error");
  });

  const channel = connection.private(channelName);
  channel.subscribed(() => {
    subscribed = true;
    window.clearTimeout(timeout);
    onStatus?.("subscribed");
  });
  channel.error(() => {
    subscribed = false;
    window.clearTimeout(timeout);
    onStatus?.("error");
  });
  channel.listen(".notification.created", onNotification);

  return () => {
    window.clearTimeout(timeout);
    stopConnectionStatus();
    connection.leave(channelName);
  };
}
