import { useEffect, useMemo, useRef, useState } from "react";
import { useNavigate, useRouterState } from "@tanstack/react-router";
import { useQuery } from "@tanstack/react-query";
import { toast } from "sonner";
import {
  Bot,
  ChevronRight,
  ChevronLeft,
  X,
  Sparkle,
  Compass,
  MessageCircle,
  Bug,
  Send,
  Loader2,
  ImagePlus,
  History,
  Plus,
  Trash2,
} from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { ScrollArea } from "@/components/ui/scroll-area";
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
import { cn } from "@/lib/utils";
import { useAuth } from "@/lib/auth";
import { useI18n, type Lang } from "@/lib/i18n";
import { dateLocale } from "@/lib/i18n-lang";
import { fill, useAppT, type AppDict, errorMessage } from "@/lib/i18n-app";
import { chatbotIcon } from "@/lib/chatbot-icons";
import { fetchChatbotTree, type ChatbotOption, type ChatbotTree } from "@/lib/chatbot-api";
import {
  studentApi,
  type AssistantConversationSummary,
  type AssistantSuggestionDto,
  type AssistantTurn,
} from "@/lib/student-api";

type ChatTurn = AssistantTurn & { suggestions?: AssistantSuggestionDto[] };
import type { AppRole } from "@/components/app/AppShell";
import { ASSISTANT_OPEN_EVENT } from "@/lib/assistant-events";

type Mode = "guide" | "chat" | "report";

const MODES = (t: AppDict): { id: Mode; label: string; icon: typeof Compass }[] => [
  { id: "guide", label: t.assistant.guide, icon: Compass },
  { id: "chat", label: t.assistant.chat, icon: MessageCircle },
  { id: "report", label: t.assistant.report, icon: Bug },
];

const MAX_SCREENSHOT_BYTES = 4 * 1024 * 1024;

/**
 * Shown while the tree loads and if the API is unreachable, so the assistant
 * never renders an empty panel. The editable source of truth lives in the
 * `chatbot_options` table (see the admin dashboard).
 */
