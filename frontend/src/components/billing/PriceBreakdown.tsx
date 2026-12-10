import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Card } from "@/components/ui/card";
import { apiRequest } from "@/lib/api";
import { useN7 } from "@/lib/i18n/n7";
import { useI18n } from "@/lib/i18n";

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
  const { lang } = useI18n();
  // Currency names and symbols follow the page language (not the browser): "دولار أمريكي" / "$", never the raw codes.
  const tag = lang === "ar" ? "ar-u-nu-latn" : lang === "he" ? "he" : "en";
  const currencyName = (c: "USD" | "ILS") =>
    new Intl.DisplayNames(tag, { type: "currency" }).of(c) ?? c;
  const [currency, setCurrency] = useState<"USD" | "ILS">("USD");
  const q = useQuery({
    queryKey: ["billing-quote", priceMinor, currency],
    queryFn: () =>
      apiRequest<Quote>(`/billing/quote?price_minor=${priceMinor}&currency=${currency}`, {
        auth: false,
      }),
  });
  // The symbol is fixed ($ / ₪): some locales print "US$" for the dollar, which is Latin text in Arabic and Hebrew pages.
  const m = (minor: number) =>
    new Intl.NumberFormat(tag, { style: "currency", currency })
      .formatToParts(minor / 100)
      .map((part) => (part.type === "currency" ? (currency === "ILS" ? "₪" : "$") : part.value))
      .join("");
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
          <option value="USD">{currencyName("USD")}</option>
          <option value="ILS">{currencyName("ILS")}</option>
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
