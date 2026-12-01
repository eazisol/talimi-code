import { useCallback, useEffect, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Textarea } from "@/components/ui/textarea";
import { Checkbox } from "@/components/ui/checkbox";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { CheckCircle2, X, FileText, Loader2 } from "lucide-react";
import { toast } from "sonner";
import { mentorApi, type MentorDto } from "@/lib/mentor-api";
import { errorMessage } from "@/lib/api";
import { fill, useAppT } from "@/lib/i18n-app";

type Tab = "pending" | "approved" | "rejected";

export function MentorVerificationQueue() {
  const { t } = useAppT();
  const tv = t.adminVerification;
  const tm = t.mentorB4;
  const queryClient = useQueryClient();
  const [tab, setTab] = useState<Tab>("pending");
  const [list, setList] = useState<MentorDto[] | null>(null);
  const [busy, setBusy] = useState<number | null>(null);
  const [rejecting, setRejecting] = useState<MentorDto | null>(null);
  const [reason, setReason] = useState("");
  const [reasonError, setReasonError] = useState(false);

  const load = useCallback(async (status: Tab) => {
    try {
      setList(await mentorApi.adminMentors(status));
    } catch {
      setList([]);
    }
  }, []);

  useEffect(() => {
    setList(null);
    void load(tab);
  }, [tab, load]);

  const [approving, setApproving] = useState<MentorDto | null>(null);
  const [checkCert, setCheckCert] = useState(false);
  const [checkId, setCheckId] = useState(false);
  const [activatePlan, setActivatePlan] = useState(false);
  const [approveNote, setApproveNote] = useState("");

  async function approve(mentor: MentorDto) {
    if (!mentor.profile_id) return;
    setBusy(mentor.profile_id);
    try {
      await mentorApi.approveMentor(mentor.profile_id, {
        checklist: [checkCert && "certificate_checked", checkId && "identity_checked"].filter(
          Boolean,
        ) as string[],
        note: approveNote.trim() || undefined,
        activate_plan: activatePlan,
      });
      setApproving(null);
      toast.success(fill(tv.approvedToast, { name: mentor.name }));
      void queryClient.invalidateQueries({ queryKey: ["admin", "people"] });
      await load(tab);
    } catch (error) {
      toast.error(errorMessage(error, tv.actionFailed));
    } finally {
      setBusy(null);
    }
  }

  async function confirmReject() {
    if (!rejecting?.profile_id) return;
    if (!reason.trim()) {
      setReasonError(true);
      return;
    }
    setBusy(rejecting.profile_id);
    try {
      await mentorApi.rejectMentor(rejecting.profile_id, reason.trim());
      toast.success(fill(tv.rejectedToast, { name: rejecting.name }));
      setRejecting(null);
      setReason("");
      void queryClient.invalidateQueries({ queryKey: ["admin", "people"] });
      await load(tab);
    } catch (error) {
      toast.error(errorMessage(error, tv.actionFailed));
    } finally {
      setBusy(null);
    }
  }

  async function openCertificate(mentor: MentorDto) {
    if (!mentor.profile_id) return;
    try {
      const url = await mentorApi.adminCertificateUrl(mentor.profile_id);
      window.open(url, "_blank", "noopener");
    } catch {
      toast.error(tm.certificateOpenFailed);
    }
  }

  const tabs: { id: Tab; label: string }[] = [
    { id: "pending", label: tm.tabPending },
    { id: "approved", label: tm.tabApproved },
    { id: "rejected", label: tm.tabRejected },
  ];

  return (
    <Card className="mb-6 border-border/70 p-5 shadow-soft" data-testid="mentor-queue">
      <div className="mb-4 flex flex-wrap items-center gap-2">
        <h3 className="text-lg font-bold">{tv.title}</h3>
        {tab === "pending" && list && list.length > 0 && (
          <Badge variant="secondary">{fill(tv.pendingCount, { count: list.length })}</Badge>
        )}
        <div className="ms-auto flex flex-wrap gap-1.5" role="tablist">
          {tabs.map((x) => (
            <Button
              key={x.id}
              size="sm"
              role="tab"
              aria-selected={tab === x.id}
              data-testid={`mentor-tab-${x.id}`}
              variant={tab === x.id ? "hero" : "outline"}
              onClick={() => setTab(x.id)}
            >
              {x.label}
            </Button>
          ))}
        </div>
      </div>

      {list === null ? (
        <p className="flex items-center gap-2 text-sm text-muted-foreground">
          <Loader2 className="h-4 w-4 animate-spin" /> {tv.loading}
        </p>
      ) : list.length === 0 ? (
        <p className="text-sm text-muted-foreground" data-testid="mentor-queue-empty">
          {tm.emptyQueue}
        </p>
      ) : (
        <div className="space-y-3">
          {list.map((m) => (
            <div
              key={m.profile_id}
              data-testid="mentor-row"
              data-email={m.email}
              className="flex flex-wrap items-center gap-3 rounded-xl border border-border/70 p-3"
            >
              <Avatar className="h-10 w-10">
                <AvatarFallback className="bg-chart-3 font-bold text-primary-foreground">
                  {m.initials}
                </AvatarFallback>
              </Avatar>
              <div className="min-w-0 flex-1 basis-48">
                <p className="truncate font-semibold">{m.name}</p>
                <p className="truncate text-sm text-muted-foreground">
                  {[m.profession, m.field, m.university].filter(Boolean).join(" · ") ||
                    tv.noDetails}
                </p>
                {m.email && <p className="truncate text-xs text-muted-foreground">{m.email}</p>}
                {tab === "rejected" && m.rejection_reason && (
                  <p className="text-xs text-destructive">{m.rejection_reason}</p>
                )}
              </div>
              {tab === "approved" && (
                <Badge variant={m.provider_plan_active ? "secondary" : "outline"}>
                  {m.provider_plan_active ? tm.planOn : tm.planOff}
                </Badge>
              )}
              {m.has_certificate ? (
                <Button
                  size="sm"
                  variant="outline"
                  className="gap-1"
                  onClick={() => openCertificate(m)}
                >
                  <FileText className="h-4 w-4" /> {tv.certificate}
                </Button>
              ) : (
                <span className="text-xs text-muted-foreground">{tm.noCertificate}</span>
              )}
              {tab !== "approved" && (
                <Button
                  size="sm"
                  variant="hero"
                  className="gap-1"
                  data-testid="mentor-approve"
                  disabled={busy === m.profile_id}
                  onClick={() => {
                    setCheckCert(false);
                    setCheckId(false);
                    setActivatePlan(false);
                    setApproveNote("");
                    setApproving(m);
                  }}
                >
                  <CheckCircle2 className="h-4 w-4" /> {tv.approve}
                </Button>
              )}
              {tab !== "rejected" && (
                <Button
                  size="sm"
                  variant="outline"
                  className="gap-1"
                  data-testid="mentor-reject"
                  disabled={busy === m.profile_id}
                  onClick={() => {
                    setReason("");
                    setReasonError(false);
                    setRejecting(m);
                  }}
                >
                  <X className="h-4 w-4" /> {tv.reject}
                </Button>
              )}
            </div>
          ))}
        </div>
      )}

      <Dialog open={!!approving} onOpenChange={(open) => !open && setApproving(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{tm.approveTitle}</DialogTitle>
            <DialogDescription>{tm.approveDescription}</DialogDescription>
          </DialogHeader>
          <div className="grid gap-3 text-sm">
            <label className="flex items-center gap-2">
              <Checkbox
                data-testid="mentor-check-certificate"
                checked={checkCert}
                onCheckedChange={(v) => setCheckCert(v === true)}
              />
              {tm.checkCertificate}
            </label>
            <label className="flex items-center gap-2">
              <Checkbox
                data-testid="mentor-check-identity"
                checked={checkId}
                onCheckedChange={(v) => setCheckId(v === true)}
              />
              {tm.checkIdentity}
            </label>
            <label className="flex items-center gap-2">
              <Checkbox
                data-testid="mentor-approve-plan"
                checked={activatePlan}
                onCheckedChange={(v) => setActivatePlan(v === true)}
              />
              {tm.approveActivatePlan}
            </label>
            <label className="grid gap-1.5 font-medium">
              {tm.approveNote}
              <Textarea
                value={approveNote}
                maxLength={500}
                onChange={(e) => setApproveNote(e.target.value)}
              />
            </label>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setApproving(null)}>
              {tm.cancel}
            </Button>
            <Button
              variant="hero"
              data-testid="mentor-approve-confirm"
              disabled={busy !== null || !checkCert || !checkId}
              onClick={() => approving && approve(approving)}
            >
              {tm.approveConfirm}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={!!rejecting} onOpenChange={(open) => !open && setRejecting(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{tm.rejectTitle}</DialogTitle>
            <DialogDescription>{tm.rejectDescription}</DialogDescription>
          </DialogHeader>
          <label className="grid gap-1.5 text-sm font-medium">
            {tm.rejectReason}
            <Textarea
              value={reason}
              maxLength={500}
              data-testid="mentor-reject-reason"
              placeholder={tm.rejectReasonPlaceholder}
              onChange={(e) => {
                setReason(e.target.value);
                setReasonError(false);
              }}
            />
          </label>
          {reasonError && (
            <p role="alert" className="text-sm text-destructive">
              {tm.rejectReasonRequired}
            </p>
          )}
          <DialogFooter>
            <Button variant="outline" onClick={() => setRejecting(null)}>
              {tm.cancel}
            </Button>
            <Button
              variant="hero"
              data-testid="mentor-reject-confirm"
              disabled={busy !== null}
              onClick={confirmReject}
            >
              {tm.rejectConfirm}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </Card>
  );
}
