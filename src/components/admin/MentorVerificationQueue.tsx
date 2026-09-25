import { useEffect, useState } from "react";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { CheckCircle2, X, FileText, Loader2 } from "lucide-react";
import { toast } from "sonner";
import { mentorApi, type MentorDto } from "@/lib/mentor-api";
import { fill, useAppT } from "@/lib/i18n-app";

export function MentorVerificationQueue() {
  const { t } = useAppT();
  const tv = t.adminVerification;
  const [pending, setPending] = useState<MentorDto[] | null>(null);
  const [busy, setBusy] = useState<number | null>(null);

  useEffect(() => {
    let active = true;
    mentorApi
      .adminMentors("pending")
      .then((list) => active && setPending(list))
      .catch(() => active && setPending([]));
    return () => {
      active = false;
    };
  }, []);

  async function act(mentor: MentorDto, approve: boolean) {
    if (!mentor.profile_id) return;
    setBusy(mentor.profile_id);
    try {
      if (approve) await mentorApi.approveMentor(mentor.profile_id);
      else await mentorApi.rejectMentor(mentor.profile_id, "Certificate could not be verified.");
      setPending((prev) => (prev ?? []).filter((m) => m.profile_id !== mentor.profile_id));
      toast.success(fill(approve ? tv.approvedToast : tv.rejectedToast, { name: mentor.name }));
    } catch (error) {
      toast.error(error instanceof Error ? error.message : tv.actionFailed);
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
        <Badge variant="secondary">{fill(tv.pendingCount, { count: pending.length })}</Badge>
      </div>
      <div className="space-y-3">
        {pending.map((m) => (
          <div
            key={m.profile_id}
            className="flex flex-wrap items-center gap-4 rounded-xl border border-border/70 p-3"
          >
            <Avatar className="h-10 w-10">
              <AvatarFallback className="bg-chart-3 font-bold text-primary-foreground">
                {m.initials}
              </AvatarFallback>
            </Avatar>
            <div className="min-w-0 flex-1">
              <p className="truncate font-semibold">{m.name}</p>
              <p className="truncate text-sm text-muted-foreground">
                {[m.profession, m.field, m.university].filter(Boolean).join(" · ") || tv.noDetails}
              </p>
            </div>
            <Button asChild size="sm" variant="outline" className="gap-1">
              <a
                href={`/api/v1/admin/mentors/${m.profile_id}/certificate`}
                target="_blank"
                rel="noreferrer"
              >
                <FileText className="h-4 w-4" /> {tv.certificate}
              </a>
            </Button>
            <Button
              size="sm"
              variant="hero"
              className="gap-1"
              disabled={busy === m.profile_id}
              onClick={() => act(m, true)}
            >
              <CheckCircle2 className="h-4 w-4" /> {tv.approve}
            </Button>
            <Button
              size="sm"
              variant="outline"
              className="gap-1"
              disabled={busy === m.profile_id}
              onClick={() => act(m, false)}
            >
              <X className="h-4 w-4" /> {tv.reject}
            </Button>
          </div>
        ))}
      </div>
    </Card>
  );
}
