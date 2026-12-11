import { useEffect, useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { PriceBreakdown } from "@/components/billing/PriceBreakdown";
import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { z } from "zod";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { CheckCircle2, CreditCard, ArrowLeft, Loader2, XCircle } from "lucide-react";
import { studentApi, type PlanDto } from "@/lib/student-api";
import { ApiError } from "@/lib/api";
import { tx, useAppT } from "@/lib/i18n-app";
import { useI18n } from "@/lib/i18n";
import { money, useStripeText } from "@/lib/i18n/stripe-payments";
import { stripeApi } from "@/lib/stripe-api";

const checkoutSearch = z.object({
  plan: z.coerce.string().optional(),
  status: z.enum(["success", "canceled"]).optional(),
  order: z.coerce.string().optional(),
});

export const Route = createFileRoute("/checkout")({
  validateSearch: (search) => checkoutSearch.parse(search),
  head: () => ({
    meta: [
      { title: "Checkout — Talimi" },
      { name: "description", content: "Review and confirm your Talimi subscription plan." },
      { property: "og:title", content: "Talimi Checkout" },
      { property: "og:description", content: "Review and confirm your Talimi subscription plan." },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: CheckoutPage,
});

/** Where Stripe sends the buyer back to. The server decides the result: the browser only shows it. */
function StripeReturn({ orderId, canceled }: { orderId: string; canceled: boolean }) {
  const x = useStripeText();
  const { t } = useAppT();
  const navigate = useNavigate();
  const [busy, setBusy] = useState(false);
  const q = useQuery({
    queryKey: ["checkout-order", orderId],
    queryFn: () => stripeApi.order(orderId),
    // keep asking while the webhook is on its way (about 40 seconds at most)
    refetchInterval: (query) => {
      const st = query.state.data?.status;
      const age = query.state.dataUpdateCount;
      return (st === "pending" || (canceled && st === "canceled")) && age < 20 ? 2000 : false;
    },
  });
  const order = q.data;
  const st = order?.status;
  async function retry() {
    if (!order) return;
    setBusy(true);
    try {
      const r = await stripeApi.retry(order.id);
      window.location.assign(r.checkout_url);
    } catch {
      setBusy(false);
    }
  }
  const paid = st && ["paid", "partially_refunded", "refunded"].includes(st);
  return (
    <Card className="p-8 text-center shadow-soft" data-testid="checkout-return" data-status={st ?? "loading"}>
      {paid ? (
        <>
          <CheckCircle2 className="mx-auto h-12 w-12 text-success" />
          <h1 className="mt-4 font-display text-2xl font-bold">{x.paidTitle}</h1>
          <p className="mt-2 text-muted-foreground">
            {order?.kind === "session" ? x.sessionPaidBody : x.paidBody}
          </p>
          <Button variant="hero" className="mt-6" onClick={() => navigate({ to: "/dashboard" })}>
            {t.checkout.returnToDashboard}
          </Button>
        </>
      ) : st === "failed" || st === "expired" || (canceled && st === "canceled") ? (
        <>
          <XCircle className="mx-auto h-12 w-12 text-destructive" />
          <h1 className="mt-4 font-display text-2xl font-bold">
            {st === "failed" ? x.failedTitle : st === "expired" ? x.expiredTitle : x.canceledTitle}
          </h1>
          <p className="mt-2 text-muted-foreground">
            {st === "failed" ? (order?.failure_message ?? x.failedBody) : x.canceledBody}
          </p>
          <div className="mt-6 flex justify-center gap-3">
            <Button variant="hero" disabled={busy} onClick={() => void retry()}>
              {x.retry}
            </Button>
            <Button variant="outline" onClick={() => navigate({ to: "/pricing" })}>
              {x.backToCheckout}
            </Button>
          </div>
        </>
      ) : (
        <>
          <Loader2 className="mx-auto h-10 w-10 animate-spin text-primary" />
          <h1 className="mt-4 font-display text-2xl font-bold">{x.pendingTitle}</h1>
          <p className="mt-2 text-muted-foreground">{x.pendingBody}</p>
        </>
      )}
    </Card>
  );
}

function CheckoutPage() {
  const { plan: planCode, status: returnStatus, order: returnOrder } = Route.useSearch();
  const navigate = useNavigate();
  const { t } = useAppT();
  const [plans, setPlans] = useState<PlanDto[]>([]);
  const [selected, setSelected] = useState<string | number | null>(null);
  const selectedPlan = plans.find((p) => p.id === selected || p.code === selected) ?? null;
  const [status, setStatus] = useState<"idle" | "processing" | "success">("idle");
  const [error, setError] = useState("");
  const x = useStripeText();
  const { lang } = useI18n();
  const opts = useQuery({ queryKey: ["billing-options"], queryFn: stripeApi.options });
  const stripeOn = !!opts.data?.stripe_ready;
  const [interval, setIntervalChoice] = useState<"monthly" | "yearly">("monthly");
  const [currency, setCurrency] = useState<"USD" | "ILS" | null>(null);
  const cur = currency ?? opts.data?.default_currency ?? "ILS";
  const quote = useQuery({
    queryKey: ["plan-quote", selected, interval, cur],
    queryFn: () => stripeApi.planQuote(selected as string | number, interval, cur),
    enabled: stripeOn && selected !== null && selectedPlan?.code !== "free",
    retry: false,
  });

  useEffect(() => {
    studentApi
      .plans()
      .then((next) => {
        setPlans(next);
        const preferred =
          next.find((plan) => plan.code === planCode) ??
          next.find((plan) => plan.code === "student") ??
          next[0];
        if (preferred) setSelected(preferred.id);
      })
      .catch((cause) =>
        setError(cause instanceof ApiError ? tx(cause.message) : t.checkout.loadFailed),
      );
  }, [planCode, t.checkout.loadFailed]);

  async function confirm() {
    if (selected === null) return;
    setStatus("processing");
    setError("");
    try {
      if (stripeOn) {
        const r = await stripeApi.startCheckout(selected, interval, cur);
        window.location.assign(r.checkout_url); // Stripe's own secure page; the result comes back through the webhook
        return;
      }
      const order = await studentApi.checkout(selected);
      await studentApi.confirmCheckout(order.order_id);
      setStatus("success");
    } catch (cause) {
      setStatus("idle");
      setError(cause instanceof ApiError ? tx(cause.message) : t.checkout.failed);
    }
  }

  return (
    <AppShell title={t.checkout.pageTitle} activeLabel="Profile">
      <div className="mx-auto max-w-3xl">
        <Link
          to="/pricing"
          className="mb-5 inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground"
        >
          <ArrowLeft className="h-4 w-4 rtl:rotate-180" /> {t.checkout.backToPricing}
        </Link>
        {returnStatus && returnOrder ? (
          <StripeReturn orderId={returnOrder} canceled={returnStatus === "canceled"} />
        ) : status === "success" ? (
          <Card className="p-8 text-center shadow-soft">
            <CheckCircle2 className="mx-auto h-12 w-12 text-success" />
            <h1 className="mt-4 font-display text-2xl font-bold">{t.checkout.activatedTitle}</h1>
            <p className="mt-2 text-muted-foreground">{t.checkout.activatedBody}</p>
            <Button variant="hero" className="mt-6" onClick={() => navigate({ to: "/dashboard" })}>
              {t.checkout.returnToDashboard}
            </Button>
          </Card>
        ) : (
          <>
            <h1 className="font-display text-3xl font-bold">{t.checkout.chooseTitle}</h1>
            <p className="mt-2 text-muted-foreground">{t.checkout.chooseBody}</p>
            <div className="mt-6 grid gap-4 sm:grid-cols-3">
              {plans.map((plan) => (
                <button
                  key={plan.id}
                  type="button"
                  onClick={() => setSelected(plan.id)}
                  className={`rounded-lg border p-5 text-start transition-colors ${selected === plan.id ? "border-primary bg-primary/5" : "border-border bg-card"}`}
                >
                  <div className="flex items-center justify-between">
                    <h2 className="font-bold">{tx(plan.name)}</h2>
                    {selected === plan.id && <Badge>{t.checkout.selected}</Badge>}
                  </div>
                  <p className="mt-3 font-display text-2xl font-bold">
                    ${(plan.price_cents / 100).toFixed(0)}
                    <span className="text-sm font-normal text-muted-foreground">
                      /
                      {plan.interval === "monthly"
                        ? t.checkout.monthly
                        : (plan.interval ?? t.checkout.monthly)}
                    </span>
                  </p>
                </button>
              ))}
            </div>
            {error && (
              <p role="alert" className="mt-4 text-sm text-destructive">
                {error}
              </p>
            )}
            <Card className="mt-6 flex flex-wrap items-center justify-between gap-4 p-5 shadow-soft">
              <div className="flex items-center gap-3">
                <CreditCard className="h-5 w-5 text-primary" />
                <div>
                  <p className="font-semibold">{stripeOn ? x.payWithCard : t.checkout.phaseOne}</p>
                  <p className="text-sm text-muted-foreground">
                    {stripeOn ? x.stripeNote : t.checkout.noCard}
                  </p>
                  {stripeOn && opts.data?.mode === "test" && (
                    <p className="text-xs text-muted-foreground" data-testid="checkout-test-mode">
                      {x.testMode}
                    </p>
                  )}
                </div>
              </div>
              <Button
                variant="hero"
                data-testid="checkout-pay"
                disabled={
                  selected === null ||
                  status === "processing" ||
                  (stripeOn && (quote.isError || (selectedPlan?.code !== "free" && !quote.data)))
                }
                onClick={() => void confirm()}
              >
                {status === "processing"
                  ? stripeOn
                    ? x.redirecting
                    : t.checkout.processing
                  : stripeOn
                    ? x.payWithCard
                    : t.checkout.confirm}
              </Button>
            </Card>
            {stripeOn && selectedPlan && selectedPlan.code !== "free" && (
              <Card className="mt-6 space-y-4 p-5 shadow-soft" data-testid="stripe-options">
                <div className="grid gap-4 sm:grid-cols-2">
                  <label className="text-sm font-medium">
                    {x.period}
                    <select
                      aria-label={x.period}
                      className="mt-1 h-10 w-full rounded-md border border-input bg-background px-2"
                      value={interval}
                      onChange={(e) => setIntervalChoice(e.target.value as "monthly" | "yearly")}
                    >
                      {(opts.data?.intervals ?? ["monthly"]).map((i) => (
                        <option key={i} value={i}>
                          {i === "yearly" ? x.yearly : x.monthly}
                        </option>
                      ))}
                    </select>
                  </label>
                  <label className="text-sm font-medium">
                    {x.currency}
                    <select
                      aria-label={x.currency}
                      className="mt-1 h-10 w-full rounded-md border border-input bg-background px-2"
                      value={cur}
                      onChange={(e) => setCurrency(e.target.value as "USD" | "ILS")}
                    >
                      {(opts.data?.currencies ?? ["USD", "ILS"]).map((c) => (
                        <option key={c} value={c}>
                          {c === "ILS" ? x.ils : x.usd}
                        </option>
                      ))}
                    </select>
                  </label>
                </div>
                {quote.isError ? (
                  <p role="alert" className="text-sm text-destructive">
                    {x.noPrice}
                  </p>
                ) : quote.data ? (
                  <dl className="space-y-1 text-sm" data-testid="stripe-quote">
                    <div className="flex justify-between">
                      <dt>{x.total}</dt>
                      <dd className="font-bold">{money(quote.data.buyer_total_minor, cur, lang)}</dd>
                    </div>
                    <p className="text-xs text-muted-foreground">{x.includesVat}</p>
                  </dl>
                ) : null}
              </Card>
            )}
            {!stripeOn && selectedPlan && selectedPlan.price_cents > 0 && (
              <PriceBreakdown priceMinor={selectedPlan.price_cents} />
            )}
          </>
        )}
      </div>
    </AppShell>
  );
}