const fallbackTrees = (t: AppDict, locale: Lang): Record<AppRole, ChatbotTree> => {
  const x = t.assistant.tree;
  return {
    student: {
      role: "student",
      locale,
      greeting: {
        title: x.studentTitle,
        body: x.studentBody,
      },
      options: [
        {
          id: "f-s1",
          label: x.s1,
          hint: x.s1Hint,
          icon: "Mic",
          children: [
            {
              id: "f-s1b",
              label: x.s1b,
              hint: x.s1bHint,
              icon: "FileText",
              to: "/summaries",
              children: [],
            },
            {
              id: "f-s1c",
              label: x.s1c,
              hint: x.s1cHint,
              icon: "MessagesSquare",
              to: "/whatsapp-summaries",
              children: [],
            },
          ],
        },
        {
          id: "f-s2",
          label: x.s2,
          hint: x.s2Hint,
          icon: "GraduationCap",
          children: [
            {
              id: "f-s2a",
              label: x.s2a,
              hint: x.s2aHint,
              icon: "GraduationCap",
              to: "/study",
              children: [],
            },
            {
              id: "f-s2b",
              label: x.s2b,
              hint: x.s2bHint,
              icon: "BookMarked",
              to: "/books",
              children: [],
            },
          ],
        },
        {
          id: "f-s3",
          label: x.s3,
          hint: x.s3Hint,
          icon: "Users",
          children: [
            {
              id: "f-s3a",
              label: x.s3a,
              hint: x.s3aHint,
              icon: "Users",
              to: "/mentors",
              children: [],
            },
            {
              id: "f-s3b",
              label: x.s3b,
              hint: x.s3bHint,
              icon: "CalendarClock",
              to: "/sessions",
              children: [],
            },
            {
              id: "f-s3c",
              label: x.s3c,
              hint: x.s3cHint,
              icon: "MessagesSquare",
              to: "/messages",
              children: [],
            },
          ],
        },
        {
          id: "f-s4",
          label: x.s4,
          hint: x.s4Hint,
          icon: "UserCircle",
          children: [
            { id: "f-s4a", label: x.s4a, icon: "UserCircle", to: "/profile", children: [] },
            { id: "f-s4b", label: x.s4b, icon: "CreditCard", to: "/pricing", children: [] },
            { id: "f-s4c", label: x.s4c, icon: "HelpCircle", to: "/support", children: [] },
          ],
        },
      ],
    },
    mentor: {
      role: "mentor",
      locale,
      greeting: { title: x.mentorTitle, body: x.mentorBody },
      options: [
        {
          id: "f-m1",
          label: x.m1,
          hint: x.m1Hint,
          icon: "Video",
          children: [
            { id: "f-m1a", label: x.m1a, icon: "Video", to: "/mentor/sessions", children: [] },
            {
              id: "f-m1b",
              label: x.m1b,
              hint: x.m1bHint,
              icon: "Settings",
              to: "/mentor/settings",
              children: [],
            },
          ],
        },
        {
          id: "f-m2",
          label: x.m2,
          hint: x.m2Hint,
          icon: "Users",
          children: [
            { id: "f-m2a", label: x.m2a, icon: "Users", to: "/mentor/students", children: [] },
            {
              id: "f-m2b",
              label: x.m2b,
              hint: x.m2bHint,
              icon: "MessagesSquare",
              to: "/mentor/messages",
              children: [],
            },
            { id: "f-m2c", label: x.m2c, icon: "Star", to: "/mentor/reviews", children: [] },
          ],
        },
        {
          id: "f-m3",
          label: x.m3,
          hint: x.m3Hint,
          icon: "Wallet",
          children: [
            { id: "f-m3a", label: x.m3a, icon: "Wallet", to: "/mentor/earnings", children: [] },
            { id: "f-m3b", label: x.m3b, icon: "LayoutDashboard", to: "/mentor", children: [] },
          ],
        },
        {
          id: "f-m4",
          label: x.m4,
          hint: x.m4Hint,
          icon: "UserCircle",
          children: [
            { id: "f-m4a", label: x.m4a, icon: "UserCircle", to: "/mentor/profile", children: [] },
            {
              id: "f-m4b",
              label: x.m4b,
              hint: x.m4bHint,
              icon: "MessagesSquare",
              to: "/community",
              children: [],
            },
          ],
        },
      ],
    },
    admin: {
      role: "admin",
      locale,
      greeting: { title: x.adminTitle, body: x.adminBody },
      options: [
        {
          id: "f-a1",
          label: x.a1,
          icon: "Users",
          children: [
            { id: "f-a1a", label: x.a1a, icon: "Users", to: "/admin/users", children: [] },
            { id: "f-a1b", label: x.a1b, icon: "ShieldCheck", to: "/admin/mentors", children: [] },
            { id: "f-a1c", label: x.a1c, icon: "ShieldCheck", to: "/admin/list", children: [] },
          ],
        },
        {
          id: "f-a2",
          label: x.a2,
          icon: "FileText",
          children: [
            { id: "f-a2a", label: x.a2a, icon: "FileText", to: "/admin/summaries", children: [] },
            {
              id: "f-a2b",
              label: x.a2b,
              icon: "MessagesSquare",
              to: "/admin/community",
              children: [],
            },
            {
              id: "f-a2c",
              label: x.a2c,
              icon: "MessagesSquare",
              to: "/admin/feedbacks",
              children: [],
            },
          ],
        },
        {
          id: "f-a3",
          label: x.a3,
          icon: "CreditCard",
          children: [
            { id: "f-a3a", label: x.a3a, icon: "CreditCard", to: "/admin/orders", children: [] },
            { id: "f-a3b", label: x.a3b, icon: "LayoutDashboard", to: "/admin", children: [] },
          ],
        },
      ],
    },
  };
};

const LEGACY_GENERIC_GREETINGS = ["Hi, mentor", "היי, מנטור", "مرحبًا أيها الموجّه", "مرحباً أيها المرشد"];

function personalizeGreeting(title: string, template: string, firstName: string): string {
  if (!firstName) return title.replace(/[,،]?\s*\{name\}/, "");
  if (LEGACY_GENERIC_GREETINGS.includes(title.trim())) return template.replace("{name}", firstName);
  return title.replace("{name}", firstName);
}

