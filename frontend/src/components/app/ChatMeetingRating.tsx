import { useState } from "react";
import { Star } from "lucide-react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { apiRequest, ApiError } from "@/lib/api";
import { useMeetingRatingText } from "@/lib/i18n/meeting-rating";
import { useSiteSettings } from "@/lib/site-settings";
import type { MeetingDto } from "@/lib/meetings-api";

/**
 * Student rating for a completed chat meeting that was not booked as a session. Shown only while the administrator setting
 * "providers.rate_chat_meetings" is on; the server enforces the same rule (completed, student only, once).
 */
export function ChatMeetingRating({
  meeting,
  isProvider,
}: {
  meeting: MeetingDto;
  isProvider: boolean;
}) {
  const tx = useMeetingRatingText();
  const site = useSiteSettings();
  const [rating, setRating] = useState(0);
  const [state, setState] = useState<"idle" | "sending" | "done">("idle");
  if (
    isProvider ||
    meeting.status !== "completed" ||
    meeting.session_id ||
    !site.rate_chat_meetings
  )
    return null;

  if (state === "done")
    return (
      <p className="mt-3 text-xs text-muted-foreground" data-testid="chat-rating-done">
        {tx.thanks}
      </p>
    );

  const send = async () => {
    setState("sending");
    try {
      await apiRequest(`/zoom-meetings/${meeting.id}/review`, { method: "POST", body: { rating } });
      setState("done");
    } catch (e) {
      setState("idle");
      toast.error(e instanceof ApiError && e.status === 422 ? tx.already : tx.failed);
    }
  };

  return (
    <div className="mt-3" data-testid="chat-rating">
      <p className="text-xs font-medium">{tx.title}</p>
      <div className="mt-1 flex items-center gap-1">
        {[1, 2, 3, 4, 5].map((n) => (
          <button
            key={n}
            type="button"
            aria-label={tx.star.replace("{n}", String(n))}
            aria-pressed={rating === n}
            onClick={() => setRating(n)}
            className="p-0.5"
          >
            <Star
              className={`h-5 w-5 ${n <= rating ? "fill-amber-400 text-amber-400" : "text-muted-foreground"}`}
            />
          </button>
        ))}
        <Button
          size="sm"
          className="ms-2"
          disabled={rating === 0 || state === "sending"}
          onClick={send}
        >
          {tx.send}
        </Button>
      </div>
    </div>
  );
}
