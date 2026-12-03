import { useEffect, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { apiRequest, errorMessage } from "@/lib/api";
import { fill, useAppT } from "@/lib/i18n-app";

type Active = {
  model: "percentage" | "fixed";
  percentage_rate: number;
  fixed_fee_cents: number;
  currency: string;
};
type History = {
  id: number;
  model: string;
  percentage_rate: number;
  fixed_fee_cents: number;
  currency: string;
  note: string | null;
  changed_by: string | null;
  created_at: string | null;
};

/** Admin: choose how provider earnings are calculated (percentage or fixed fee). Calculation only: no payment is processed. */
export function CommissionSettingsCard() {
  const { t } = useAppT();
  const c = t.commissionAdmin;
  const qc = useQueryClient();
  const q = useQuery({
    queryKey: ["admin-commission"],
    queryFn: async () =>
      await apiRequest<{
        active: Active;
        source: string;
        history: History[];
        differs_from_confirmed_policy?: boolean;
      }>("/admin/commission"),
  });
  const [model, setModel] = useState<"percentage" | "fixed">("percentage");
  const [percent, setPercent] = useState("5");
  const [fixed, setFixed] = useState("0");
  const [note, setNote] = useState("");

  useEffect(() => {
    if (!q.data) return;
    setModel(q.data.active.model);
    setPercent(String(+(q.data.active.percentage_rate * 100).toFixed(2)));
    setFixed(String(+(q.data.active.fixed_fee_cents / 100).toFixed(2)));
  }, [q.data]);

  const save = useMutation({
    mutationFn: () =>
      apiRequest("/admin/commission", {
        method: "PUT",
        body: {
          model,
          percentage_rate: Number(percent) / 100,
          fixed_fee_cents: Math.round(Number(fixed) * 100),
          note: note.trim() || undefined,
          confirm: true,
        },
      }),
    onSuccess: () => {
      toast.success(c.saved);
      setNote("");
      void qc.invalidateQueries({ queryKey: ["admin-commission"] });
    },
    onError: (e) => toast.error(errorMessage(e, c.failed)),
  });

  const pctOk = Number(percent) >= 0 && Number(percent) <= 50 && percent.trim() !== "";
  const fixedOk = Number(fixed) >= 0 && Number(fixed) <= 10000 && fixed.trim() !== "";
  const valid = model === "percentage" ? pctOk : fixedOk;

  return (
    <Card className="mb-6 space-y-3 p-5" data-testid="commission-settings">
      <h3 className="font-semibold">{c.title}</h3>
      <p className="text-sm text-muted-foreground">{c.help}</p>
      {q.isLoading ? (
        <Loader2 className="h-4 w-4 animate-spin" />
      ) : (
        <>
          <p className="text-sm">
            {q.data?.source === "default" ? c.sourceDefault : c.sourceAdmin}
          </p>
          {q.data?.differs_from_confirmed_policy && (
            <p
              className="rounded-md bg-warning/15 p-2 text-sm"
              role="alert"
              data-testid="commission-policy-warning"
            >
              {c.policyDiffers}
            </p>
          )}
          <div className="flex flex-wrap gap-4" role="radiogroup" aria-label={c.title}>
            <label className="flex items-center gap-2 text-sm">
              <input
                type="radio"
                name="commission-model"
                checked={model === "percentage"}
                onChange={() => setModel("percentage")}
              />
              {c.percentage}
            </label>
            <label className="flex items-center gap-2 text-sm">
              <input
                type="radio"
                name="commission-model"
                checked={model === "fixed"}
                onChange={() => setModel("fixed")}
              />
              {c.fixed}
            </label>
          </div>
          {model === "percentage" ? (
            <div className="max-w-xs space-y-1">
              <Label htmlFor="commission-percent">{c.percentLabel}</Label>
              <Input
                id="commission-percent"
                type="number"
                min={0}
                max={50}
                step="0.1"
                value={percent}
                onChange={(e) => setPercent(e.target.value)}
              />
            </div>
          ) : (
            <div className="max-w-xs space-y-1">
              <Label htmlFor="commission-fixed">
                {fill(c.fixedLabel, { cur: q.data?.active.currency ?? "ILS" })}
              </Label>
              <Input
                id="commission-fixed"
                type="number"
                min={0}
                step="0.01"
                value={fixed}
                onChange={(e) => setFixed(e.target.value)}
              />
            </div>
          )}
          <div className="max-w-md space-y-1">
            <Label htmlFor="commission-note">{c.note}</Label>
            <Input
              id="commission-note"
              maxLength={500}
              value={note}
              onChange={(e) => setNote(e.target.value)}
            />
          </div>
          <Button variant="brand" disabled={!valid || save.isPending} onClick={() => save.mutate()}>
            {save.isPending ? <Loader2 className="h-4 w-4 animate-spin" /> : null} {c.save}
          </Button>
          {(q.data?.history ?? []).length > 0 && (
            <div>
              <p className="mb-1 text-sm font-medium">{c.history}</p>
              <ul className="space-y-1 text-xs text-muted-foreground">
                {q.data!.history.map((h) => (
                  <li key={h.id}>
                    {h.created_at?.slice(0, 16).replace("T", " ")} · {h.changed_by} ·{" "}
                    {h.model === "fixed"
                      ? `${(h.fixed_fee_cents / 100).toFixed(2)} ${h.currency}`
                      : `${+(h.percentage_rate * 100).toFixed(2)}%`}
                    {h.note ? ` · ${h.note}` : ""}
                  </li>
                ))}
              </ul>
            </div>
          )}
        </>
      )}
    </Card>
  );
}
