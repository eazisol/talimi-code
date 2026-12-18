import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { apiRequest, errorMessage } from "@/lib/api";
import { f, useN7 } from "@/lib/i18n/n7";

type Sub = {
  plan: string | null;
  renews: boolean;
  cancel_requested_at: string | null;
  access_until: string | null;
} | null;

/** Student/provider: stop future renewal. No refund; access rules are shown exactly as the server reports them. */
export function SubscriptionCard() {
  const b = useN7().billing;
  const qc = useQueryClient();
  const q = useQuery({
    queryKey: ["subscription"],
    queryFn: () => apiRequest<Sub>("/subscription"),
  });
  const cancel = useMutation({
    mutationFn: () => apiRequest("/subscription/cancel", { method: "POST" }),
    onSuccess: () => {
      toast.success(b.cancelled);
      void qc.invalidateQueries({ queryKey: ["subscription"] });
    },
    onError: (e) => toast.error(errorMessage(e, b.cancelFailed)),
  });
  const sub = q.data;
  const date = sub?.access_until ? new Date(sub.access_until).toLocaleDateString() : "—";
  return (
    <Card className="space-y-2 p-5 shadow-soft" data-testid="subscription-card">
      <h3 className="font-semibold">{b.cancelTitle}</h3>
      {!sub ? (
        <p className="text-sm text-muted-foreground">{b.noSub}</p>
      ) : (
        <>
          <p className="text-sm">
            {sub.plan} — {sub.renews ? f(b.renewsOn, { date }) : f(b.cancelledOn, { date })}
          </p>
          <p className="text-xs text-muted-foreground">{b.noRefund}</p>
          {sub.renews && (
            <Button
              variant="outline"
              size="sm"
              disabled={cancel.isPending}
              onClick={() => {
                if (window.confirm(b.cancelConfirm)) cancel.mutate();
              }}
            >
              {b.cancel}
            </Button>
          )}
        </>
      )}
    </Card>
  );
}
