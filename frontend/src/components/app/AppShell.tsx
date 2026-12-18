import { useMessageUnread } from "@/lib/message-unread";
import { useEffect, useState, useSyncExternalStore, type ReactNode } from "react";
import { Link, useNavigate, useRouterState } from "@tanstack/react-router";
import {
  LayoutDashboard,
  Mic,
  FileText,
  GraduationCap,
  Users,
  CalendarDays,
  CalendarClock,
  HardDrive,
  CreditCard,
  Settings,
  Menu,
  Bell,
  Plus,
  BookMarked,
  UserCircle,
  MessagesSquare,
  LogOut,
  Video,
  DollarSign,
  Star,
  ShieldCheck,
  Flag,
  Wallet,
  PenSquare,
  Building2,
  BookOpen,
  Bot,
  ArrowLeft,
  RefreshCw,
  Bug,
  Clock,
  AlertTriangle,
  Lock,
  ClipboardList,
  PanelLeft,
  PanelLeftClose,
  Plug,
  SlidersHorizontal,
  ListChecks,
} from "lucide-react";
import { Logo, LogoIcon } from "@/components/brand/Logo";
import { Button } from "@/components/ui/button";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Sheet, SheetContent } from "@/components/ui/sheet";
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/components/ui/alert-dialog";
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from "@/components/ui/tooltip";
import { NotificationsMenu } from "@/components/app/NotificationsMenu";
import { UploadIndicator } from "@/components/app/UploadIndicator";
import { hasActiveTransfer, useUploadJobs } from "@/lib/upload-manager";
import { AssistantBot } from "@/components/app/AssistantBot";
import { UsernamePrompt } from "@/components/app/UsernamePrompt";
import { GlobalSearch } from "@/components/app/GlobalSearch";
import { LanguageSwitcher } from "@/components/brand/LanguageSwitcher";
import { ImpersonationBanner } from "@/components/admin/ImpersonationBanner";
import { useNotifications } from "@/lib/notifications-store";
import { useChromeHidden } from "@/lib/ui-chrome";
import { cn } from "@/lib/utils";
import { useAuth, type ProviderStatus } from "@/lib/auth";
import { isTalimiMobileApp } from "@/lib/mobile-app";
import { dashboardRouteForUser } from "@/lib/auth-routes";
import { openAssistant } from "@/lib/assistant-events";
import { fill, tx, useAppT } from "@/lib/i18n-app";

export type AppRole = "student" | "mentor" | "admin";

/**
 * Which account roles may render each shell. Strictly one-to-one: a student, a mentor and an
 * admin each see only their own shell and navigation (RoleGate enforces the same at route level).
 */
const shellAccess: Record<AppRole, AppRole[]> = {
  student: ["student"],
  mentor: ["mentor"],
  admin: ["admin"],
};

type NavItem = {
  label: string;
  to: string;
  icon: typeof LayoutDashboard;
  /** Instead of navigating, opens the assistant in the given mode. */
  assistant?: "report";
};

const studentNav: NavItem[] = [
  { label: "Dashboard", to: "/dashboard", icon: LayoutDashboard },
  { label: "Recordings", to: "/record", icon: Mic },
  // "Study" unifies Summaries / My Books / WhatsApp Summaries / Study Tools in one workspace.
  // CM-B2-06: reduces sidebar clutter. Old routes remain bookmarkable.
  { label: "Study", to: "/study", icon: GraduationCap },
  { label: "Courses", to: "/courses", icon: BookOpen },
  { label: "Planner", to: "/planner", icon: ClipboardList },
  { label: "Community", to: "/community", icon: Users },
  { label: "Providers", to: "/mentors", icon: Users },
  { label: "My sessions", to: "/sessions", icon: CalendarClock },
  { label: "Calendar", to: "/calendar", icon: CalendarDays },
  { label: "Google Drive", to: "/drive", icon: HardDrive },
  { label: "Messages", to: "/messages", icon: MessagesSquare },
  { label: "Notifications", to: "/notifications", icon: Bell },
  { label: "Profile", to: "/profile", icon: UserCircle },
  { label: "Subscription", to: "/profile/subscription", icon: CreditCard },
  { label: "Report a problem", to: "#report", icon: Bug, assistant: "report" },
];

