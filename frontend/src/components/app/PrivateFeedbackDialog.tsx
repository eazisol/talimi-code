import { useState } from "react";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Textarea } from "@/components/ui/textarea";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from "@/components/ui/dialog";
import { errorMessage } from "@/lib/api";
import { feedbackApi } from "@/lib/sessions-api";
import { useAppT } from "@/lib/i18n-app";

/**
 * Private feedback / complaint to the Talimi administrators. The sender's name is hidden from the other person and the public and kept for authorized administrators only (client decision 2026-12-01).
 * `aboutUserId` is the other participant of a session the sender really shared; it enables the "complaint" option.
 */
export function PrivateFeedbackDialog({ aboutUserId }: { aboutUserId?: number }) {
  const { t } = useAppT();
  const p = t.platformFeedback;
  const [open, setOpen] = useState(false);
  const [message, setMessage] = useState("");
  const [complaint, setComplaint] = useState(false);
  const [sending, setSending] = useState(false);

  const send = async () => {
    setSending(true);
    try {
      await feedbackApi.send({
        message: message.trim(),
        about_user_id: complaint ? aboutUserId : undefined,
        category: complaint ? "complaint" : "general",
      });
      toast.success(p.fbSent);
      setOpen(false);
      setMessage("");
      setComplaint(false);
    } catch (cause) {
      toast.error(errorMessage(cause, p.fbFailed));
    } finally {
      setSending(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={setOpen}>
      <DialogTrigger asChild>
        <Button size="sm" variant="ghost" data-testid="private-feedback-open">
          {p.fbButton}
        </Button>
      </DialogTrigger>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{p.fbTitle}</DialogTitle>
          <DialogDescription>{p.fbBody}</DialogDescription>
        </DialogHeader>
        <Textarea
          aria-label={p.fbPlaceholder}
          placeholder={p.fbPlaceholder}
          maxLength={3000}
          value={message}
          onChange={(e) => setMessage(e.target.value)}
        />
        <p className="text-xs text-muted-foreground">{p.fbPolicy}</p>
        {aboutUserId !== undefined && (
          <label className="flex items-center gap-2 text-sm">
            <input
              type="checkbox"
              checked={complaint}
              onChange={(e) => setComplaint(e.target.checked)}
            />
            {p.fbAbout}
          </label>
        )}
        <DialogFooter>
          <Button
            variant="brand"
            onClick={() => void send()}
            disabled={sending || message.trim().length < 5}
          >
            {sending ? <Loader2 className="h-4 w-4 animate-spin" /> : null} {p.fbSend}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
