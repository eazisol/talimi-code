import { Badge } from "@/components/ui/badge";
import { useStripeText } from "@/lib/i18n/stripe-payments";

/** TEST or LIVE payment environment, always as text (never colour alone). Test payments are visibly marked wherever money is shown. */
export function ModeBadge({ mode }: { mode: string | null | undefined }) {
  const x = useStripeText();
  if (mode !== "test" && mode !== "live") return null;
  return (
    <Badge
      variant="outline"
      data-testid={`mode-badge-${mode}`}
      className={
        mode === "test"
          ? "border-amber-500/60 text-amber-600"
          : "border-emerald-500/60 text-emerald-600"
      }
    >
      {mode === "live" ? x.modeLive : x.modeTest}
    </Badge>
  );
}