export function AssistantBot() {
  const auth = useAuth();
  const navigate = useNavigate();
  const { lang: locale } = useI18n();
  const { t } = useAppT();
  const pathname = useRouterState({ select: (s) => s.location.pathname });
  const [open, setOpen] = useState(false);
  // PROVIDER-MB-2: on phones the launcher fades out while the page scrolls so it never covers stats or text.
  const [scrolling, setScrolling] = useState(false);
  useEffect(() => {
    let timer: ReturnType<typeof setTimeout> | undefined;
    const onScroll = () => {
      setScrolling(true);
      if (timer) clearTimeout(timer);
      timer = setTimeout(() => setScrolling(false), 700);
    };
    window.addEventListener("scroll", onScroll, { passive: true });
    return () => {
      window.removeEventListener("scroll", onScroll);
      if (timer) clearTimeout(timer);
    };
  }, []);
  const [mode, setMode] = useState<Mode>("guide");
  const [path, setPath] = useState<ChatbotOption[]>([]);

  const role: AppRole = (auth.user?.role as AppRole) ?? "student";

  const { data } = useQuery({
    queryKey: ["chatbot", "tree", role, locale],
    queryFn: () => fetchChatbotTree(locale),
    enabled: auth.isAuthenticated,
    staleTime: 5 * 60 * 1000,
  });

  const fallback = useMemo(() => {
    const trees = fallbackTrees(t, locale);
    return trees[role] ?? trees.student;
  }, [t, locale, role]);
  const tree = data?.options.length ? data : fallback;

  const current = path.length ? (path[path.length - 1].children ?? []) : tree.options;

  // Reset the guided path whenever the role changes or the panel closes.
  useEffect(() => {
    setPath([]);
  }, [role, open]);
  useEffect(() => {
    if (!open) setMode("guide");
  }, [open]);

  // The sidebar's "Report a problem" (and anything else) can open a specific tab.
  useEffect(() => {
    const onOpen = (event: Event) => {
      const wanted = (event as CustomEvent<{ mode?: Mode }>).detail?.mode ?? "guide";
      setOpen(true);
      // Runs after the close-reset effect so the requested tab wins.
      window.setTimeout(() => setMode(wanted), 0);
    };
    window.addEventListener(ASSISTANT_OPEN_EVENT, onOpen);
    return () => window.removeEventListener(ASSISTANT_OPEN_EVENT, onOpen);
  }, []);

  // Client feedback AS-1: greet the actual person by first name. The stored (admin-editable) greeting may still
  // hold the old generic "Hi, mentor": that legacy text, or a "{name}" placeholder, is replaced by the user's name.
  const firstName = (auth.user?.name ?? "").trim().split(/\s+/)[0] || "";
  const header = useMemo(
    () => ({
      title: personalizeGreeting(tree.greeting.title || fallback.greeting.title || "", fallback.greeting.title || "", firstName),
      body: tree.greeting.body || fallback.greeting.body,
    }),
    [tree, fallback, firstName],
  );

  if (!auth.isAuthenticated || !auth.user) return null;

  function choose(option: ChatbotOption) {
    if (option.children?.length) {
      setPath((p) => [...p, option]);
      return;
    }
    if (option.to) {
      setOpen(false);
      navigate({ to: option.to });
    }
  }

  return (
    <>
      {/* Launcher */}
      <button
        type="button"
        aria-label={open ? t.assistant.closeAssistant : t.assistant.openAssistant}
        onClick={() => setOpen((v) => !v)}
        className={cn(
          "fixed bottom-20 end-3 z-[60] grid h-12 w-12 place-items-center rounded-2xl sm:h-14 sm:w-14",
          "bg-gradient-brand text-primary-foreground shadow-glow transition-transform",
          "hover:scale-105 active:scale-95 lg:bottom-6 lg:end-6",
          scrolling && !open && "pointer-events-none opacity-0 lg:pointer-events-auto lg:opacity-100",
        )}
      >
        {open ? <X className="h-6 w-6" /> : <Bot className="h-6 w-6" />}
      </button>

      {open && (
        <div
          role="dialog"
          aria-label={t.assistant.dialogLabel}
          className={cn(
            "fixed bottom-36 end-4 z-[60] flex w-[calc(100vw-2rem)] max-w-sm flex-col overflow-hidden",
            "rounded-3xl border border-border bg-background shadow-glow lg:bottom-24 lg:end-6",
          )}
        >
          <div className="bg-gradient-brand px-4 py-4 text-primary-foreground">
            <div className="flex items-start gap-3">
              <span className="grid h-10 w-10 shrink-0 place-items-center rounded-2xl bg-primary-foreground/15">
                <Bot className="h-5 w-5" />
              </span>
              <div className="min-w-0">
                <p className="font-display text-sm font-bold">{header.title}</p>
                <p className="mt-0.5 text-xs opacity-90">{header.body}</p>
              </div>
            </div>
          </div>

          <div
            role="tablist"
            aria-label={t.assistant.modeLabel}
            className="flex gap-1 border-b border-border p-2"
          >
            {MODES(t).map((item) => (
              <button
                key={item.id}
                type="button"
                role="tab"
                aria-selected={mode === item.id}
                onClick={() => setMode(item.id)}
                className={cn(
                  "flex flex-1 items-center justify-center gap-1.5 rounded-xl px-2 py-1.5 text-xs font-semibold transition-colors",
                  mode === item.id
                    ? "bg-secondary text-primary"
                    : "text-muted-foreground hover:bg-secondary/60",
                )}
              >
                <item.icon className="h-3.5 w-3.5" />
                <span className="truncate">{item.label}</span>
              </button>
            ))}
          </div>

          {mode === "guide" && (
            <>
              {path.length > 0 && (
                <div className="flex items-center gap-2 border-b border-border px-3 py-2">
                  <Button
                    variant="ghost"
                    size="sm"
                    className="h-8 gap-1 px-2"
                    onClick={() => setPath((p) => p.slice(0, -1))}
                  >
                    <ChevronLeft className="h-4 w-4 rtl:rotate-180" /> {t.assistant.back}
                  </Button>
                  <span className="truncate text-xs font-semibold text-muted-foreground">
                    {path.map((p) => p.label).join(" · ")}
                  </span>
                </div>
              )}

              <ScrollArea className="max-h-[46vh]">
                <ul className="flex flex-col gap-1 p-3">
                  {current.map((option) => {
                    const Icon = chatbotIcon(option.icon);
                    return (
                      <li key={option.id}>
                        <button
                          type="button"
                          onClick={() => choose(option)}
                          className="flex w-full items-center gap-3 rounded-2xl border border-transparent px-3 py-2.5 text-start transition-colors hover:border-border hover:bg-secondary"
                        >
                          <span className="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-secondary text-primary">
                            <Icon className="h-[18px] w-[18px]" />
                          </span>
                          <span className="min-w-0 flex-1">
                            <span className="block truncate text-sm font-semibold">
                              {option.label}
                            </span>
                            {option.hint && (
                              <span className="block truncate text-xs text-muted-foreground">
                                {option.hint}
                              </span>
                            )}
                          </span>
                          <ChevronRight className="h-4 w-4 shrink-0 text-muted-foreground rtl:rotate-180" />
                        </button>
                      </li>
                    );
                  })}
                </ul>
              </ScrollArea>
            </>
          )}

          {mode === "chat" && <AssistantChat page={pathname} />}
          {mode === "report" && (
            <ProblemReportForm page={pathname} onDone={() => setMode("guide")} />
          )}

          <div className="flex items-center gap-2 border-t border-border px-4 py-2.5 text-[11px] text-muted-foreground">
            <Sparkle className="h-3.5 w-3.5 text-primary" />
            <span className="truncate">
              {mode === "guide"
                ? fill(t.assistant.footerGuide, {
                    role:
                      role === "admin"
                        ? t.assistant.roleAdmin
                        : role === "mentor"
                          ? t.assistant.roleMentor
                          : t.assistant.roleStudent,
                    name: auth.user.name,
                  })
                : mode === "chat"
                  ? t.assistant.footerChat
                  : t.assistant.footerReport}
            </span>
          </div>
        </div>
      )}
    </>
  );
}

