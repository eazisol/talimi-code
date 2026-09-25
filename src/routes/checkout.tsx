import { useEffect, useState } from "react";
import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { z } from "zod";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { CheckCircle2, CreditCard, ArrowLeft } from "lucide-react";
import { studentApi, type PlanDto } from "@/lib/student-api";
import { ApiError } from "@/lib/api";

const checkoutSearch = z.object({ plan: z.string().optional() });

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

function CheckoutPage() {
  const { plan: planCode } = Route.useSearch();
  const navigate = useNavigate();
  const [plans, setPlans] = useState<PlanDto[]>([]);
  const [selected, setSelected] = useState<string | number | null>(null);
  const [status, setStatus] = useState<"idle" | "processing" | "success">("idle");
  const [error, setError] = useState("");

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
        setError(cause instanceof ApiError ? cause.message : "Could not load plans."),
      );
  }, [planCode]);

  async function confirm() {
    if (selected === null) return;
    setStatus("processing");
    setError("");
    try {
      const order = await studentApi.checkout(selected);
      await studentApi.confirmCheckout(order.order_id);
      setStatus("success");
    } catch (cause) {
      setStatus("idle");
      setError(cause instanceof ApiError ? cause.message : "Checkout could not be completed.");
    }
  }

  return (
    <AppShell title="Checkout" activeLabel="Profile">
      <div className="mx-auto max-w-3xl">
        <Link
          to="/pricing"
          className="mb-5 inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground"
        >
          <ArrowLeft className="h-4 w-4" /> Back to pricing
        </Link>
        {status === "success" ? (
          <Card className="p-8 text-center shadow-soft">
            <CheckCircle2 className="mx-auto h-12 w-12 text-success" />
            <h1 className="mt-4 font-display text-2xl font-bold">Plan activated</h1>
            <p className="mt-2 text-muted-foreground">
              The phase-one checkout was confirmed. No external payment was charged.
            </p>
            <Button variant="hero" className="mt-6" onClick={() => navigate({ to: "/dashboard" })}>
              Return to dashboard
            </Button>
          </Card>
        ) : (
          <>
            <h1 className="font-display text-3xl font-bold">Choose your plan</h1>
            <p className="mt-2 text-muted-foreground">
              Payment provider integration will be added later. This confirms the checkout flow
              only.
            </p>
            <div className="mt-6 grid gap-4 sm:grid-cols-3">
              {plans.map((plan) => (
                <button
                  key={plan.id}
                  type="button"
                  onClick={() => setSelected(plan.id)}
                  className={`rounded-lg border p-5 text-left transition-colors ${selected === plan.id ? "border-primary bg-primary/5" : "border-border bg-card"}`}
                >
                  <div className="flex items-center justify-between">
                    <h2 className="font-bold">{plan.name}</h2>
                    {selected === plan.id && <Badge>Selected</Badge>}
                  </div>
                  <p className="mt-3 font-display text-2xl font-bold">
                    ${(plan.price_cents / 100).toFixed(0)}
                    <span className="text-sm font-normal text-muted-foreground">
                      /{plan.interval ?? "month"}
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
                  <p className="font-semibold">Phase-one checkout</p>
                  <p className="text-sm text-muted-foreground">No card details required.</p>
                </div>
              </div>
              <Button
                variant="hero"
                disabled={selected === null || status === "processing"}
                onClick={() => void confirm()}
              >
                {status === "processing" ? "Processing…" : "Confirm plan"}
              </Button>
            </Card>
          </>
        )}
      </div>
    </AppShell>
  );
}