const mentorNav: NavItem[] = [
  { label: "Dashboard", to: "/mentor", icon: LayoutDashboard },
  { label: "Sessions", to: "/mentor/sessions", icon: Video },
  { label: "Students", to: "/mentor/students", icon: Users },
  { label: "Messages", to: "/mentor/messages", icon: MessagesSquare },
  { label: "Community", to: "/community", icon: Users },
  { label: "Notifications", to: "/notifications", icon: Bell },
  { label: "Reviews", to: "/mentor/reviews", icon: Star },
  { label: "Earnings", to: "/mentor/earnings", icon: Wallet },
  { label: "Public profile", to: "/mentor/profile", icon: UserCircle },
  { label: "Settings", to: "/mentor/settings", icon: Settings },
  { label: "Report a problem", to: "#report", icon: Bug, assistant: "report" },
];

const adminNav: NavItem[] = [
  { label: "Overview", to: "/admin", icon: LayoutDashboard },
  { label: "Users", to: "/admin/users", icon: Users },
  { label: "Providers", to: "/admin/mentors", icon: GraduationCap },
  { label: "Admins", to: "/admin/list", icon: ShieldCheck },
  { label: "Orders", to: "/admin/orders", icon: DollarSign },
  { label: "Summaries", to: "/admin/summaries", icon: FileText },
  { label: "Processing", to: "/admin/processing", icon: RefreshCw },
  { label: "Reviews", to: "/admin/reviews", icon: Star },
  { label: "Feedbacks", to: "/admin/feedbacks", icon: MessagesSquare },
  { label: "Colleges", to: "/admin/colleges", icon: Building2 },
  { label: "Majors", to: "/admin/majors", icon: BookOpen },
  { label: "Blog", to: "/admin/blog", icon: PenSquare },
  { label: "Community", to: "/admin/community", icon: Flag },
  { label: "Assistant bot", to: "/admin/chatbot", icon: Bot },
  { label: "Expenses", to: "/admin/expenses", icon: DollarSign },
  { label: "Subjects", to: "/admin/subjects", icon: BookOpen },
  { label: "Plans", to: "/admin/plans", icon: DollarSign },
  { label: "Registration forms", to: "/admin/onboarding", icon: ListChecks },
  { label: "Platform Settings", to: "/admin/settings", icon: SlidersHorizontal },
  { label: "Integrations", to: "/admin/integrations", icon: Plug },
  { label: "WhatsApp", to: "/admin/whatsapp", icon: MessagesSquare },
];

/** Provider pages a not-yet-active mentor may still open: overview, profile (to fix and resubmit) and settings. */
const OPEN_MENTOR_PATHS = ["/mentor", "/mentor/profile", "/mentor/settings"];

function isGatedMentorPath(pathname: string) {
  if (!pathname.startsWith("/mentor")) return false;
  const clean = pathname.replace(/\/+$/, "") || "/";
  return !OPEN_MENTOR_PATHS.some((open) => clean === open || clean.startsWith(`${open}/`));
}

/** pending | rejected | inactive (approved, plan off) — the three states short of "active". */
export function providerStatusVariant(status: ProviderStatus): "pending" | "rejected" | "inactive" {
  if (status.verification_status === "rejected") return "rejected";
  if (status.verification_status === "approved") return "inactive";
  return "pending";
}

/**
 * Explains why the provider side is locked and what to do about it. The full
 * version replaces a gated page; `compact` is the banner on the overview.
 */