/**
 * Very small, safe renderer for the assistant's answers: paragraphs, "-" / "*"
 * / "1." lists and **bold**, built as React nodes so no HTML is ever injected.
 * Anything richer is deliberately not supported — the prompt asks the model
 * to keep to plain prose and simple bullets.
 */
function renderAnswer(text: string) {
  const inline = (line: string) =>
    line
      .split(/(\*\*[^*]+\*\*)/g)
      .map((part, i) =>
        part.startsWith("**") && part.endsWith("**") ? (
          <strong key={i}>{part.slice(2, -2)}</strong>
        ) : (
          <span key={i}>{part}</span>
        ),
      );

  const blocks = text.replace(/\r\n/g, "\n").split(/\n{2,}/);

  return blocks.map((block, blockIndex) => {
    const lines = block.split("\n").filter((line) => line.trim() !== "");
    if (lines.length === 0) return null;

    const bullet = lines.every((line) => /^\s*([-*•]|\d+[.)])\s+/.test(line));
    if (bullet) {
      const ordered = /^\s*\d+[.)]\s+/.test(lines[0]);
      const items = lines.map((line, i) => (
        <li key={i}>{inline(line.replace(/^\s*([-*•]|\d+[.)])\s+/, ""))}</li>
      ));
      return ordered ? (
        <ol key={blockIndex} className="ms-5 list-decimal space-y-1">
          {items}
        </ol>
      ) : (
        <ul key={blockIndex} className="ms-5 list-disc space-y-1">
          {items}
        </ul>
      );
    }

    return (
      <p key={blockIndex}>
        {lines.map((line, i) => (
          <span key={i}>
            {i > 0 && <br />}
            {inline(line)}
          </span>
        ))}
      </p>
    );
  });
}

