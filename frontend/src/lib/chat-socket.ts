import { getRealtimeConnection, type SocketStatus } from "@/lib/realtime";
import type { MessageDto } from "@/lib/sessions-api";

type MessageSentPayload = {
  message?: MessageDto;
};

export function subscribeToConversationMessages(
  conversationId: number,
  onMessage: (message: MessageDto) => void,
  onStatus?: (status: SocketStatus) => void,
) {
  const connection = getRealtimeConnection();
  if (!connection) {
    onStatus?.("unavailable");
    return null;
  }

  const channelName = `conversation.${conversationId}`;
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
  channel.listen(".message.sent", (payload: MessageSentPayload) => {
    if (payload.message) onMessage(payload.message);
  });

  return () => {
    window.clearTimeout(timeout);
    stopConnectionStatus();
    connection.leave(channelName);
  };
}