export function ProviderStatusCard({
  status,
  compact = false,
}: {
  status: ProviderStatus;
  compact?: boolean;
}) {
  const { t } = useAppT();
  const tp = t.providerStatus;
  const variant = providerStatusVariant(status);
  const Icon = variant === "pending" ? Clock : variant === "rejected" ? AlertTriangle : Wallet;
  const tone =
    variant === "rejected"
      ? "border-destructive/30 bg-destructive/5 text-destructive"
      : variant === "inactive"
        ? "border-chart-4/40 bg-chart-4/10 text-chart-4"
        : "border-primary/30 bg-primary/10 text-primary";
  const title =
    variant === "pending"
      ? tp.pendingTitle
      : variant === "rejected"
        ? tp.rejectedTitle
        : tp.inactiveTitle;
  const body = compact
    ? variant === "pending"
      ? tp.bannerPendingBody
      : variant === "rejected"
        ? tp.bannerRejectedBody
        : tp.bannerInactiveBody
    : variant === "pending"
      ? tp.pendingBody
      : variant === "rejected"
        ? tp.rejectedBody
        : tp.inactiveBody;

  const action =
    variant === "rejected" ? (
      <Button asChild variant="hero" size="sm">
        <Link to="/mentor/settings">{tp.fixAndResubmit}</Link>
      </Button>
    ) : variant === "inactive" ? (
      <Button asChild variant="outline" size="sm">
        <Link to="/contact">{tp.contactUs}</Link>
      </Button>
    ) : null;

  const reason = variant === "rejected" && (
    <div className="rounded-xl border border-border/70 bg-background p-3 text-sm">
      <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
        {tp.rejectedReason}
      </p>
      <p className="mt-1 text-foreground">{status.rejection_reason || tp.rejectedNoReason}</p>
    </div>
  );

  if (compact) {
    return (
      <div
        role="status"
        className={cn(
          "mb-6 flex flex-col gap-3 rounded-2xl border p-4 sm:flex-row sm:items-center",
          tone,
        )}
      >
        <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-background/70">
          <Icon className="h-5 w-5" />
        </span>
        <div className="min-w-0 flex-1">
          <p className="font-semibold">{title}</p>
          <p className="text-sm text-foreground/80">{body}</p>
          {variant === "rejected" && status.rejection_reason && (
            <p className="mt-1 text-sm text-foreground/80">
              <span className="font-medium">{tp.rejectedReason}:</span> {status.rejection_reason}
            </p>
          )}
        </div>
        {action && <div className="shrink-0">{action}</div>}
      </div>
    );
  }

  return (
    <div className="mx-auto max-w-lg">
      <p className="mb-4 flex items-center gap-2 text-sm text-muted-foreground">
        <Lock className="h-4 w-4" /> {tp.gatedHint}
      </p>
      <div className="rounded-2xl border border-border/70 bg-background p-6 shadow-soft sm:p-8">
        <span className={cn("grid h-14 w-14 place-items-center rounded-2xl border", tone)}>
          <Icon className="h-7 w-7" />
        </span>
        <h2 className="mt-4 font-display text-2xl font-bold">{title}</h2>
        <p className="mt-2 text-sm text-muted-foreground">{body}</p>
        {reason && <div className="mt-4">{reason}</div>}
        {variant === "pending" && (
          <div className="mt-5 rounded-xl border border-border/70 bg-secondary/40 p-4">
            <p className="text-sm font-semibold">{tp.pendingNext}</p>
            <ol className="mt-2 list-decimal space-y-1.5 ps-5 text-sm text-muted-foreground">
              <li>{tp.pendingStep1}</li>
              <li>{tp.pendingStep2}</li>
              <li>{tp.pendingStep3}</li>
            </ol>
          </div>
        )}
        {action && <div className="mt-6">{action}</div>}
      </div>
    </div>
  );
}

const roleConfig: Record<AppRole, { nav: NavItem[]; home: string }> = {
  student: { nav: studentNav, home: "/profile" },
  mentor: { nav: mentorNav, home: "/mentor" },
  admin: { nav: adminNav, home: "/admin" },
};

const mobileTabs: Record<AppRole, NavItem[]> = {
  student: [
    { label: "Home", to: "/dashboard", icon: LayoutDashboard },
    { label: "Record", to: "/record", icon: Mic },
    // "Study" covers Summaries + Books + Study Tools in the unified workspace.
    { label: "Study", to: "/study", icon: GraduationCap },
    { label: "Planner", to: "/planner", icon: ClipboardList },
    { label: "Profile", to: "/profile", icon: UserCircle },
  ],
  mentor: [
    { label: "Home", to: "/mentor", icon: LayoutDashboard },
    { label: "Sessions", to: "/mentor/sessions", icon: Video },
    { label: "Chats", to: "/mentor/messages", icon: MessagesSquare },
    { label: "Earnings", to: "/mentor/earnings", icon: Wallet },
    { label: "Profile", to: "/mentor/profile", icon: UserCircle },
  ],
  admin: [
    { label: "Overview", to: "/admin", icon: LayoutDashboard },
    { label: "Users", to: "/admin/users", icon: Users },
    { label: "Providers", to: "/admin/mentors", icon: GraduationCap },
    { label: "Orders", to: "/admin/orders", icon: DollarSign },
    { label: "Community", to: "/admin/community", icon: Flag },
  ],
};

