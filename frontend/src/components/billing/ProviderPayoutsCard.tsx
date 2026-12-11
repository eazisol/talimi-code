import { useQuery } from "@tanstack/react-query";
import { Card } from "@/components/ui/card";
import { useI18n } from "@/lib/i18n";
import { fmt, money, useStripeText } from "@/lib/i18n/stripe-payments";
import { stripeApi } from "@/lib/stripe-api";

/** A provider's own earnings ledger. Real payouts stay off until the owner approves Stripe Connect. */
export function ProviderPayoutsCard() {
  const x = useStripeText();
  const { lang } = useI18n();
  const q = useQuery({ queryKey: ["my-payouts"], queryFn: stripeApi.myPayouts });
  const d = q.data;
  if (!d) return null;
  return (
    <Card className="mt-6 space-y-3 p-5 text-sm shadow-soft" data-testid="provider-payouts">
      <h3 className="font-semibold">{x.mine}</h3>
      {!d.payouts_enabled && <p className="text-muted-foreground">{x.payoutsOff}</p>}
      <p className="text-xs text-muted-foreground">{fmt(x.holdDays, { days: d.hold_days })}</p>
      {d.balances.map((b) => (
        <div key={b.currency} className="grid grid-cols-2 gap-2 sm:grid-cols-3">
          <div>
            <p className="text-xs text-muted-foreground">{x.ledgerPending}</p>
            <p className="font-bold">{money(b.pending, b.currency, lang)}</p>
          </div>
          <div>
            <p className="text-xs text-muted-foreground">{x.ledgerAvailable}</p>
            <p className="font-bold">{money(b.available, b.currency, lang)}</p>
          </div>
        </div>
      ))}
      {d.entries.length === 0 ? (
        <p className="text-muted-foreground">{x.noEntries}</p>
      ) : (
        <ul className="space-y-1 text-xs">
          {d.entries.slice(0, 10).map((e) => (
            <li key={e.id} className="flex justify-between">
              <span>{e.type === "refund_clawback" ? x.ledgerClawback : x.ledgerEarned}</span>
              <span className="font-medium">{money(e.amount_minor, e.currency, lang)}</span>
            </li>
          ))}
        </ul>
      )}
    </Card>
  );
}
