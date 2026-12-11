import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { errorMessage } from "@/lib/api";
import { useStripeText } from "@/lib/i18n/stripe-payments";
import { stripeApi } from "@/lib/stripe-api";
import type { SessionDto } from "@/lib/sessions-api";
import { toast } from "sonner";

/** "Pay now" for a booked, priced, unpaid session. Shown only while Stripe is ready; the server decides everything else. */
export function PayForSession({ session }: { session: SessionDto }) {
  const x = useStripeText();
  const [busy, setBusy] = useState(false);
  const opts = useQuery({
    queryKey: ["billing-options"],
    queryFn: stripeApi.options,
    staleTime: 60_000,
  });
  const priced = Number(session.price) > 0;
  if (!priced) return null;
  if (session.payment_status === "paid") {
    return <Badge variant="secondary">{x.paid}</Badge>;
  }
  if (!opts.data?.stripe_ready || !["upcoming", "pending"].includes(session.status)) return null;
  return (
    <Button
      size="sm"
      variant="hero"
      disabled={busy}
      data-testid="pay-session"
      onClick={async () => {
        setBusy(true);
        try {
          const r = await stripeApi.paySession(session.id);
          window.location.assign(r.checkout_url);
        } catch (e) {
          setBusy(false);
          toast.error(errorMessage(e, x.sessionPayFailed));
        }
      }}
    >
      {x.paySession}
    </Button>
  );
}