function MobileTabBar({ role, isLocked }: { role: AppRole; isLocked?: (to: string) => boolean }) {
  const pathname = useRouterState({ select: (s) => s.location.pathname });
  const { nav: navLabel, t } = useAppT();
  const tabs = mobileTabs[role];
  const messageUnread = useMessageUnread();
  const active = tabs.reduce<string | null>((best, tab) => {
    // PROVIDER-MB-3: the home tab only owns its own page, otherwise it lights up on Settings, Students, ...
    const isHome = tab.to === "/mentor" || tab.to === "/dashboard" || tab.to === "/admin";
    const match = pathname === tab.to || (!isHome && pathname.startsWith(`${tab.to}/`));
    if (!match) return best;
    if (!best || tab.to.length > best.length) return tab.to;
    return best;
  }, null);

  return (
    <nav
      aria-label={t.a11y.primaryNav}
      className="fixed inset-x-0 bottom-0 z-50 border-t border-border bg-background/95 backdrop-blur-xl lg:hidden"
    >
      <ul className="grid grid-cols-5">
        {tabs.map((tab) => {
          const isActive = active === tab.to;
          const isPrimary = tab.label === "Record";
          const locked = isLocked?.(tab.to) ?? false;
          return (
            <li key={tab.label} className="min-w-0">
              <Link
                to={tab.to}
                title={locked ? t.providerStatus.lockedNav : undefined}
                className={cn(
                  "flex h-16 flex-col items-center justify-center gap-1 px-1 text-[10px] font-semibold transition-colors",
                  isActive ? "text-primary" : "text-muted-foreground",
                  locked && "opacity-50",
                )}
              >
                <span
                  className={cn(
                    "relative grid h-9 w-9 shrink-0 place-items-center rounded-2xl transition-all",
                    isPrimary
                      ? "bg-gradient-brand text-primary-foreground shadow-glow"
                      : isActive
                        ? "bg-secondary text-primary"
                        : "",
                  )}
                >
                  <tab.icon className="h-[18px] w-[18px]" />
                  {(tab.to === "/messages" || tab.to === "/mentor/messages") && messageUnread > 0 && (
                    <span
                      aria-label={fill(t.a11y.unreadBadge, { count: messageUnread })}
                      className="absolute -end-0.5 -top-0.5 grid h-4 min-w-4 place-items-center rounded-full bg-primary px-0.5 text-[9px] font-bold text-primary-foreground"
                    >
                      {messageUnread > 99 ? "99+" : messageUnread}
                    </span>
                  )}
                </span>
                <span className="line-clamp-2 w-full break-words text-center leading-tight">
                  {navLabel(tab.label)}
                </span>
              </Link>
            </li>
          );
        })}
      </ul>
    </nav>
  );
}

