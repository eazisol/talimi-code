import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Card } from "@/components/ui/card";
import { apiRequest } from "@/lib/api";
import { useN7 } from "@/lib/i18n/n7";

type Quote = {
  currency: string;
  price_net_minor: number;
  vat_minor: number;
  processing_fee_minor: number;
  processing_fee_vat_minor: number;
  buyer_total_minor: number;
};

/** Buyer-facing breakdown in the chosen currency (USD or ILS), computed by the server. No conversion between currencies. */
export function PriceBreakdown({ priceMinor }: { priceMinor: number }) {
  const b = useN7().billing;
  const [currency, setCurrency] = useState<"USD" | "ILS">("USD");
  const q = useQuery({
    queryKey: ["billing-quote", priceMinor, currency],
    queryFn: () =>
      apiRequest<Quote>(`/billing/quote?price_minor=${priceMinor}&currency=${currency}`, {
        auth: false,
      }),
  });
  const m = (minor: number) =>
    new Intl.NumberFormat(undefined, { style: "currency", currency }).format(minor / 100);
  return (
    <Card className="mt-6 space-y-2 p-5 shadow-soft" data-testid="price-breakdown">
      <div className="flex items-center justify-between">
        <h3 className="font-semibold">
          {b.breakdown}{" "}
          <span
            className="rounded bg-secondary px-1.5 py-0.5 text-xs font-normal text-muted-foreground"
            data-testid="breakdown-provisional"
          >
            {b.provisional}
          </span>
        </h3>
        <select
          aria-label={b.currency}
          className="h-9 rounded-md border border-input bg-background px-2 text-sm"
          value={currency}
          onChange={(e) => setCurrency(e.target.value as "USD" | "ILS")}
        >
          <option value="USD">USD</option>
          <option value="ILS">ILS</option>
        </select>
      </div>
      {q.data && (
        <dl className="grid grid-cols-2 gap-1 text-sm">
          <dt>{b.price}</dt>
          <dd className="text-end">{m(q.data.price_net_minor)}</dd>
          <dt>{b.vat}</dt>
          <dd className="text-end">{m(q.data.vat_minor)}</dd>
          <dt>{b.processing}</dt>
          <dd className="text-end">
            {m(q.data.processing_fee_minor + q.data.processing_fee_vat_minor)}
          </dd>
          <dt className="font-semibold">{b.total}</dt>
          <dd className="text-end font-semibold">{m(q.data.buyer_total_minor)}</dd>
        </dl>
      )}
      <p className="text-xs text-muted-foreground">{b.note}</p>
    </Card>
  );
}
