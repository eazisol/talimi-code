import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { Download } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { ModeBadge } from "@/components/billing/ModeBadge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Dialog, DialogContent, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { errorMessage } from "@/lib/api";
import { useI18n } from "@/lib/i18n";
import { fmt, money, useStripeText } from "@/lib/i18n/stripe-payments";
import { stripeApi, type StripeOrder } from "@/lib/stripe-api";

const STATUSES = [
  "pending",
  "paid",
  "failed",
  "canceled",
  "expired",
  "partially_refunded",
  "refunded",
  "disputed",
];

/** Admin > Orders: Stripe transactions, reports, refunds and the payout-readiness checklist. Same shared page, no second module. */
export function StripeTransactions() {
  const x = useStripeText();
  const { lang } = useI18n();
  const [filters, setFilters] = useState({ status: "", kind: "", currency: "", mode: "" });
  const [openId, setOpenId] = useState<number | null>(null);
  const clean = Object.fromEntries(Object.entries(filters).filter(([, v]) => v));
  const report = useQuery({ queryKey: ["admin-pay-report"], queryFn: stripeApi.adminReport });
  const list = useQuery({
    queryKey: ["admin-stripe-orders", clean],
    queryFn: () => stripeApi.adminOrders(clean),
  });
  const payouts = useQuery({ queryKey: ["admin-payouts"], queryFn: stripeApi.adminPayouts });
  const rows = (list.data ?? []).map((r) => r.detail);

  return (
    <div className="mt-8 space-y-4" data-testid="stripe-transactions">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h2 className="font-display text-xl font-bold">{x.adminTitle}</h2>
          <p className="text-sm text-muted-foreground">{x.adminHint}</p>
        </div>
        <div className="flex items-center gap-2">
          {report.data?.mode && (
            <Badge variant="secondary">
              {x.mode}: {report.data.mode === "live" ? x.modeLive : x.modeTest}
            </Badge>
          )}
          <Button
            variant="outline"
            size="sm"
            onClick={() => void stripeApi.exportCsv().catch(() => toast.error(x.refundFailed))}
          >
            <Download className="me-1 h-4 w-4" /> {x.exportCsv}
          </Button>
        </div>
      </div>

      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-testid="stripe-report">
        {(report.data?.by_currency ?? []).map((c) => (
          <Card
            key={`${c.mode}-${c.currency}`}
            className="space-y-1 p-4 text-sm shadow-soft"
            data-testid={`stripe-report-${c.mode}-${c.currency}`}
          >
            <p className="flex items-center gap-2 font-semibold">
              {c.currency}
              <ModeBadge mode={c.mode} />
            </p>
            <Row label={x.gross} value={money(c.gross_minor, c.currency, lang)} />
            <Row label={x.net} value={money(c.net_minor, c.currency, lang)} />
            <Row label={x.vatTotal} value={money(c.vat_minor, c.currency, lang)} />
            <Row label={x.feesTotal} value={money(c.processing_fee_minor, c.currency, lang)} />
            <Row label={x.commission} value={money(c.commission_minor, c.currency, lang)} />
            <Row label={x.providerNet} value={money(c.provider_net_minor, c.currency, lang)} />
          </Card>
        ))}
        {report.data && (
          <Card className="space-y-1 p-4 text-sm shadow-soft">
            <Row label={x.activeSubs} value={String(report.data.subscriptions.active)} />
            <Row label={x.pastDueSubs} value={String(report.data.subscriptions.past_due)} />
          </Card>
        )}
      </div>

      <Card className="p-4 shadow-soft">
        <div className="mb-3 grid gap-2 sm:grid-cols-4">
          <select
            aria-label={x.environment}
            data-testid="stripe-mode-filter"
            className="h-9 rounded-md border border-input bg-background px-2 text-sm"
            value={filters.mode}
            onChange={(e) => setFilters({ ...filters, mode: e.target.value })}
          >
            <option value="">{x.allModes}</option>
            <option value="test">{x.modeTest}</option>
            <option value="live">{x.modeLive}</option>
          </select>
          <select
            aria-label={x.colStatus}
            className="h-9 rounded-md border border-input bg-background px-2 text-sm"
            value={filters.status}
            onChange={(e) => setFilters({ ...filters, status: e.target.value })}
          >
            <option value="">{x.allStatuses}</option>
            {STATUSES.map((s) => (
              <option key={s} value={s}>
                {x.status[s]}
              </option>
            ))}
          </select>
          <select
            aria-label={x.kind.subscription}
            className="h-9 rounded-md border border-input bg-background px-2 text-sm"
            value={filters.kind}
            onChange={(e) => setFilters({ ...filters, kind: e.target.value })}
          >
            <option value="">{x.allKinds}</option>
            <option value="subscription">{x.kind.subscription}</option>
            <option value="session">{x.kind.session}</option>
            <option value="chat_package">{x.kind.chat_package}</option>
          </select>
          <select
            aria-label={x.currency}
            className="h-9 rounded-md border border-input bg-background px-2 text-sm"
            value={filters.currency}
            onChange={(e) => setFilters({ ...filters, currency: e.target.value })}
          >
            <option value="">{x.allCurrencies}</option>
            <option value="USD">USD</option>
            <option value="ILS">ILS</option>
          </select>
        </div>
        <div className="overflow-x-auto">
          <table className="w-full text-sm" data-testid="stripe-orders">
            <thead>
              <tr className="text-xs text-muted-foreground">
                <th className="py-1 pe-3 text-start font-medium">#</th>
                <th className="py-1 pe-3 text-start font-medium">{x.buyer}</th>
                <th className="hidden py-1 pe-3 text-start font-medium md:table-cell">
                  {x.colItem}
                </th>
                <th className="py-1 pe-3 text-start font-medium">{x.colAmount}</th>
                <th className="py-1 pe-3 text-start font-medium">{x.colStatus}</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {rows.length === 0 && (
                <tr>
                  <td colSpan={6} className="py-6 text-center text-muted-foreground">
                    {x.noHistory}
                  </td>
                </tr>
              )}
              {rows.map((o) => (
                <tr key={o.id} className="border-t border-border/60">
                  <td className="py-2 pe-3 font-mono text-xs">{o.reference}</td>
                  <td className="py-2 pe-3">{o.buyer}</td>
                  <td className="hidden py-2 pe-3 md:table-cell">
                    {o.item} · {x.kind[o.kind]}
                  </td>
                  <td className="py-2 pe-3 font-medium">
                    {money(o.buyer_total_minor, o.currency, lang)}
                  </td>
                  <td className="py-2 pe-3">
                    <Badge variant="secondary">{x.status[o.status] ?? o.status}</Badge>{" "}
                    <ModeBadge mode={o.mode} />
                  </td>
                  <td className="py-2 text-end">
                    <Button size="sm" variant="outline" onClick={() => setOpenId(o.id)}>
                      {x.open}
                    </Button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>

      {payouts.data && (
        <Card className="space-y-3 p-4 text-sm shadow-soft" data-testid="stripe-payouts">
          <h3 className="font-semibold">{x.payoutsTitle}</h3>
          {!payouts.data.payouts_enabled && <p className="text-muted-foreground">{x.payoutsOff}</p>}
          <p className="text-xs text-muted-foreground">
            {fmt(x.holdDays, { days: payouts.data.hold_days })}
          </p>
          <ul className="space-y-1">
            {payouts.data.eligibility.map((e) => (
              <li key={e.key} className="flex items-start gap-2">
                <Badge variant={e.ok ? "default" : "secondary"} className="shrink-0">
                  {e.ok ? x.payoutsOk : x.payoutsOwner}
                </Badge>
                <span>{e.text}</span>
              </li>
            ))}
          </ul>
          {payouts.data.providers.map((p) => (
            <div key={p.provider_id} className="rounded border border-border/60 p-2">
              <p className="font-medium">{p.name}</p>
              {p.balances.map((b) => (
                <p key={b.currency} className="text-xs text-muted-foreground">
                  {b.currency}: {x.ledgerEarned} {money(b.earned_minor, b.currency, lang)} ·{" "}
                  {x.ledgerClawback} {money(Math.abs(b.clawback_minor), b.currency, lang)}
                </p>
              ))}
            </div>
          ))}
        </Card>
      )}

      <OrderDialog id={openId} onClose={() => setOpenId(null)} />
    </div>
  );
}

function Row({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex justify-between gap-2">
      <span className="text-muted-foreground">{label}</span>
      <span className="font-medium">{value}</span>
    </div>
  );
}

function OrderDialog({ id, onClose }: { id: number | null; onClose: () => void }) {
  const x = useStripeText();
  const { lang } = useI18n();
  const qc = useQueryClient();
  const [amount, setAmount] = useState("");
  const [reason, setReason] = useState("buyer_requested");
  const [note, setNote] = useState("");
  const [confirm, setConfirm] = useState(false);
  const q = useQuery({
    queryKey: ["admin-order", id],
    queryFn: () => stripeApi.adminOrder(id as number),
    enabled: id !== null,
  });
  const o: StripeOrder | undefined = q.data;
  const refundable = o ? o.buyer_total_minor - o.refunded_minor : 0;
  const canRefund = !!o && ["paid", "partially_refunded"].includes(o.status) && refundable > 0;
  const refund = useMutation({
    mutationFn: () =>
      stripeApi.adminRefund(id as number, {
        ...(amount.trim() ? { amount_minor: Math.round(Number(amount) * 100) } : {}),
        reason,
        note: note || undefined,
        confirm: true,
      }),
    onSuccess: () => {
      toast.success(x.refundDone);
      setAmount("");
      setNote("");
      setConfirm(false);
      void qc.invalidateQueries({ queryKey: ["admin-order", id] });
      void qc.invalidateQueries({ queryKey: ["admin-stripe-orders"] });
      void qc.invalidateQueries({ queryKey: ["admin-pay-report"] });
    },
    onError: (e) => toast.error(errorMessage(e, x.refundFailed)),
  });
  return (
    <Dialog open={id !== null} onOpenChange={(open) => !open && onClose()}>
      <DialogContent
        className="max-h-[90vh] max-w-xl overflow-y-auto"
        data-testid="admin-order-dialog"
      >
        <DialogHeader>
          <DialogTitle>{o?.reference}</DialogTitle>
        </DialogHeader>
        {o && (
          <div className="space-y-3 text-sm">
            <p>
              {o.buyer} · {o.buyer_email}{" "}
              <ModeBadge mode={o.mode} />
            </p>
            <p>
              {o.item} · {x.kind[o.kind]}
              {o.billing_interval
                ? ` · ${o.billing_interval === "yearly" ? x.yearly : x.monthly}`
                : ""}
            </p>
            {o.breakdown && (
              <dl className="space-y-1 rounded border border-border/60 p-2">
                <Row
                  label={x.priceNet}
                  value={money(o.breakdown.price_net_minor, o.currency, lang)}
                />
                <Row label={x.vat} value={money(o.breakdown.vat_minor, o.currency, lang)} />
                <Row
                  label={x.fee}
                  value={money(o.breakdown.processing_fee_minor, o.currency, lang)}
                />
                <Row label={x.total} value={money(o.buyer_total_minor, o.currency, lang)} />
                {o.kind === "session" && (
                  <Row
                    label={x.commission}
                    value={money(o.commission_minor ?? 0, o.currency, lang)}
                  />
                )}
                {o.kind === "session" && (
                  <Row
                    label={x.providerNet}
                    value={money(o.provider_net_minor ?? 0, o.currency, lang)}
                  />
                )}
                <Row label={x.refunded} value={money(o.refunded_minor, o.currency, lang)} />
              </dl>
            )}
            {o.failure_message && <p className="text-destructive">{o.failure_message}</p>}
            {(o.refunds ?? []).length > 0 && (
              <div>
                <p className="font-medium">{x.refundsList}</p>
                <ul className="text-xs text-muted-foreground">
                  {o.refunds!.map((r) => (
                    <li key={r.id}>
                      {money(r.amount_minor, o.currency, lang)} · {r.status}
                      {r.note ? ` · ${r.note}` : ""}
                    </li>
                  ))}
                </ul>
              </div>
            )}
            {canRefund && (
              <div
                className="space-y-2 rounded border border-border/60 p-3"
                data-testid="refund-form"
              >
                <p className="font-semibold">{x.refundTitle}</p>
                {o.refund_quote && (
                  <p className="text-xs text-muted-foreground">
                    {x.refundRecommendation}:{" "}
                    {x.decision[o.refund_quote.decision] ?? o.refund_quote.decision}
                    {o.refund_quote.note ? ` — ${o.refund_quote.note}` : ""}
                  </p>
                )}
                <p className="text-xs">
                  {x.remaining}: {money(refundable, o.currency, lang)}
                </p>
                <label className="block text-xs font-medium">
                  {x.refundAmount}
                  <Input
                    inputMode="decimal"
                    value={amount}
                    onChange={(e) => setAmount(e.target.value)}
                    aria-label={x.refundAmount}
                  />
                </label>
                <label className="block text-xs font-medium">
                  {x.refundReason}
                  <select
                    className="mt-1 h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                    value={reason}
                    onChange={(e) => setReason(e.target.value)}
                  >
                    <option value="buyer_requested">{x.reasonBuyer}</option>
                    <option value="provider_cancelled">{x.reasonProvider}</option>
                    <option value="session_completed">{x.reasonSession}</option>
                    <option value="chat_package">{x.reasonChat}</option>
                  </select>
                </label>
                <Input
                  placeholder={x.refundNote}
                  value={note}
                  maxLength={255}
                  onChange={(e) => setNote(e.target.value)}
                />
                <label className="flex items-center gap-2 text-xs">
                  <input
                    type="checkbox"
                    checked={confirm}
                    onChange={(e) => setConfirm(e.target.checked)}
                  />{" "}
                  {x.refundConfirm}
                </label>
                <Button
                  variant="destructive"
                  size="sm"
                  disabled={!confirm || refund.isPending}
                  onClick={() => refund.mutate()}
                >
                  {x.refund}
                </Button>
              </div>
            )}
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}