function SidebarNav({
  nav,
  activeLabel,
  onNavigate,
  isLocked,
  collapsed,
  tooltipSide,
}: {
  nav: NavItem[];
  activeLabel: string;
  onNavigate?: () => void;
  /** Items that lead to a gated provider page: still navigable, but muted. */
  isLocked?: (to: string) => boolean;
  /** When true render icon-only mode with tooltips. */
  collapsed?: boolean;
  /** Which side tooltips appear on (RTL-aware). Defaults to "right". */
  tooltipSide?: "left" | "right";
}) {
  const { unreadCount } = useNotifications();
  const messageUnread = useMessageUnread();
  const countFor = (to: string) =>
    to === "/notifications" ? unreadCount : to === "/messages" || to === "/mentor/messages" ? messageUnread : 0;
  const { nav: navLabel, t } = useAppT();
  const side = tooltipSide ?? "right";

  if (collapsed) {
    return (
      <nav
        aria-label={t.a11y.primaryNav}
        className="flex min-h-0 flex-1 flex-col items-center gap-1 overflow-y-auto py-3"
      >
        {nav.map((n) => {
          const active = n.label === activeLabel;
          const count = countFor(n.to);
          const locked = isLocked?.(n.to) ?? false;
          const label = navLabel(n.label);

          if (n.assistant) {
            return (
              <Tooltip key={n.label}>
                <TooltipTrigger asChild>
                  <button
                    type="button"
                    onClick={() => {
                      onNavigate?.();
                      openAssistant(n.assistant!);
                    }}
                    className="flex h-10 w-10 items-center justify-center rounded-xl text-sidebar-foreground transition-colors hover:bg-sidebar-accent hover:text-sidebar-accent-foreground"
                  >
                    <n.icon className="h-[18px] w-[18px]" />
                  </button>
                </TooltipTrigger>
                <TooltipContent side={side}>{label}</TooltipContent>
              </Tooltip>
            );
          }

          return (
            <Tooltip key={n.label}>
              <TooltipTrigger asChild>
                <Link
                  to={n.to}
                  onClick={onNavigate}
                  title={locked ? t.providerStatus.lockedNav : undefined}
                  className={cn(
                    "relative flex h-10 w-10 items-center justify-center rounded-xl transition-colors",
                    active
                      ? "bg-sidebar-primary text-sidebar-primary-foreground shadow-soft"
                      : "text-sidebar-foreground hover:bg-sidebar-accent hover:text-sidebar-accent-foreground",
                    locked && "opacity-50",
                  )}
                >
                  <n.icon className="h-[18px] w-[18px]" />
                  {count > 0 && (
                    <span
                      aria-label={fill(t.a11y.unreadBadge, { count })}
                      className="absolute -end-0.5 -top-0.5 grid h-4 min-w-4 place-items-center rounded-full bg-primary px-0.5 text-[9px] font-bold text-primary-foreground"
                    >
                      {count > 99 ? "99+" : count}
                    </span>
                  )}
                </Link>
              </TooltipTrigger>
              <TooltipContent side={side}>
                {label}
                {count > 0 ? ` (${count})` : ""}
                {locked ? ` · ${t.providerStatus.lockedNav}` : ""}
              </TooltipContent>
            </Tooltip>
          );
        })}
      </nav>
    );
  }

  return (
    <nav
      aria-label={t.a11y.primaryNav}
      className="flex min-h-0 flex-1 flex-col gap-1 overflow-y-auto p-3"
    >
      {nav.map((n) => {
        const active = n.label === activeLabel;
        // Live unread counter on the Notifications entry.
        const count = countFor(n.to);
        if (n.assistant) {
          return (
            <button
              key={n.label}
              type="button"
              onClick={() => {
                onNavigate?.();
                openAssistant(n.assistant!);
              }}
              className="flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium text-sidebar-foreground transition-colors hover:bg-sidebar-accent hover:text-sidebar-accent-foreground"
            >
              <n.icon className="h-[18px] w-[18px]" />
              <span className="flex-1 truncate text-start">{navLabel(n.label)}</span>
            </button>
          );
        }
        const locked = isLocked?.(n.to) ?? false;
        return (
          <Link
            key={n.label}
            to={n.to}
            onClick={onNavigate}
            title={locked ? t.providerStatus.lockedNav : undefined}
            className={cn(
              "flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-colors",
              active
                ? "bg-sidebar-primary text-sidebar-primary-foreground shadow-soft"
                : "text-sidebar-foreground hover:bg-sidebar-accent hover:text-sidebar-accent-foreground",
              locked && "opacity-50",
            )}
          >
            <n.icon className="h-[18px] w-[18px]" />
            <span className="flex-1 truncate">{navLabel(n.label)}</span>
            {locked && <Lock className="h-3.5 w-3.5 shrink-0 opacity-70" aria-hidden />}
            {count > 0 && (
              <span
                aria-label={fill(t.a11y.unreadBadge, { count })}
                className={cn(
                  "grid h-5 min-w-5 shrink-0 place-items-center rounded-full px-1.5 text-[10px] font-bold",
                  active
                    ? "bg-sidebar-primary-foreground text-sidebar-primary"
                    : "bg-primary text-primary-foreground",
                )}
              >
                {count > 99 ? "99+" : count}
              </span>
            )}
          </Link>
        );
      })}
    </nav>
  );
}

/**
 * True below Tailwind's `sm` breakpoint (640px). Used to mount the page action in exactly ONE
 * place: the action usually owns a dialog with shared open state, so rendering it twice (and
 * hiding one copy with CSS) would open two dialogs at once.
 */
function usePhoneViewport(): boolean {
  return useSyncExternalStore(
    (notify) => {
      const query = window.matchMedia("(max-width: 639px)");
      query.addEventListener("change", notify);
      return () => query.removeEventListener("change", notify);
    },
    () => window.matchMedia("(max-width: 639px)").matches,
    () => false,
  );
}

