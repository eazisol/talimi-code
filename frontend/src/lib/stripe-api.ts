import { apiRequest, API_BASE_URL, getAuthToken } from "@/lib/api";

export type StripeOrder = {
  id: number;
  reference: string;
  invoice_number: string | null;
  kind: "subscription" | "session" | "chat_package";
  status: string;
  provider: string | null;
  mode: "test" | "live" | null;
  item: string;
  plan_code: string | null;
  billing_interval: "monthly" | "yearly" | null;
  currency: string;
  buyer_total_minor: number;
  refunded_minor: number;
  breakdown: {
    price_net_minor: number;
    vat_minor: number;
    processing_fee_minor: number;
    buyer_total_minor: number;
    vat_rate_bps: number;
  } | null;
  receipt_url: string | null;
  failure_message: string | null;
  retryable: boolean;
  paid_at: string | null;
  created_at: string | null;
  buyer?: string;
  buyer_email?: string;
  commission_minor?: number;
  provider_net_minor?: number;
  failure_code?: string | null;
  provider_name?: string | null;
  refunds?: {
    id: number;
    amount_minor: number;
    status: string;
    reason: string;
    note: string | null;
    created_at: string | null;
  }[];
  refund_quote?: {
    decision: string;
    note: string | null;
    refundable_minor: number;
    currency: string;
  } | null;
};

export type BillingOptions = {
  stripe_ready: boolean;
  mode: "test" | "live" | null;
  intervals: ("monthly" | "yearly")[];
  currencies: ("USD" | "ILS")[];
  default_currency: "USD" | "ILS";
};

export type SubscriptionInfo = {
  id: number;
  plan: string | null;
  plan_code: string | null;
  status: string;
  renews: boolean;
  cancel_requested_at: string | null;
  access_until: string | null;
  billing_interval: string | null;
  currency: string | null;
  payment_state: string | null;
  amount_minor: number | null;
  pending_plan: string | null;
} | null;

export const stripeApi = {
  options: () => apiRequest<BillingOptions>("/billing/options", { auth: false }),
  subscription: () => apiRequest<SubscriptionInfo>("/subscription"),
  startCheckout: (planId: string | number, interval: string, currency: string) =>
    apiRequest<{ order_id: number; checkout_url: string }>("/checkout", {
      method: "POST",
      body: { plan_id: planId, interval, currency },
    }),
  planQuote: (planId: string | number, interval: string, currency: string) =>
    apiRequest<{
      price_net_minor: number;
      vat_minor: number;
      processing_fee_minor: number;
      processing_fee_vat_minor: number;
      buyer_total_minor: number;
      trial_days: number;
    }>(`/billing/plan-quote?plan_id=${planId}&interval=${interval}&currency=${currency}`),
  order: (id: number | string) => apiRequest<StripeOrder>(`/checkout/${id}`),
  retry: (id: number) =>
    apiRequest<{ order_id: number; checkout_url: string }>(`/checkout/${id}/retry`, {
      method: "POST",
    }),
  cancelOrder: (id: number) =>
    apiRequest<StripeOrder>(`/checkout/${id}/cancel`, { method: "POST" }),
  paySession: (id: number) =>
    apiRequest<{ order_id: number; checkout_url: string }>(`/sessions/${id}/pay`, {
      method: "POST",
    }),
  history: () => apiRequest<StripeOrder[]>("/billing/history"),
  invoice: (id: number) =>
    apiRequest<StripeOrder & { buyer: { name: string; email: string }; seller: { name: string } }>(
      `/billing/invoices/${id}`,
    ),
  change: (planId: number | string) =>
    apiRequest<{ change: "upgrade" | "downgrade"; effective: "now" | "next_renewal" }>(
      "/subscription/change",
      { method: "POST", body: { plan_id: planId } },
    ),
  portal: () => apiRequest<{ url: string }>("/billing/portal", { method: "POST" }),
  // admin
  adminOrders: (q: Record<string, string>) =>
    apiRequest<{ id: number; detail: StripeOrder }[]>(
      `/admin/orders?per_page=100&provider=stripe&${new URLSearchParams(q).toString()}`,
    ),
  adminOrder: (id: number) => apiRequest<StripeOrder>(`/admin/orders/${id}`),
  adminRefund: (
    id: number,
    body: {
      amount_minor?: number;
      reason: string;
      note?: string;
      confirm: true;
      cancel_subscription?: boolean;
    },
  ) =>
    apiRequest<{ refund: { status: string }; order: StripeOrder }>(`/admin/orders/${id}/refund`, {
      method: "POST",
      body,
    }),
  adminReport: () =>
    apiRequest<{
      by_currency: {
        mode: "test" | "live";
        currency: string;
        orders: number;
        gross_minor: number;
        refunded_minor: number;
        net_minor: number;
        vat_minor: number;
        processing_fee_minor: number;
        commission_minor: number;
        provider_net_minor: number;
      }[];
      subscriptions: { active: number; past_due: number; cancel_requested: number };
      mode: string | null;
    }>("/admin/payments/report"),
  adminPayouts: () =>
    apiRequest<{
      payouts_enabled: boolean;
      hold_days: number;
      providers: {
        provider_id: number;
        name: string;
        connect: string;
        balances: {
          currency: string;
          earned_minor: number;
          clawback_minor: number;
          paid_out_minor: number;
        }[];
      }[];
      eligibility: { key: string; ok: boolean | null; text: string; owner_action?: boolean }[];
    }>("/admin/payments/payouts"),
  myPayouts: () =>
    apiRequest<{
      payouts_enabled: boolean;
      hold_days: number;
      account_status: string;
      balances: { pending: number; available: number; paid_out: number; currency: string }[];
      entries: {
        id: number;
        type: string;
        amount_minor: number;
        currency: string;
        available_at: string | null;
        created_at: string | null;
      }[];
    }>("/mentor/payouts"),
  /** Downloads the CSV with the admin's token (a plain link would not carry it). */
  exportCsv: async () => {
    const res = await fetch(`${API_BASE_URL}/admin/payments/export`, {
      headers: { Authorization: `Bearer ${getAuthToken() ?? ""}`, Accept: "text/csv" },
    });
    if (!res.ok) throw new Error("export_failed");
    const url = URL.createObjectURL(await res.blob());
    const a = document.createElement("a");
    a.href = url;
    a.download = "talimi-transactions.csv";
    a.click();
    URL.revokeObjectURL(url);
  },
};
