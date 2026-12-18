import { apiRequest } from "@/lib/api";

/** Provider booking offers and payment requests inside a conversation. No payment is ever processed by these endpoints. */
export type ChatOfferDto = {
  id: number;
  conversation_id: number;
  kind: "booking" | "payment";
  status: "pending" | "accepted" | "declined" | "cancelled" | "expired";
  title: string | null;
  description: string | null;
  session_type: "zoom" | "chat" | null;
  duration_minutes: number | null;
  amount_cents: number | null;
  message_quantity: number | null;
  package: {
    status: string;
    total: number;
    used: number;
    remaining: number;
    active: boolean;
    counting_rule_confirmed: boolean;
  } | null;
  currency: string | null;
  currency_confirmed: boolean;
  slots: string[] | null;
  timezone: string | null;
  selected_slot: string | null;
  session_id: number | null;
  expires_at: string | null;
  responded_at: string | null;
  created_at: string;
  created_by: number;
  can_respond: boolean;
  can_cancel: boolean;
  payment_processed: boolean;
  paid?: boolean;
  can_pay?: boolean;
};

export type OfferSlotDay = { date: string; weekday: number; slots: string[] };

export type OfferSlots = {
  timezone: string;
  days: OfferSlotDay[];
  prices: { zoom: number; chat: number };
};

export type OfferHistoryEntry = {
  id: number;
  action: string;
  from_status: string | null;
  to_status: string | null;
  actor: string | null;
  created_at: string;
};

export const offersApi = {
  slots: (conversationId: number) =>
    apiRequest<OfferSlots>(`/conversations/${conversationId}/offer-slots`),
  createBooking: (
    conversationId: number,
    body: {
      type: "zoom" | "chat";
      duration_minutes: number;
      slots: string[];
      title?: string;
      description?: string;
    },
    key: string,
  ) =>
    apiRequest<ChatOfferDto>(`/conversations/${conversationId}/offers`, {
      method: "POST",
      body: { kind: "booking", ...body },
      headers: { "Idempotency-Key": key },
    }),
  createPayment: (
    conversationId: number,
    body: {
      amount_cents: number;
      message_quantity?: number;
      title?: string;
      description?: string;
      currency?: "USD" | "ILS";
    },
    key: string,
  ) =>
    apiRequest<ChatOfferDto>(`/conversations/${conversationId}/offers`, {
      method: "POST",
      body: { kind: "payment", ...body },
      headers: { "Idempotency-Key": key },
    }),
  accept: (id: number, slot?: string) =>
    apiRequest<ChatOfferDto>(`/offers/${id}/accept`, {
      method: "POST",
      body: slot ? { slot } : {},
    }),
  pay: (id: number) =>
    apiRequest<{ order_id: number; checkout_url: string }>(`/offers/${id}/pay`, { method: "POST" }),
  decline: (id: number) => apiRequest<ChatOfferDto>(`/offers/${id}/decline`, { method: "POST" }),
  cancel: (id: number) => apiRequest<ChatOfferDto>(`/offers/${id}/cancel`, { method: "POST" }),
  history: (id: number) => apiRequest<OfferHistoryEntry[]>(`/offers/${id}/history`),
};