export function AppShell({
  title,
  children,
  action,
  activeLabel,
  role: roleProp = "student",
}: {
  title: string;
  children: ReactNode;
  action?: ReactNode;
  activeLabel?: string;
  /** `"auto"` is for pages shared by several roles: they render inside the signed-in user's own shell. */
  role?: AppRole | "auto";
}) {
  const phoneViewport = usePhoneViewport();
  const [open, setOpen] = useState(false);
  const [confirmLogout, setConfirmLogout] = useState(false);
  const [nativeMobileApp, setNativeMobileApp] = useState(false);
  const [sidebarCollapsed, setSidebarCollapsed] = useState<boolean>(() => {
    if (typeof window === "undefined") return false;
    return window.localStorage.getItem("talimi:sidebar-collapsed") === "true";
  });
  const auth = useAuth();
  const { t, dir } = useAppT();
  const uploadJobs = useUploadJobs();
  const uploadsInFlight = uploadJobs.filter((job) => job.status === "uploading").length;
  const chromeHidden = useChromeHidden();
  const navigate = useNavigate();
  const pathname = useRouterState({ select: (s) => s.location.pathname });
  const role: AppRole =
    roleProp === "auto"
      ? auth.user?.role === "mentor"
        ? "mentor"
        : auth.user?.role === "admin"
          ? "admin"
          : "student"
      : roleProp;
  const cfg = roleConfig[role];
  const mobileHome = role === "mentor" ? "/mentor" : role === "admin" ? "/admin" : "/dashboard";
  const dashboardHome = dashboardRouteForUser(auth.user);
  const showMobileBack = nativeMobileApp && pathname !== mobileHome;
  const displayedName = auth.user?.name ?? "";
  const roleSub =
    role === "mentor"
      ? t.shell.mentorSub
      : role === "admin"
        ? t.shell.adminSub
        : t.shell.studentSub;
  const displayedSub = role === "student" && auth.me?.plan ? tx(auth.me.plan.name) : roleSub;
  const displayedInitials = displayedName
    .split(/\s+/)
    .map((part) => part[0])
    .join("")
    .slice(0, 2)
    .toUpperCase();

  // Provider pages stay locked until an admin has approved the certificate AND
  // switched on the provider plan. Admins are never gated, and the overview,
  // profile and settings stay open so the mentor can fix and resubmit.
  const providerStatus = auth.user?.role === "mentor" ? (auth.user.provider ?? null) : null;
  const providerLocked = role === "mentor" && providerStatus !== null && !providerStatus.active;
  const isLocked = (to: string) => providerLocked && isGatedMentorPath(to);
  const pageGated = providerLocked && isGatedMentorPath(pathname);

  useEffect(() => {
    setNativeMobileApp(isTalimiMobileApp());
  }, []);

  async function signOut() {
    await auth.logout();
    navigate({ to: "/login", replace: true });
  }

  /** An upload still transferring would be cancelled by logging out, so ask first. */
  function requestSignOut() {
    if (hasActiveTransfer()) {
      setConfirmLogout(true);
      return;
    }
    void signOut();
  }

  function toggleSidebar() {
    const next = !sidebarCollapsed;
    setSidebarCollapsed(next);
    window.localStorage.setItem("talimi:sidebar-collapsed", String(next));
  }

  function goBack() {
    if (typeof window !== "undefined" && window.history.length > 1) {
      window.history.back();
      return;
    }
    if (role === "mentor") navigate({ to: "/mentor" });
    else if (role === "admin") navigate({ to: "/admin" });
    else navigate({ to: "/dashboard" });
  }

  // Every app surface is private. Wait for the session check, then gate on the
  // signed-in account's real role — never on which shell the route asked for.
  if (auth.loading) {
    return (
      <div className="grid min-h-screen place-items-center bg-background text-sm text-muted-foreground">
        {t.shell.loadingAccount}
      </div>
    );
  }

  if (!auth.isAuthenticated || !auth.user) {
    return (
      <div className="grid min-h-screen place-items-center bg-background px-4">
        <div className="max-w-sm text-center">
          <h1 className="font-display text-2xl font-bold">{t.shell.signInTitle}</h1>
          <p className="mt-2 text-sm text-muted-foreground">{t.shell.signInBody}</p>
          <Button asChild variant="hero" className="mt-5">
            <Link to="/login">{t.shell.logIn}</Link>
          </Button>
        </div>
      </div>
    );
  }

  if (!shellAccess[role].includes(auth.user.role)) {
    return (
      <div className="grid min-h-screen place-items-center bg-background px-4">
        <div className="max-w-sm text-center">
          <h1 className="font-display text-2xl font-bold">{t.shell.noAccessTitle}</h1>
          <p className="mt-2 text-sm text-muted-foreground">{t.shell.noAccessRole}</p>
          <Button asChild variant="hero" className="mt-5">
            <Link to={dashboardRouteForUser(auth.user)}>{t.shell.backToDashboard}</Link>
          </Button>
        </div>
      </div>
    );
  }
  return (
    <div className="flex min-h-screen flex-col bg-secondary/30">
      <ImpersonationBanner />
      <div className="flex min-h-0 flex-1">
        {/* Desktop sidebar */}
        <TooltipProvider>
          <aside
            data-testid="app-sidebar"
            data-collapsed={sidebarCollapsed}
            className={cn(
              "sticky top-0 hidden h-screen shrink-0 flex-col border-e border-sidebar-border bg-sidebar lg:flex",
              "transition-[width] duration-200",
              sidebarCollapsed ? "w-16" : "w-64",
            )}
          >
            {/* Logo / brand */}
            <div
              className={cn(
                "flex h-16 shrink-0 items-center border-b border-sidebar-border",
                sidebarCollapsed ? "justify-center" : "px-5",
              )}
            >
              {sidebarCollapsed ? (
                <Tooltip>
                  <TooltipTrigger asChild>
                    <LogoIcon to={dashboardHome} />
                  </TooltipTrigger>
                  <TooltipContent side={dir === "rtl" ? "left" : "right"}>Talimi</TooltipContent>
                </Tooltip>
              ) : (
                <Logo to={dashboardHome} />
              )}
            </div>

            <SidebarNav
              nav={cfg.nav}
              activeLabel={activeLabel ?? title}
              isLocked={isLocked}
              collapsed={sidebarCollapsed}
              tooltipSide={dir === "rtl" ? "left" : "right"}
            />

            {/* Collapse / expand toggle */}
            <div
              className={cn(
                "flex shrink-0 items-center border-t border-sidebar-border p-2",
                sidebarCollapsed ? "justify-center" : "justify-end",
              )}
            >
              <Tooltip>
                <TooltipTrigger asChild>
                  <button
                    type="button"
                    data-testid="sidebar-toggle"
                    onClick={toggleSidebar}
                    aria-label={sidebarCollapsed ? t.shell.expandSidebar : t.shell.collapseSidebar}
                    className="rounded-lg p-1.5 text-muted-foreground transition-colors hover:bg-sidebar-accent hover:text-sidebar-accent-foreground"
                  >
                    {sidebarCollapsed ? (
                      <PanelLeft className="h-4 w-4" />
                    ) : (
                      <PanelLeftClose className="h-4 w-4" />
                    )}
                  </button>
                </TooltipTrigger>
                <TooltipContent side={dir === "rtl" ? "left" : "right"}>
                  {sidebarCollapsed ? t.shell.expandSidebar : t.shell.collapseSidebar}
                </TooltipContent>
              </Tooltip>
            </div>

            {/* User profile footer */}
            <div className="border-t border-sidebar-border p-3">
              {sidebarCollapsed ? (
                <Tooltip>
                  <TooltipTrigger asChild>
                    <Link
                      to={cfg.home}
                      className="flex justify-center rounded-xl p-2 transition-colors hover:bg-sidebar-accent"
                    >
                      <Avatar className="h-9 w-9">
                        <AvatarFallback className="bg-gradient-brand text-primary-foreground">
                          {displayedInitials}
                        </AvatarFallback>
                      </Avatar>
                    </Link>
                  </TooltipTrigger>
                  <TooltipContent side={dir === "rtl" ? "left" : "right"}>
                    <p className="font-semibold">{displayedName}</p>
                    <p className="text-xs text-muted-foreground/80">{displayedSub}</p>
                  </TooltipContent>
                </Tooltip>
              ) : (
                <Link
                  to={cfg.home}
                  className="flex items-center gap-3 rounded-xl p-2 transition-colors hover:bg-sidebar-accent"
                >
                  <Avatar className="h-9 w-9">
                    <AvatarFallback className="bg-gradient-brand text-primary-foreground">
                      {displayedInitials}
                    </AvatarFallback>
                  </Avatar>
                  <div className="min-w-0">
                    <p className="truncate text-sm font-semibold">{displayedName}</p>
                    <p className="truncate text-xs text-muted-foreground">{displayedSub}</p>
                  </div>
                </Link>
              )}
            </div>
          </aside>
        </TooltipProvider>

        <div className="flex min-w-0 flex-1 flex-col">
          {/* Topbar */}
          <header className="sticky top-0 z-40 border-b border-border bg-background/80 backdrop-blur-xl">
            <div className="flex h-16 items-center gap-2 px-3 sm:gap-3 sm:px-6">
              {showMobileBack && (
                <Button
                  variant="ghost"
                  size="icon"
                  aria-label={t.shell.goBack}
                  className="lg:hidden"
                  onClick={goBack}
                >
                  <ArrowLeft className="h-5 w-5 rtl:rotate-180" />
                </Button>
              )}
              <Button
                variant="ghost"
                size="icon"
                aria-label={t.shell.openMenu}
                className="lg:hidden"
                onClick={() => setOpen(true)}
              >
                <Menu />
              </Button>
              <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent
                  side={dir === "rtl" ? "right" : "left"}
                  className="flex w-72 flex-col p-0"
                >
                  <div className="flex h-16 shrink-0 items-center border-b border-sidebar-border px-5">
                    <Logo to={dashboardHome} />
                  </div>
                  <SidebarNav
                    nav={cfg.nav}
                    activeLabel={activeLabel ?? title}
                    onNavigate={() => setOpen(false)}
                    isLocked={isLocked}
                  />
                  {/* The top-bar switcher is hidden below `sm`, so phones (and the
                      Capacitor app) change language from the menu instead. */}
                  <div className="flex shrink-0 items-center justify-between gap-3 border-t border-sidebar-border px-6 py-3">
                    <span className="text-sm font-medium text-sidebar-foreground">
                      {t.profileEdit.language}
                    </span>
                    <LanguageSwitcher className="h-10 px-3" label={t.profileEdit.language} />
                  </div>
                </SheetContent>
              </Sheet>

              <h1 className="line-clamp-2 font-display text-base font-bold leading-tight sm:truncate sm:text-xl">{title}</h1>

              <div className="ms-auto flex items-center gap-2">
                <GlobalSearch className="hidden lg:block" />
                <LanguageSwitcher className="hidden sm:inline-flex" />
                <UploadIndicator />
                <NotificationsMenu />
                {auth.isAuthenticated && (
                  <Button
                    variant="ghost"
                    size="icon"
                    aria-label={t.shell.logOut}
                    title={t.shell.logOut}
                    onClick={requestSignOut}
                  >
                    <LogOut className="h-5 w-5" />
                  </Button>
                )}
                {!phoneViewport ? <span className="hidden sm:inline-flex">{action}</span> : null}
              </div>
            </div>
          </header>

          <main className="flex-1 p-4 pb-36 sm:p-6 sm:pb-28 lg:p-8 lg:pb-8">
            {/* The header slot above is sm+ only, so phones get the page action (New course,
                Upload book, ...) at the top of the page instead of losing it. */}
            {phoneViewport && action ? <div className="mb-4 flex justify-end">{action}</div> : null}
            {pageGated && providerStatus ? (
              <ProviderStatusCard status={providerStatus} />
            ) : (
              children
            )}
          </main>
        </div>
      </div>
      {!chromeHidden && <MobileTabBar role={role} isLocked={isLocked} />}
      {!chromeHidden && <AssistantBot />}
      {!chromeHidden && <UsernamePrompt />}
      <AlertDialog open={confirmLogout} onOpenChange={setConfirmLogout}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t.shell.uploadInProgressTitle}</AlertDialogTitle>
            <AlertDialogDescription>
              {uploadsInFlight === 1
                ? t.shell.uploadInProgressOne
                : fill(t.shell.uploadInProgressMany, { count: uploadsInFlight })}{" "}
              {t.shell.uploadInProgressBody}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{t.shell.staySignedIn}</AlertDialogCancel>
            <AlertDialogAction
              onClick={() => {
                setConfirmLogout(false);
                void signOut();
              }}
            >
              {t.shell.logOutAnyway}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  );
}

export { Plus };
