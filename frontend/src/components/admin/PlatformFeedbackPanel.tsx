import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Textarea } from "@/components/ui/textarea";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { apiRequest, errorMessage } from "@/lib/api";
import { useAppT } from "@/lib/i18n-app";

type Status = "new" | "reviewed" | "resolved" | "dismissed";
type FeedbackRow = {
  id: number;
  category: string;
  status: Status;
  anonymous: boolean;
  author: { id: number | null; name: string | null } | null;
  about: { id: number; name: string; role: string; account_status: string } | null;
  message: string;
  admin_note: string | null;
  created_at: string | null;
};
type SummaryRow = {
  user_id: number;
  name: string | null;
  role: string | null;
  account_status: string | null;
  open_complaints: number;
  low_private_ratings: number;
};
type RatingRow = {
  id: number;
  rating: number;
  comment: string | null;
  status: string;
  provider: string | null;
  student: string | null;
};

const STATUSES: Status[] = ["new", "reviewed", "resolved", "dismissed"];

/** Admin-only: anonymous feedback, complaints, complaint overview and private provider->student ratings. */
export function PlatformFeedbackPanel() {
  const { t } = useAppT();
  const p = t.platformFeedback;
  const qc = useQueryClient();
  const [notes, setNotes] = useState<Record<number, string>>({});

  const feedback = useQuery({
    queryKey: ["admin-platform-feedback"],
    queryFn: async () => await apiRequest<FeedbackRow[]>("/admin/platform-feedback"),
  });
  const summary = useQuery({
    queryKey: ["admin-complaint-summary"],
    queryFn: async () => await apiRequest<SummaryRow[]>("/admin/complaints/summary"),
  });
  const ratings = useQuery({
    queryKey: ["admin-student-ratings"],
    queryFn: async () => await apiRequest<RatingRow[]>("/admin/student-ratings"),
  });

  const update = useMutation({
    mutationFn: (v: { id: number; status: Status; note?: string }) =>
      apiRequest(`/admin/platform-feedback/${v.id}`, {
        method: "PUT",
        body: { status: v.status, admin_note: v.note ?? null },
      }),
    onSuccess: () => {
      toast.success(p.saved);
      void qc.invalidateQueries({ queryKey: ["admin-platform-feedback"] });
      void qc.invalidateQueries({ queryKey: ["admin-complaint-summary"] });
    },
    onError: (e) => toast.error(errorMessage(e, p.failed)),
  });
  const moderate = useMutation({
    mutationFn: (v: { id: number; status: "published" | "archived" }) =>
      apiRequest(`/admin/student-ratings/${v.id}`, { method: "PUT", body: { status: v.status } }),
    onSuccess: () => void qc.invalidateQueries({ queryKey: ["admin-student-ratings"] }),
    onError: (e) => toast.error(errorMessage(e, p.failed)),
  });

  const statusLabel: Record<Status, string> = {
    new: p.s_new,
    reviewed: p.s_reviewed,
    resolved: p.s_resolved,
    dismissed: p.s_dismissed,
  };

  return (
    <div className="space-y-6" data-testid="platform-feedback-panel">
      <Card className="p-4">
        <h3 className="mb-1 font-semibold">{p.overview}</h3>
        <p className="mb-3 text-sm text-muted-foreground">{p.hint}</p>
        {summary.isLoading ? (
          <Loader2 className="h-4 w-4 animate-spin" />
        ) : (summary.data ?? []).length === 0 ? (
          <p className="text-sm text-muted-foreground">{p.empty}</p>
        ) : (
          <ul className="divide-y text-sm">
            {summary.data!.map((r) => (
              <li
                key={r.user_id}
                className="flex flex-wrap items-center justify-between gap-2 py-2"
              >
                <span className="font-medium">{r.name}</span>
                <span className="flex gap-2">
                  <Badge variant="destructive">
                    {p.open_c}: {r.open_complaints}
                  </Badge>
                  <Badge variant="secondary">
                    {p.low}: {r.low_private_ratings}
                  </Badge>
                </span>
              </li>
            ))}
          </ul>
        )}
      </Card>

      <div className="space-y-3">
        <h3 className="font-semibold">{p.title}</h3>
        {feedback.isLoading && <Loader2 className="h-4 w-4 animate-spin" />}
        {(feedback.data ?? []).length === 0 && !feedback.isLoading && (
          <p className="text-sm text-muted-foreground">{p.empty}</p>
        )}
        {(feedback.data ?? []).map((f) => (
          <Card key={f.id} className="space-y-2 p-4">
            <div className="flex flex-wrap items-center gap-2 text-sm">
              <Badge variant="outline">{f.category}</Badge>
              <Badge>{statusLabel[f.status]}</Badge>
              <span className="text-muted-foreground">{f.author?.name ?? p.anon}</span>
              {f.about && (
                <span>
                  {p.about}: <strong>{f.about.name}</strong>
                </span>
              )}
            </div>
            <p className="whitespace-pre-wrap text-sm">{f.message}</p>
            <Textarea
              aria-label={p.note}
              placeholder={p.note}
              value={notes[f.id] ?? f.admin_note ?? ""}
              onChange={(e) => setNotes((n) => ({ ...n, [f.id]: e.target.value }))}
            />
            <div className="flex flex-wrap items-center gap-2">
              <Select
                value={f.status}
                onValueChange={(v) =>
                  update.mutate({
                    id: f.id,
                    status: v as Status,
                    note: notes[f.id] ?? f.admin_note ?? undefined,
                  })
                }
              >
                <SelectTrigger className="w-44">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {STATUSES.map((s) => (
                    <SelectItem key={s} value={s}>
                      {statusLabel[s]}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              <Button
                size="sm"
                variant="outline"
                onClick={() =>
                  update.mutate({ id: f.id, status: f.status, note: notes[f.id] ?? "" })
                }
              >
                {p.save}
              </Button>
            </div>
          </Card>
        ))}
      </div>

      <div className="space-y-3">
        <h3 className="font-semibold">{p.ratings}</h3>
        {(ratings.data ?? []).length === 0 && !ratings.isLoading && (
          <p className="text-sm text-muted-foreground">{p.empty}</p>
        )}
        {(ratings.data ?? []).map((r) => (
          <Card
            key={r.id}
            className="flex flex-wrap items-center justify-between gap-2 p-3 text-sm"
          >
            <span>
              {p.provider}: {r.provider} → {p.student}: {r.student} · {"★".repeat(r.rating)}
              {r.comment ? ` · ${r.comment}` : ""}
            </span>
            <Button
              size="sm"
              variant="outline"
              onClick={() =>
                moderate.mutate({
                  id: r.id,
                  status: r.status === "archived" ? "published" : "archived",
                })
              }
            >
              {r.status === "archived" ? p.publish : p.archive}
            </Button>
          </Card>
        ))}
      </div>
    </div>
  );
}
