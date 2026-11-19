import {
  BadgeCheck,
  CalendarClock,
  FileAudio,
  Inbox,
  MessageSquare,
  MessagesSquare,
  ThumbsUp,
  Video,
} from "lucide-react";

/** Shared icon/label mapping so the bell menu and the page never disagree. */
export function iconFor(type: string) {
  if (type.startsWith("message.")) return MessageSquare;
  if (type.startsWith("booking.")) return CalendarClock;
  if (type.startsWith("session.")) return Video;
  if (type.startsWith("lecture.")) return FileAudio;
  if (type === "forum.replied") return MessagesSquare;
  if (type.startsWith("forum.")) return ThumbsUp;
  if (type.startsWith("mentor.")) return BadgeCheck;
  if (type.startsWith("reminder.")) return CalendarClock;
  return Inbox;
}

export function categoryFor(type: string) {
  if (type.startsWith("message.")) return "Message";
  if (type.startsWith("booking.")) return "Booking";
  if (type.startsWith("session.")) return "Session";
  if (type.startsWith("lecture.")) return "Recording";
  if (type.startsWith("forum.")) return "Community";
  if (type.startsWith("mentor.")) return "Verification";
  if (type.startsWith("reminder.")) return "Reminder";
  return "Notification";
}
