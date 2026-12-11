import { useState } from "react";
import { useMutation, useQuery } from "@tanstack/react-query";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { apiRequest, errorMessage } from "@/lib/api";
import { useI18n } from "@/lib/i18n";
import { money, useStripeText } from "@/lib/i18n/stripe-payments";
import type { PlanDto } from "@/lib/student-api";
import { stripeApi } from "@/lib/stripe-api";

/** Provider plan billing: providers pay for a plan the administrator marked "for providers". Prices come from the plan; none are invented here. */
export function ProviderPlanCard() {
  const x = useStripeText();
  const { lang } = useI18n();
  const [interval, setInterval] = useState<"monthly" | "yearly">("monthly");
  const [currency, setCurrency] = useState<"USD" | "ILS">("ILS");
  const plans = useQuery({
    queryKey: ["provider-plans"],
    queryFn: () => apiRequest<PlanDto[]>("/plans?audience=provider", { auth: false }),
  });
  const options = useQuery({ queryKey: ["billing-options"], queryFn: stripeApi.options });
  const go = useMutation({
    mutationFn: (planId: string | number) => stripeApi.startCheckout(planId, interval, currency),
    onSuccess: (r) => {
      if (r.checkout_url) window.location.href = r.checkout_url;
    },
    onError: (e) => toast.error(errorMessage(e, x.sessionPayFailed)),
  });
  const list = (plans.data ?? []).filter(
    (p) => p.prices?.[currency]?.[interval === "yearly" ? "year" : "month"],
  );
  if (!plans.data?.length || !options.data?.stripe_ready) return null;
  return (
    <Card className="mt-6 space-y-3 p-5 text-sm shadow-soft" data-testid="provider-plans">
      <h3 className="font-semibold">{x.providerPlan}</h3>
      <p className="text-xs text-muted-foreground">{x.providerPlanHelp}</p>
      <div className="flex flex-wrap gap-2">
        <select
          aria-label={x.period}
          className="h-9 rounded-md border border-input bg-background px-2"
          value={interval}
          onChange={(e) => setInterval(e.target.value as "monthly" | "yearly")}
        >
          <option value="monthly">{x.monthly}</option>
          <option value="yearly">{x.yearly}</option>
        </select>
        <select
          aria-label={x.currency}
          className="h-9 rounded-md border border-input bg-background px-2"
          value={currency}
          onChange={(e) => setCurrency(e.target.value as "USD" | "ILS")}
        >
          <option value="ILS">ILS</option>
          <option value="USD">USD</option>
        </select>
      </div>
      {list.length === 0 ? (
        <p className="text-muted-foreground">{x.noProviderPrice}</p>
      ) : (
        list.map((p) => {
          const price = p.prices?.[currency]?.[interval === "yearly" ? "year" : "month"] ?? 0;
          return (
            <div
              key={p.id}
              className="flex items-center justify-between gap-3 rounded-lg border border-border/60 p-3"
            >
              <div>
                <p className="font-medium">{p.name}</p>
                <p className="text-xs text-muted-foreground">{money(price, currency, lang)}</p>
              </div>
              <Button
                size="sm"
                disabled={go.isPending}
                onClick={() => go.mutate(p.id)}
                data-testid={`provider-plan-buy-${p.id}`}
              >
                {x.subscribeNow}
              </Button>
            </div>
          );
        })
      )}
    </Card>
  );
}
