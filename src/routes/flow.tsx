import { createFileRoute, Link } from "@tanstack/react-router";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { PageHeader } from "@/components/marketing/PageHeader";
import {
  Home,
  Sparkles,
  ListChecks,
  Tag,
  Info,
  Newspaper,
  HelpCircle,
  Mail,
  LifeBuoy,
  LogIn,
  UserPlus,
  LayoutDashboard,
  Mic,
  FileText,
  GraduationCap,
  Users,
  CalendarDays,
  MessagesSquare,
  BookMarked,
  UserCircle,
  PenSquare,
  MessageSquare,
  IdCard,
  Presentation,
  ShieldCheck,
  ArrowRight,
  Video,
  Star,
  Wallet,
  Settings,
  DollarSign,
  Flag,
  CreditCard,
  Layers,
  CalendarCheck,
  HardDrive,
  MessageSquareHeart,
  KeyRound,
  Inbox,
  ClipboardCheck,
  UsersRound,
  Shield,
  Building2,
  type LucideIcon,
} from "lucide-react";

export const Route = createFileRoute("/flow")({
  head: () => ({
    meta: [
      { title: "Sitemap & User Flow — Talimi" },
      {
        name: "description",
        content:
          "A visual flow of the Talimi platform: every page for visitors, students, mentors and admins. Click any item to open it.",
      },
      { property: "og:title", content: "Sitemap & User Flow — Talimi" },
      {
        property: "og:description",
        content: "Visual sitemap and clickable user flow for the Talimi AI learning platform.",
      },
      { name: "robots", content: "noindex" },
    ],
  }),
  component: FlowPage,
});

/* ---- Flow model --------------------------------------------------------- */

interface FlowItem {
  label: string;
  to: string;
  icon: LucideIcon;
  desc: string;
  params?: Record<string, string>;
}

interface FlowColumn {
  id: string;
  title: string;
  accent: string; // token-based accent class for the header bar
  items: FlowItem[];
}

