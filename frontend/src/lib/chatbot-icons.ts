import {
  Bot,
  BookMarked,
  BookOpen,
  Building2,
  CalendarClock,
  CalendarDays,
  CreditCard,
  DollarSign,
  FileText,
  Flag,
  GraduationCap,
  HardDrive,
  HelpCircle,
  LayoutDashboard,
  Mic,
  MessagesSquare,
  PenSquare,
  Settings,
  ShieldCheck,
  Sparkle,
  Star,
  UserCircle,
  Users,
  Video,
  Wallet,
  type LucideIcon,
} from "lucide-react";

/**
 * Icons an admin can pick for an assistant option. Options store the icon by
 * name, so the set is explicit here rather than imported wholesale from lucide.
 */
export const CHATBOT_ICONS: Record<string, LucideIcon> = {
  Bot,
  BookMarked,
  BookOpen,
  Building2,
  CalendarClock,
  CalendarDays,
  CreditCard,
  DollarSign,
  FileText,
  Flag,
  GraduationCap,
  HardDrive,
  HelpCircle,
  LayoutDashboard,
  Mic,
  MessagesSquare,
  PenSquare,
  Settings,
  ShieldCheck,
  Sparkle,
  Star,
  UserCircle,
  Users,
  Video,
  Wallet,
};

export const CHATBOT_ICON_NAMES = Object.keys(CHATBOT_ICONS).sort();

/** Falls back to the generic bot icon for names we don't ship. */
export function chatbotIcon(name?: string | null): LucideIcon {
  return (name && CHATBOT_ICONS[name]) || Bot;
}
