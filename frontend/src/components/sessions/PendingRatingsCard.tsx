import { Link } from "@tanstack/react-router";
import { useQuery } from "@tanstack/react-query";
import { Star } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { apiRequest } from "@/lib/api";
import { useN7 } from "@/lib/i18n/n7";

type Pending = { session_id: number; role: "student" | "provider"; rate: "provider" | "student" };

/** Post-meeting prompt for BOTH sides: completed meetings the user has not rated yet. Hidden when there is nothing to rate. */
export function PendingRatingsCard() {
  const r = useN7().ratings;
  const q = useQuery({
    queryKey: ["ratings-pending"],
    queryFn: () => apiRequest<Pending[]>("/ratings/pending"),
  });
  const rows = q.data ?? [];
  if (rows.length === 0) return null;
  const studentOnly = rows.every((p) => p.rate === "student");
  return (
    <Card
      className="mb-6 flex flex-wrap items-center gap-3 border-primary/30 bg-primary/5 p-4"
      data-testid="pending-ratings"
    >
      <Star className="h-5 w-5 text-chart-4" />
      <div className="min-w-0 flex-1">
        <p className="font-semibold">{studentOnly ? r.titleStudent : r.title}</p>
        <p className="text-sm text-muted-foreground">{studentOnly ? r.helpStudent : r.help}</p>
      </div>
      {rows.slice(0, 3).map((p) =>
        p.rate === "provider" ? (
          <Button key={`s${p.session_id}`} asChild size="sm" variant="hero">
            <Link to="/review/$id" params={{ id: String(p.session_id) }}>
              {r.rateProvider}
            </Link>
          </Button>
        ) : (
          <Button key={`p${p.session_id}`} asChild size="sm" variant="hero">
            <Link to="/mentor/sessions">{r.rateStudent}</Link>
          </Button>
        ),
      )}
    </Card>
  );
}