const CONVERSATION_KEY = "talimi.assistant.conversation";
const MAX_INPUT_HEIGHT = 160;

function readStoredConversation(): number | null {
  try {
    const raw = window.localStorage.getItem(CONVERSATION_KEY);
    return raw ? Number(raw) || null : null;
  } catch {
    return null;
  }
}

function storeConversation(id: number | null) {
  try {
    if (id) window.localStorage.setItem(CONVERSATION_KEY, String(id));
    else window.localStorage.removeItem(CONVERSATION_KEY);
  } catch {
    // Private mode: the chat still works, it just will not resume next time.
  }
}

function AssistantChat({ page }: { page: string }) {
  const { t } = useAppT();
  const { lang } = useI18n();
  const navigate = useNavigate();
  const [view, setView] = useState<"chat" | "history">("chat");
  const [conversationId, setConversationId] = useState<number | null>(null);
  const [turns, setTurns] = useState<ChatTurn[]>([]);
  const [draft, setDraft] = useState("");
  const [sending, setSending] = useState(false);
  const [loadingChat, setLoadingChat] = useState(false);
  const [history, setHistory] = useState<AssistantConversationSummary[] | null>(null);
  const [historyError, setHistoryError] = useState("");
  const [pendingDelete, setPendingDelete] = useState<AssistantConversationSummary | null>(null);
  const [deleting, setDeleting] = useState(false);
  const endRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLTextAreaElement>(null);

  useEffect(() => {
    endRef.current?.scrollIntoView({ block: "end" });
  }, [turns, sending, view]);

  // Pick the last chat back up when the panel is reopened.
  useEffect(() => {
    const stored = readStoredConversation();
    if (stored) void openConversation(stored);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // The box grows with the text instead of scrolling a single line sideways.
  useEffect(() => {
    const el = inputRef.current;
    if (!el) return;
    el.style.height = "auto";
    el.style.height = `${Math.min(el.scrollHeight, MAX_INPUT_HEIGHT)}px`;
  }, [draft]);

  async function openConversation(id: number) {
    setLoadingChat(true);
    try {
      const conversation = await studentApi.assistantConversation(id);
      setConversationId(conversation.id);
      setTurns(conversation.messages);
      storeConversation(conversation.id);
      setView("chat");
    } catch {
      // Deleted elsewhere or expired: start clean rather than showing an error bubble.
      startNewChat();
    } finally {
      setLoadingChat(false);
    }
  }

  function startNewChat() {
    setConversationId(null);
    setTurns([]);
    storeConversation(null);
    setView("chat");
  }

  async function loadHistory() {
    setView("history");
    setHistoryError("");
    try {
      setHistory(await studentApi.assistantConversations());
    } catch (cause) {
      setHistory([]);
      setHistoryError(errorMessage(cause, t.assistant.historyLoadFailed));
    }
  }

  async function send() {
    const message = draft.trim();
    if (!message || sending) return;
    setTurns((prev) => [...prev, { role: "user", text: message }]);
    setDraft("");
    setSending(true);
    try {
      const result = await studentApi.assistantChat({
        message,
        conversation_id: conversationId,
        locale: lang,
        page,
      });
      setConversationId(result.conversation_id);
      storeConversation(result.conversation_id);
      setTurns((prev) => [
        ...prev,
        {
          role: "assistant",
          text: result.answer,
          suggestions: result.suggestions,
        },
      ]);
    } catch (cause) {
      setTurns((prev) => [
        ...prev,
        { role: "assistant", text: errorMessage(cause, t.assistant.chatError) },
      ]);
    } finally {
      setSending(false);
    }
  }

  async function confirmDelete() {
    if (!pendingDelete) return;
    setDeleting(true);
    try {
      await studentApi.deleteAssistantConversation(pendingDelete.id);
      setHistory((prev) => (prev ?? []).filter((c) => c.id !== pendingDelete.id));
      if (pendingDelete.id === conversationId) {
        setConversationId(null);
        setTurns([]);
        storeConversation(null);
      }
      toast.success(t.assistant.chatDeleted);
      setPendingDelete(null);
    } catch (cause) {
      toast.error(errorMessage(cause, t.assistant.chatDeleteFailed));
    } finally {
      setDeleting(false);
    }
  }

  const relative = (iso: string | null) =>
    iso
      ? new Date(iso).toLocaleString(dateLocale(), { dateStyle: "medium", timeStyle: "short" })
      : "";

  return (
    <div className="flex flex-col">
      <div className="flex items-center justify-between gap-2 border-b border-border px-3 py-1.5">
        {view === "chat" ? (
          <>
            <Button
              variant="ghost"
              size="sm"
              className="h-8 gap-1.5 px-2"
              onClick={() => void loadHistory()}
            >
              <History className="h-4 w-4" /> {t.assistant.history}
            </Button>
            <Button
              variant="ghost"
              size="sm"
              className="h-8 gap-1.5 px-2"
              onClick={startNewChat}
              disabled={turns.length === 0}
            >
              <Plus className="h-4 w-4" /> {t.assistant.newChat}
            </Button>
          </>
        ) : (
          <Button
            variant="ghost"
            size="sm"
            className="h-8 gap-1.5 px-2"
            onClick={() => setView("chat")}
          >
            <ChevronLeft className="h-4 w-4 rtl:rotate-180" /> {t.assistant.backToChat}
          </Button>
        )}
      </div>

      {view === "history" ? (
        <div className="max-h-[40vh] min-h-40 overflow-y-auto p-2">
          {historyError && <p className="px-2 py-3 text-sm text-destructive">{historyError}</p>}
          {history === null && !historyError && (
            <p className="flex items-center gap-2 px-2 py-3 text-sm text-muted-foreground">
              <Loader2 className="h-4 w-4 animate-spin" /> {t.assistant.thinking}
            </p>
          )}
          {history !== null && history.length === 0 && !historyError && (
            <p className="px-2 py-3 text-sm text-muted-foreground">{t.assistant.noHistory}</p>
          )}
          <ul className="flex flex-col gap-1">
            {(history ?? []).map((conversation) => (
              <li key={conversation.id} className="flex items-center gap-1">
                <button
                  type="button"
                  onClick={() => void openConversation(conversation.id)}
                  className={cn(
                    "min-w-0 flex-1 rounded-xl px-3 py-2 text-start transition-colors hover:bg-secondary",
                    conversation.id === conversationId && "bg-secondary",
                  )}
                >
                  <span dir="auto" className="block truncate text-sm font-semibold">
                    {conversation.title || t.assistant.untitledChat}
                  </span>
                  <span className="block text-xs text-muted-foreground">
                    {fill(t.assistant.messageCount, { count: conversation.message_count })} ·{" "}
                    {relative(conversation.updated_at)}
                  </span>
                </button>
                <Button
                  variant="ghost"
                  size="icon"
                  className="h-8 w-8 shrink-0 text-muted-foreground hover:text-destructive"
                  aria-label={t.assistant.deleteChat}
                  title={t.assistant.deleteChat}
                  onClick={() => setPendingDelete(conversation)}
                >
                  <Trash2 className="h-4 w-4" />
                </Button>
              </li>
            ))}
          </ul>
        </div>
      ) : (
        <>
          <div className="max-h-[40vh] min-h-40 overflow-y-auto px-3 py-3">
            {loadingChat && turns.length === 0 && (
              <p className="flex items-center gap-2 text-sm text-muted-foreground">
                <Loader2 className="h-4 w-4 animate-spin" /> {t.assistant.thinking}
              </p>
            )}
            {!loadingChat && turns.length === 0 && (
              <p
                dir="auto"
                className="rounded-2xl bg-secondary px-3 py-2 text-start text-sm text-foreground"
              >
                {t.assistant.chatIntro}
              </p>
            )}
            <ul className="flex flex-col gap-2">
              {turns.map((turn, index) => (
                <li
                  key={index}
                  className={cn("flex", turn.role === "user" ? "justify-end" : "justify-start")}
                >
                  {/* dir="auto" lets each bubble follow its own script, so a Hebrew
                      answer reads right-to-left even when the app is in English. */}
                  <div
                    dir="auto"
                    className={cn(
                      "max-w-[85%] space-y-2 rounded-2xl px-3 py-2 text-start text-sm leading-relaxed [overflow-wrap:anywhere]",
                      turn.role === "user"
                        ? "whitespace-pre-wrap bg-gradient-brand text-primary-foreground"
                        : "bg-secondary text-foreground",
                    )}
                  >
                    {turn.role === "user" ? turn.text : renderAnswer(turn.text)}
                    {turn.role === "assistant" &&
                      turn.suggestions?.map((suggestion, sIndex) =>
                        suggestion.href ? (
                          <div key={sIndex} className="pt-1">
                            <button
                              type="button"
                              className="inline-flex text-xs font-semibold text-primary underline-offset-2 hover:underline"
                              onClick={() => {
                                const [path, qs] = suggestion.href!.split("?");
                                const profile = /^\/mentors\/([^/?]+)$/.exec(path ?? "");
                                if (profile) {
                                  void navigate({
                                    to: "/mentors/$id" as never,
                                    params: { id: decodeURIComponent(profile[1]) } as never,
                                  });
                                  return;
                                }
                                void navigate({
                                  to: (path || "/mentors") as never,
                                  search: Object.fromEntries(
                                    new URLSearchParams(qs ?? ""),
                                  ) as never,
                                });
                              }}
                            >
                              {suggestion.book_href
                                ? t.planner.viewProviderToBook
                                : suggestion.label || t.planner.browseProviders}
                            </button>
                            {suggestion.note ? (
                              <p className="mt-1 text-[11px] text-muted-foreground">
                                {t.planner.suggestionNote}
                              </p>
                            ) : null}
                          </div>
                        ) : null,
                      )}
                  </div>
                </li>
              ))}
              {sending && (
                <li className="flex justify-start">
                  <span className="flex items-center gap-2 rounded-2xl bg-secondary px-3 py-2 text-sm text-muted-foreground">
                    <Loader2 className="h-3.5 w-3.5 animate-spin" /> {t.assistant.thinking}
                  </span>
                </li>
              )}
            </ul>
            <div ref={endRef} />
          </div>
          <form
            className="border-t border-border p-2"
            onSubmit={(event) => {
              event.preventDefault();
              void send();
            }}
          >
            <div className="flex items-end gap-2">
              <Textarea
                ref={inputRef}
                dir="auto"
                rows={1}
                value={draft}
                onChange={(event) => setDraft(event.target.value)}
                onKeyDown={(event) => {
                  // Enter sends; Shift+Enter keeps writing on a new line.
                  if (event.key === "Enter" && !event.shiftKey && !event.nativeEvent.isComposing) {
                    event.preventDefault();
                    void send();
                  }
                }}
                placeholder={t.assistant.chatPlaceholder}
                aria-label={t.assistant.chatAria}
                maxLength={4000}
                className="min-h-10 resize-none overflow-y-auto py-2 text-start text-sm leading-relaxed"
              />
              <Button
                type="submit"
                size="icon"
                className="shrink-0"
                aria-label={t.assistant.send}
                disabled={!draft.trim() || sending}
              >
                {sending ? (
                  <Loader2 className="h-4 w-4 animate-spin" />
                ) : (
                  <Send className="h-4 w-4 rtl:-scale-x-100" />
                )}
              </Button>
            </div>
            <p className="mt-1 px-1 text-[11px] text-muted-foreground">{t.assistant.inputHint}</p>
          </form>
        </>
      )}

      <AlertDialog
        open={pendingDelete !== null}
        onOpenChange={(open) => {
          if (!open && !deleting) setPendingDelete(null);
        }}
      >
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t.assistant.deleteChatTitle}</AlertDialogTitle>
            <AlertDialogDescription dir="auto" className="text-start">
              {fill(t.assistant.deleteChatBody, {
                title: pendingDelete?.title || t.assistant.untitledChat,
              })}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={deleting}>{t.assistant.keepChat}</AlertDialogCancel>
            <AlertDialogAction
              disabled={deleting}
              onClick={(event) => {
                event.preventDefault();
                void confirmDelete();
              }}
            >
              {deleting ? <Loader2 className="h-4 w-4 animate-spin" /> : null}{" "}
              {t.assistant.deleteChatConfirm}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  );
}

function ProblemReportForm({ page, onDone }: { page: string; onDone: () => void }) {
  const { t, lang } = useAppT();
  const fileRef = useRef<HTMLInputElement>(null);
  // PROVIDER-AS-2: the browser's own "Choose File / No file chosen" is English whatever the app language is.
  const fileText = (
    {
      en: { choose: "Choose file", none: "No file chosen" },
      ar: { choose: "اختيار ملف", none: "لم يتم اختيار ملف" },
      he: { choose: "בחירת קובץ", none: "לא נבחר קובץ" },
    } as const
  )[lang as "en" | "ar" | "he"];
  const [description, setDescription] = useState("");
  const [where, setWhere] = useState(page);
  const [screenshot, setScreenshot] = useState<File | null>(null);
  const [sending, setSending] = useState(false);

  useEffect(() => {
    setWhere(page);
  }, [page]);

  const ready = description.trim().length >= 10;

  function pickScreenshot(file: File | null) {
    if (file && file.size > MAX_SCREENSHOT_BYTES) {
      toast.error(t.assistant.screenshotTooBig);
      return;
    }
    setScreenshot(file);
  }

  async function submit() {
    if (!ready || sending) return;
    setSending(true);
    try {
      const body = new FormData();
      body.set("description", description.trim());
      body.set("page", where.trim());
      if (screenshot) body.set("screenshot", screenshot);
      const result = await studentApi.reportProblem(body);
      toast.success(result.message || t.assistant.reportSent);
      setDescription("");
      setScreenshot(null);
      onDone();
    } catch (cause) {
      toast.error(errorMessage(cause, t.assistant.reportFailed));
    } finally {
      setSending(false);
    }
  }

  return (
    <form
      className="flex flex-col gap-3 p-3"
      onSubmit={(event) => {
        event.preventDefault();
        void submit();
      }}
    >
      <div className="space-y-1.5">
        <Label htmlFor="report-description">{t.assistant.whatWentWrong}</Label>
        <Textarea
          id="report-description"
          rows={4}
          maxLength={4000}
          value={description}
          onChange={(event) => setDescription(event.target.value)}
          placeholder={t.assistant.describePlaceholder}
        />
        {description.length > 0 && !ready && (
          <p className="text-xs text-muted-foreground">{t.assistant.moreWords}</p>
        )}
      </div>
      <div className="space-y-1.5">
        <Label htmlFor="report-page">{t.assistant.page}</Label>
        <Input
          id="report-page"
          value={where}
          dir="ltr"
          className="text-start"
          onChange={(event) => setWhere(event.target.value)}
          maxLength={500}
        />
      </div>
      <div className="space-y-1.5">
        <Label htmlFor="report-screenshot" className="flex items-center gap-1.5">
          <ImagePlus className="h-4 w-4" /> {t.assistant.screenshot}
        </Label>
        <input
          ref={fileRef}
          id="report-screenshot"
          type="file"
          accept="image/png,image/jpeg,image/webp"
          className="sr-only"
          tabIndex={-1}
          onChange={(event) => pickScreenshot(event.target.files?.[0] ?? null)}
        />
        <div className="flex items-center gap-2">
          <Button type="button" variant="outline" size="sm" onClick={() => fileRef.current?.click()}>
            {fileText.choose}
          </Button>
          <span dir="auto" className="min-w-0 truncate text-xs text-muted-foreground">
            {screenshot ? screenshot.name : fileText.none}
          </span>
        </div>
      </div>
      <Button type="submit" disabled={!ready || sending} className="gap-1.5">
        {sending ? <Loader2 className="h-4 w-4 animate-spin" /> : <Bug className="h-4 w-4" />}{" "}
        {t.assistant.sendReport}
      </Button>
    </form>
  );
}
