import { useEffect, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { CheckCircle2, X, FileText, Loader2, GraduationCap } from "lucide-react";
import { toast } from "sonner";
import { API_BASE_URL, ApiError, apiRequest, getAuthToken, toList } from "@/lib/api";
import { useAppT } from "@/lib/i18n-app";

type VerificationDto = {
  id: number;
  status: "pending" | "approved" | "rejected";
  rejection_reason?: string | null;
  submitted_at?: string | null;
  user: {
    id: number;
    name: string;
    email: string;
    country?: string | null;
    college?: string | null;
  } | null;
};

/** Downloads the admin-only proof with the current bearer token attached. */
async function downloadProof(id: number, name: string) {
  const response = await fetch(`${API_BASE_URL}/admin/student-verifications/${id}/proof`, {
    headers: getAuthToken() ? { Authorization: `Bearer ${getAuthToken()}` } : undefined,
  });
  if (!response.ok) throw new Error(`Download failed (${response.status})`);
  const blob = await response.blob();
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = `student-proof-${name.toLowerCase().replace(/\s+/g, "-")}-${id}`;
  document.body.appendChild(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(url);
}

export function StudentVerificationQueue() {
  const { t } = useAppT();
  const tv = t.studentVerification;
  const queryClient = useQueryClient();
  const [pending, setPending] = useState<VerificationDto[] | null>(null);
  const [busy, setBusy] = useState<number | null>(null);

  useEffect(() => {
    let active = true;
    apiRequest<VerificationDto[]>("/admin/student-verifications?status=pending")
      .then((payload) => {
        // apiRequest already unwraps the `data` envelope.
        const list = toList<VerificationDto>(payload);
        if (active) setPending(list);
      })
      .catch(() => {
        if (active) setPending([]);
      });
    return () => {
      active = false;
    };
  }, []);

  async function act(verification: VerificationDto, approve: boolean) {
    setBusy(verification.id);
    try {
      await apiRequest(
        `/admin/student-verifications/${verification.id}/${approve ? "approve" : "reject"}`,
        {
          method: "POST",
          body: approve ? undefined : { reason: tv.defaultRejectReason },
        },
      );
      setPending((prev) => (prev ?? []).filter((v) => v.id !== verification.id));
      // The users list below shows the verified state too: refetch it.
      void queryClient.invalidateQueries({ queryKey: ["admin", "people"] });
      toast.success(
        approve
          ? tv.approvedToast.replace("{name}", verification.user?.name ?? "")
          : tv.rejectedToast.replace("{name}", verification.user?.name ?? ""),
      );
    } catch (error) {
      toast.error(
        error instanceof ApiError || error instanceof Error ? error.message : tv.actionFailed,
      );
    } finally {
      setBusy(null);
    }
  }

  if (pending === null) {
    return (
      <Card className="mb-6 flex items-center gap-2 border-border/70 p-5 text-sm text-muted-foreground shadow-soft">
        <Loader2 className="h-4 w-4 animate-spin" /> {tv.loading}
      </Card>
    );
  }

  if (!pending.length) return null;

  return (
    <Card className="mb-6 border-border/70 p-5 shadow-soft">
      <div className="mb-4 flex items-center gap-2">
        <h3 className="text-lg font-bold">{tv.title}</h3>
        <Badge variant="secondary">
          {tv.pendingCount.replace("{count}", String(pending.length))}
        </Badge>
      </div>
      <div className="space-y-3">
        {pending.map((v) => (
          <div
            key={v.id}
            className="flex flex-wrap items-center gap-4 rounded-xl border border-border/70 p-3"
          >
            <Avatar className="h-10 w-10">
              <AvatarFallback className="bg-chart-3 font-bold text-primary-foreground">
                <GraduationCap className="h-5 w-5" />
              </AvatarFallback>
            </Avatar>
            <div className="min-w-0 flex-1">
              <p className="truncate font-semibold">{v.user?.name ?? tv.noDetails}</p>
              <p className="truncate text-sm text-muted-foreground">
                {[v.user?.email, v.user?.college, v.user?.country].filter(Boolean).join(" · ") ||
                  tv.noDetails}
              </p>
            </div>
            <Button
              size="sm"
              variant="outline"
              className="gap-1"
              disabled={busy === v.id}
              onClick={() =>
                downloadProof(v.id, v.user?.name ?? "student").catch(() =>
                  toast.error(tv.actionFailed),
                )
              }
            >
              <FileText className="h-4 w-4" /> {tv.proof}
            </Button>
            <Button
              size="sm"
              variant="hero"
              className="gap-1"
              disabled={busy === v.id}
              onClick={() => act(v, true)}
            >
              <CheckCircle2 className="h-4 w-4" /> {tv.approve}
            </Button>
            <Button
              size="sm"
              variant="outline"
              className="gap-1"
              disabled={busy === v.id}
              onClick={() => act(v, false)}
            >
              <X className="h-4 w-4" /> {tv.reject}
            </Button>
          </div>
        ))}
      </div>
    </Card>
  );
}