const columns: FlowColumn[] = [
  {
    id: "public",
    title: "Public Site",
    accent: "bg-primary text-primary-foreground",
    items: [
      { label: "Home", to: "/", icon: Home, desc: "Landing & overview" },
      { label: "Features", to: "/features", icon: Sparkles, desc: "What Talimi does" },
      { label: "How it works", to: "/how-it-works", icon: ListChecks, desc: "Step-by-step" },
      { label: "Pricing", to: "/pricing", icon: Tag, desc: "Plans & subscription" },
      { label: "About", to: "/about", icon: Info, desc: "Our mission" },
      { label: "Blog", to: "/blog", icon: Newspaper, desc: "Articles & news" },
      { label: "FAQ", to: "/faq", icon: HelpCircle, desc: "Common questions" },
      { label: "Contact", to: "/contact", icon: Mail, desc: "Get in touch" },
      { label: "Help Center", to: "/support", icon: LifeBuoy, desc: "Support & guides" },
    ],
  },
  {
    id: "auth",
    title: "Sign in / up",
    accent: "bg-accent text-accent-foreground",
    items: [
      { label: "Log in", to: "/login", icon: LogIn, desc: "Existing users" },
      { label: "Sign up", to: "/signup", icon: UserPlus, desc: "Create an account" },
      {
        label: "Forgot password",
        to: "/forgot-password",
        icon: KeyRound,
        desc: "Reset your password",
      },
    ],
  },
  {
    id: "app",
    title: "Student App",
    accent: "bg-primary text-primary-foreground",
    items: [
      { label: "Dashboard", to: "/dashboard", icon: LayoutDashboard, desc: "Home base" },
      { label: "Record / Upload", to: "/record", icon: Mic, desc: "Capture lectures" },
      { label: "Summaries", to: "/summaries", icon: FileText, desc: "AI summaries" },
      {
        label: "WhatsApp Summaries",
        to: "/whatsapp-summaries",
        icon: MessagesSquare,
        desc: "From study groups",
      },
      { label: "My Books", to: "/books", icon: BookMarked, desc: "Reference books" },
      { label: "Study Tools", to: "/study", icon: GraduationCap, desc: "Quizzes & more" },
      { label: "Flashcards", to: "/study", icon: Layers, desc: "Add & study cards" },
      { label: "Quizzes", to: "/study", icon: ListChecks, desc: "Create from summaries" },
      { label: "Community", to: "/community", icon: Users, desc: "Feed & forum" },
      { label: "Mentors", to: "/mentors", icon: Users, desc: "Find & book" },
      {
        label: "Booking",
        to: "/booking",
        icon: CalendarCheck,
        desc: "Book sessions with advanced students",
      },
      { label: "Calendar", to: "/calendar", icon: CalendarDays, desc: "Upcoming sessions" },
      { label: "My Sessions", to: "/sessions", icon: Video, desc: "Upcoming & past sessions" },
      { label: "Messages", to: "/messages", icon: MessagesSquare, desc: "Chat with mentors" },
      {
        label: "Feedback / Review",
        to: "/feedback",
        icon: MessageSquareHeart,
        desc: "Rate a past session",
      },
      { label: "Google Drive", to: "/drive", icon: HardDrive, desc: "Connected files & docs" },
      { label: "Profile", to: "/profile", icon: UserCircle, desc: "Account & level" },
      { label: "Edit Profile", to: "/profile/edit", icon: PenSquare, desc: "Details & language" },
      {
        label: "Account Settings",
        to: "/profile/settings",
        icon: Settings,
        desc: "Password & notifications",
      },
    ],
  },
  {
    id: "detail",
    title: "Detail Views",
    accent: "bg-muted text-foreground",
    items: [
      {
        label: "Summary + Editor",
        to: "/summaries/$id",
        params: { id: "1" },
        icon: PenSquare,
        desc: "Open & edit a summary",
      },
      {
        label: "Mentor Profile",
        to: "/mentors/$id",
        params: { id: "sarah-chen" },
        icon: IdCard,
        desc: "Bio, pricing, booking",
      },
      {
        label: "Community Group",
        to: "/communities/$id",
        params: { id: "cs-fundamentals" },
        icon: UsersRound,
        desc: "Group feed & members",
      },
      {
        label: "Session Review",
        to: "/review/$id",
        params: { id: "s-1" },
        icon: ClipboardCheck,
        desc: "Post-session rating",
      },
      { label: "Chat Thread", to: "/messages", icon: MessageSquare, desc: "Student ↔ mentor" },
      { label: "Subscription", to: "/pricing", icon: CreditCard, desc: "Plan & billing" },
    ],
  },
  {
    id: "mentor",
    title: "Mentor App",
    accent: "bg-foreground text-background",
    items: [
      { label: "Mentor Dashboard", to: "/mentor", icon: Presentation, desc: "Overview & requests" },
      { label: "Sessions", to: "/mentor/sessions", icon: Video, desc: "Chats & Zoom calls" },
      { label: "Students", to: "/mentor/students", icon: Users, desc: "Assigned students" },
      { label: "Reviews", to: "/mentor/reviews", icon: Star, desc: "Approve student reviews" },
      { label: "Messages / Inbox", to: "/mentor/messages", icon: Inbox, desc: "Mentor inbox" },
      { label: "Earnings", to: "/mentor/earnings", icon: Wallet, desc: "Payouts & history" },
      {
        label: "Public Profile",
        to: "/mentor/profile",
        icon: UserCircle,
        desc: "How students see you",
      },
      { label: "Settings", to: "/mentor/settings", icon: Settings, desc: "Profile & pricing" },
    ],
  },
  {
    id: "admin",
    title: "Admin App",
    accent: "bg-foreground text-background",
    items: [
      { label: "Admin Dashboard", to: "/admin", icon: ShieldCheck, desc: "Platform control" },
      { label: "Users", to: "/admin/users", icon: Users, desc: "Manage students" },
      { label: "Mentors", to: "/admin/mentors", icon: GraduationCap, desc: "Manage mentors" },
      { label: "Admins", to: "/admin/list", icon: Shield, desc: "Manage admins" },
      { label: "Orders", to: "/admin/orders", icon: DollarSign, desc: "Purchase history" },
      { label: "Summaries", to: "/admin/summaries", icon: FileText, desc: "Review summaries" },
      {
        label: "Summary Detail",
        to: "/admin/summaries/$id",
        params: { id: "s-1" },
        icon: FileText,
        desc: "Moderate a summary",
      },
      { label: "Reviews", to: "/admin/reviews", icon: Star, desc: "Moderate mentor reviews" },
      {
        label: "Feedbacks",
        to: "/admin/feedbacks",
        icon: MessageSquareHeart,
        desc: "Session feedback",
      },
      {
        label: "Colleges",
        to: "/admin/colleges",
        icon: Building2,
        desc: "Universities & their majors",
      },
      { label: "Majors", to: "/admin/majors", icon: FileText, desc: "Fields of study" },
      { label: "Blog", to: "/admin/blog", icon: PenSquare, desc: "Manage articles" },
      { label: "Community", to: "/admin/community", icon: Flag, desc: "Moderate forum & reports" },
    ],
  },
];

