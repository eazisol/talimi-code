import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { ExternalLink, Printer, Receipt } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { ModeBadge } from "./ModeBadge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Dialog, DialogContent, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { errorMessage } from "@/lib/api";
import { useI18n } from "@/lib/i18n";
import { fmt, money, useStripeText } from "@/lib/i18n/stripe-payments";
import { studentApi } from "@/lib/student-api";
import { stripeApi, type StripeOrder } from "@/lib/stripe-api";

const statusTone: Record<string, string> = {
  paid: "bg-success text-primary-foreground",
  pending: "bg-chart-4 text-primary-foreground",
  failed: "bg-destructive text-destructive-foreground",
  refunded: "bg-secondary text-foreground",
  partially_refunded: "bg-secondary text-foreground",
};

/** Student billing: current Stripe subscription (change plan, update card), payment history, receipts and printable invoices. */
export function BillingPanel() {
  const x = useStripeText();
  const { lang } = useI18n();
  const qc = useQueryClient();
  const [invoiceId, setInvoiceId] = useState<number | null>(null);
  const opts = useQuery({ queryKey: ["billing-options"], queryFn: stripeApi.options });
  const sub = useQuery({ queryKey: ["subscription"], queryFn: stripeApi.subscription });
  const history = useQuery({ queryKey: ["billing-history"], queryFn: stripeApi.history });
  const plans = useQuery({ queryKey: ["plans"], queryFn: studentApi.plans });

  const change = useMutation({
    mutationFn: (planId: string | number) => stripeApi.change(planId),
    onSuccess: (r) => {
      toast.success(r.effective === "now" ? x.changeUpgrade : x.changeDowngrade);
      void qc.invalidateQueries({ queryKey: ["subscription"] });
    },
    onError: (e) => toast.error(errorMessage(e, x.changeFailed)),
  });
  const portal = useMutation({
    mutationFn: stripeApi.portal,
    onSuccess: (r) => window.location.assign(r.url),
    onError: (e) => toast.error(errorMessage(e, x.changeFailed)),
  });

  const s = sub.data;
  const paidPlans = (plans.data ?? []).filter((p) => p.price_cents > 0 && p.code !== s?.plan_code);
  const rows = history.data ?? [];

  if (!opts.data?.stripe_ready && rows.length === 0) return null;

  return (
    <Card className="mt-6 space-y-4 p-5 shadow-soft" data-testid="billing-panel">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="font-semibold">{x.billingTitle}</h3>
        {opts.data?.mode === "test" && (
          <Badge variant="secondary" data-testid="stripe-test-badge">
            {x.testMode}
          </Badge>
        )}
      </div>

      {s && s.billing_interval && (
        <div className="space-y-2 text-sm" data-testid="billing-subscription">
          <p>
            <span className="text-muted-foreground">{x.currentPlan}: </span>
            <strong>{s.plan}</strong> ·{" "}
            {s.amount_minor != null && s.currency ? money(s.amount_minor, s.currency, lang) : ""} ·{" "}
            {s.billing_interval === "yearly" ? x.yearly : x.monthly}
          </p>
          {s.payment_state === "past_due" && (
            <p role="alert" className="text-destructive" data-testid="billing-past-due">
              {x.pastDue}
            </p>
          )}
          {s.pending_plan && (
            <p className="text-muted-foreground">
              {fmt(x.scheduledChange, { plan: s.pending_plan })}
            </p>
          )}
          <div className="flex flex-wrap gap-2">
            <Button
              variant="outline"
              size="sm"
              disabled={portal.isPending}
              onClick={() => portal.mutate()}
            >
              <ExternalLink className="me-1 h-4 w-4" /> {x.manageCard}
            </Button>
          </div>
          {s.renews && paidPlans.length > 0 && (
            <div className="rounded-lg border border-border/70 p-3">
              <p className="mb-2 font-medium">{x.changePlan}</p>
              <div className="flex flex-wrap gap-2">
                {paidPlans.map((p) => (
                  <Button
                    key={p.id}
                    variant="outline"
                    size="sm"
                    disabled={change.isPending}
                    onClick={() => change.mutate(p.id)}
                  >
                    {x.changeTo}: {p.name}
                  </Button>
                ))}
              </div>
            </div>
          )}
        </div>
      )}

      <div>
        <h4 className="mb-2 flex items-center gap-2 text-sm font-semibold">
          <Receipt className="h-4 w-4" /> {x.history}
        </h4>
        {rows.length === 0 ? (
          <p className="text-sm text-muted-foreground">{x.noHistory}</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm" data-testid="billing-history">
              <thead>
                <tr className="text-start text-xs text-muted-foreground">
                  <th className="py-1 pe-3 text-start font-medium">{x.colDate}</th>
                  <th className="py-1 pe-3 text-start font-medium">{x.colItem}</th>
                  <th className="py-1 pe-3 text-start font-medium">{x.colAmount}</th>
                  <th className="py-1 pe-3 text-start font-medium">{x.colStatus}</th>
                  <th className="py-1" />
                </tr>
              </thead>
              <tbody>
                {rows.map((o) => (
                  <tr key={o.id} className="border-t border-border/60">
                    <td className="py-2 pe-3">
                      {o.created_at ? new Date(o.created_at).toLocaleDateString() : "—"}
                    </td>
                    <td className="py-2 pe-3">{o.item}</td>
                    <td className="py-2 pe-3 font-medium">
                      {money(o.buyer_total_minor, o.currency, lang)}
                    </td>
                    <td className="py-2 pe-3">
                      <Badge className={statusTone[o.status]}>
                        {x.status[o.status] ?? o.status}
                      </Badge>{" "}
                      <ModeBadge mode={o.mode} />
                    </td>
                    <td className="py-2 text-end">
                      {["paid", "partially_refunded", "refunded"].includes(o.status) && (
                        <div className="flex justify-end gap-2">
                          {o.receipt_url && (
                            <a
                              className="text-primary underline"
                              href={o.receipt_url}
                              target="_blank"
                              rel="noreferrer"
                            >
                              {x.receipt}
                            </a>
                          )}
                          <button
                            type="button"
                            className="text-primary underline"
                            onClick={() => setInvoiceId(o.id)}
                          >
                            {x.invoice}
                          </button>
                        </div>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      <InvoiceDialog id={invoiceId} onClose={() => setInvoiceId(null)} />
    </Card>
  );
}

function InvoiceDialog({ id, onClose }: { id: number | null; onClose: () => void }) {
  const x = useStripeText();
  const { lang } = useI18n();
  const q = useQuery({
    queryKey: ["billing-invoice", id],
    queryFn: () => stripeApi.invoice(id as number),
    enabled: id !== null,
  });
  const inv = q.data as (StripeOrder & { buyer: unknown; seller: { name: string } }) | undefined;
  const buyer = inv?.buyer as unknown as { name: string; email: string } | undefined;
  const b = inv?.breakdown;
  return (
    <Dialog open={id !== null} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-w-lg" data-testid="invoice-dialog">
        <DialogHeader>
          <DialogTitle>{fmt(x.invoiceTitle, { number: inv?.invoice_number ?? "" })}</DialogTitle>
        </DialogHeader>
        {inv && b && (
          <div className="space-y-3 text-sm print:text-black">
            <div className="grid grid-cols-2 gap-2">
              <div>
                <p className="text-xs text-muted-foreground">{x.seller}</p>
                <p>{inv.seller.name}</p>
              </div>
              <div>
                <p className="text-xs text-muted-foreground">{x.buyer}</p>
                <p>{buyer?.name}</p>
                <p className="text-xs">{buyer?.email}</p>
              </div>
            </div>
            <p>{inv.item}</p>
            <dl className="space-y-1 border-t pt-2">
              <Line label={x.priceNet} value={money(b.price_net_minor, inv.currency, lang)} />
              <Line
                label={`${x.vat} ${(b.vat_rate_bps / 100).toFixed(0)}%`}
                value={money(b.vat_minor, inv.currency, lang)}
              />
              {b.processing_fee_minor > 0 && (
                <Line label={x.fee} value={money(b.processing_fee_minor, inv.currency, lang)} />
              )}
              <Line
                strong
                label={x.total}
                value={money(inv.buyer_total_minor, inv.currency, lang)}
              />
              {inv.refunded_minor > 0 && (
                <Line
                  label={x.refunded}
                  value={`− ${money(inv.refunded_minor, inv.currency, lang)}`}
                />
              )}
            </dl>
            <Button
              variant="outline"
              size="sm"
              className="print:hidden"
              onClick={() => window.print()}
            >
              <Printer className="me-1 h-4 w-4" /> {x.printInvoice}
            </Button>
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}

function Line({ label, value, strong }: { label: string; value: string; strong?: boolean }) {
  return (
    <div className={`flex justify-between ${strong ? "font-bold" : ""}`}>
      <dt>{label}</dt>
      <dd>{value}</dd>
    </div>
  );
}
