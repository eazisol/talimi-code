import { useRef, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { BadgeCheck, Clock, FileUp, ShieldX } from "lucide-react";
import { toast } from "sonner";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { ApiError } from "@/lib/api";
import { PROOF_MAX_BYTES, PROOF_TYPES, accountB5Api, useAccountB5 } from "@/lib/account-b5-api";
import { useAuth } from "@/lib/auth";
import { tx } from "@/lib/i18n-app";

/** Student side of verification: current status, upload and resubmit. */
export function StudentVerificationCard() {
  const v = useAccountB5().verification;
  const auth = useAuth();
  const queryClient = useQueryClient();
  const input = useRef<HTMLInputElement>(null);
  const [file, setFile] = useState<File | null>(null);
  const [error, setError] = useState("");

  const status = useQuery({
    queryKey: ["student", "verification"],
    queryFn: accountB5Api.verification,
  });
  const submit = useMutation({
    mutationFn: (proof: File) => accountB5Api.submitVerification(proof),
    onSuccess: async () => {
      setFile(null);
      if (input.current) input.current.value = "";
      toast.success(v.submitted);
      await queryClient.invalidateQueries({ queryKey: ["student", "verification"] });
      await auth.refresh();
    },
    onError: (cause) =>
      setError(
        cause instanceof ApiError
          ? cause.code === "ALREADY_VERIFIED"
            ? v.alreadyVerified
            : tx(cause.message)
          : v.failed,
      ),
  });

  function choose(next: File | null) {
    setError("");
    if (!next) return setFile(null);
    if (!PROOF_TYPES.includes(next.type)) {
      setFile(null);
      return setError(v.badType);
    }
    if (next.size > PROOF_MAX_BYTES) {
      setFile(null);
      return setError(v.tooLarge);
    }
    setFile(next);
  }

  const current = status.data?.status ?? null;
  const label = current ? v[current] : v.none;
  const Icon = current === "approved" ? BadgeCheck : current === "rejected" ? ShieldX : Clock;

  return (
    <Card className="border-border/70 p-6 shadow-soft" data-testid="student-verification-card">
      <div className="flex items-center gap-2">
        <BadgeCheck className="h-5 w-5 text-primary" />
        <h2 className="font-display text-xl font-bold">{v.title}</h2>
      </div>
      <p className="mt-1 text-sm text-muted-foreground">{v.body}</p>

      <div className="mt-4 flex flex-wrap items-center gap-2 text-sm">
        <span className="text-muted-foreground">{v.statusLabel}:</span>
        <Badge
          variant="secondary"
          data-testid="verification-status"
          data-status={current ?? "none"}
        >
          <Icon className="me-1 h-3.5 w-3.5" /> {label}
        </Badge>
      </div>
      {current === "rejected" && status.data?.rejection_reason && (
        <p className="mt-2 text-sm text-destructive">
          {v.reason.replace("{reason}", status.data.rejection_reason)}
        </p>
      )}
      {status.isError && <p className="mt-2 text-sm text-destructive">{v.loadFailed}</p>}

      {current !== "approved" && (
        <div className="mt-4 flex flex-wrap items-center gap-3">
          <label className="inline-flex cursor-pointer items-center gap-2 rounded-md border border-input px-3 py-1.5 text-sm font-medium">
            <FileUp className="h-4 w-4" />
            <span className="max-w-[14rem] truncate">{file ? file.name : v.choose}</span>
            <input
              ref={input}
              type="file"
              data-testid="verification-file"
              accept="application/pdf,image/png,image/jpeg,image/webp"
              className="hidden"
              onChange={(e) => choose(e.target.files?.[0] ?? null)}
            />
          </label>
          <Button
            variant="brand"
            size="sm"
            disabled={!file || submit.isPending}
            onClick={() => file && submit.mutate(file)}
          >
            {submit.isPending ? v.uploading : current ? v.resubmit : v.upload}
          </Button>
        </div>
      )}
      {error && (
        <p role="alert" className="mt-2 text-sm text-destructive">
          {error}
        </p>
      )}
    </Card>
  );
}