/* ---- Page --------------------------------------------------------------- */

function FlowPage() {
  return (
    <MarketingShell>
      <PageHeader
        eyebrow="Product map"
        title="Sitemap & User Flow"
        subtitle="Every page across Talimi — from the public site, through sign in, into the student workspace and the mentor & admin dashboards. Click any card to open it."
      />

      <section className="mx-auto max-w-7xl px-4 py-12 sm:px-6 lg:px-8">
        {/* Entry point */}
        <div className="mb-8 flex justify-center">
          <div className="rounded-2xl border border-accent/40 bg-accent/10 px-6 py-4 text-center">
            <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
              Entry point
            </p>
            <p className="mt-1 font-display text-lg font-bold">Visitor</p>
          </div>
        </div>

        <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
          {columns.map((col, i) => (
            <div key={col.id} className="relative">
              {/* connector arrow between columns (desktop) */}
              {i > 0 && (
                <div className="absolute -left-3.5 top-3 hidden -translate-y-1/2 text-muted-foreground xl:block">
                  <ArrowRight className="h-5 w-5" />
                </div>
              )}
              <div
                className={`mb-3 rounded-xl px-4 py-2.5 text-center font-display text-sm font-bold ${col.accent}`}
              >
                {col.title}
              </div>
              <div className="space-y-3">
                {col.items.map((item, k) => (
                  <FlowCard key={item.label} item={item} index={k + 1} />
                ))}
              </div>
            </div>
          ))}
        </div>

        <p className="mt-10 text-center text-sm text-muted-foreground">
          This map reflects the live platform. Selecting any card navigates straight to that page.
        </p>
      </section>
    </MarketingShell>
  );
}

function FlowCard({ item, index }: { item: FlowItem; index: number }) {
  const Icon = item.icon;
  return (
    <Link
      to={item.to}
      params={item.params}
      className="group flex items-start gap-3 rounded-xl border border-border bg-card p-3 shadow-sm transition-all hover:-translate-y-0.5 hover:border-primary/50 hover:shadow-card"
    >
      <span className="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-primary/10 text-xs font-bold text-primary">
        {index}
      </span>
      <span className="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-muted text-foreground transition-colors group-hover:bg-primary group-hover:text-primary-foreground">
        <Icon className="h-4.5 w-4.5" />
      </span>
      <div className="min-w-0">
        <p className="flex items-center gap-1 font-semibold leading-tight">
          {item.label}
          <ArrowRight className="h-3.5 w-3.5 opacity-0 transition-opacity group-hover:opacity-60" />
        </p>
        <p className="mt-0.5 text-xs text-muted-foreground">{item.desc}</p>
      </div>
    </Link>
  );
}
