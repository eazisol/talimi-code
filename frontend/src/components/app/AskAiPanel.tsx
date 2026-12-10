/**
 * AskAiPanel — persistent contextual chat panel (CM-B3-01..13).
 *
 * Layout:
 *   Desktop: fixed right rail (w-96) on top of sidebar content, z-50.
 *   Mobile:  full-screen slide-up panel (bottom sheet).
 *
 * Features:
 *  - ChatGPT-style user / AI message bubbles
 *  - History loaded from server on mount; persists across interactions
 *  - Follow-up questions send thread_id so the AI has prior context
 *  - Rewrite mode: user selects a passage → panel shows preview → Apply patches editor
 *  - Graph mode:  AI suggests a chart → user previews → Insert adds SVG to editor
 *  - Debounce / no-duplicate-fire guard (send disabled while in-flight)
 *  - Retry button on failure, loading state, error messages
 *  - Respects the existing AiUsageGuard (daily limit → dailyLimit i18n message)
 */

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  Bot,
  X,
  Send,
  RefreshCw,
  Sparkles,
  Wand2,
  BarChart3,
  ChevronDown,
  CheckCircle2,
  XCircle,
} from "lucide-react";
import { Button } from "@/components/ui/button";
import { Textarea } from "@/components/ui/textarea";
import { Badge } from "@/components/ui/badge";
import { cn } from "@/lib/utils";
import {
  studentApi,
  type AiHistoryEntryDto,
  type RewriteProposal,
  type GraphProposal,
} from "@/lib/student-api";
export type { GraphProposal, RewriteProposal } from "@/lib/student-api";
import { ApiError } from "@/lib/api";
import { useAppT, tx } from "@/lib/i18n-app";
import { dateLocale } from "@/lib/i18n-lang";

// ---------------------------------------------------------------------------
// Types
// ---------------------------------------------------------------------------

type MsgRole = "user" | "assistant";
type MsgAction = "ask" | "rewrite" | "graph";

export interface ChatMessage {
  /** undefined while the message is locally pending (not yet saved server-side) */
  id?: number;
  role: MsgRole;
  text: string;
  action: MsgAction;
  proposal?: RewriteProposal | GraphProposal | null;
  threadId?: number | null;
  selection?: string | null;
  createdAt?: string | null;
}

export interface AskAiPanelProps {
  /** Numeric id of the summary the panel is scoped to. */
  summaryId: string | number;
  /** Whether the panel is visible. */
  open: boolean;
  /** Close the panel. */
  onClose: () => void;
  /**
   * Called when the user applies a rewrite proposal.
   * The host (summaries.$id.tsx) is responsible for patching the editor.
   */
  onApplyRewrite?: (original: string, proposed: string) => void;
  /**
   * Called when the user inserts a graph.
   * host should render a simple chart HTML string into the editor.
   */
  onApplyGraph?: (proposal: GraphProposal) => void;
  /**
   * Pre-fills the selection/context field (e.g. text the user highlighted).
   * When provided, the panel defaults to rewrite mode.
   */
  preselectedText?: string;
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function normalizeError(err: unknown, t: ReturnType<typeof useAppT>["t"]): string {
  if (err instanceof ApiError) {
    if (err.status === 0 || err.status == null) return t.aiPanel.networkError;
    if (err.status === 429) {
      const msg = tx(err.message ?? "");
      if (msg.toLowerCase().includes("daily") || msg.toLowerCase().includes("limit"))
        return t.aiPanel.dailyLimit;
      return t.aiPanel.rateLimited;
    }
    const translated = tx(err.message ?? "");
    return translated || t.aiPanel.genericError;
  }
  return t.aiPanel.networkError;
}

function historyEntryToMessages(entry: AiHistoryEntryDto): [ChatMessage, ChatMessage] {
  const userMsg: ChatMessage = {
    id: entry.id,
    role: "user",
    text: entry.question,
    action: (entry.action as MsgAction) || "ask",
    selection: entry.selection,
    threadId: entry.thread_id,
    createdAt: entry.created_at,
  };
  const aiMsg: ChatMessage = {
    id: entry.id,
    role: "assistant",
    text: entry.answer,
    action: (entry.action as MsgAction) || "ask",
    proposal: entry.proposal,
    threadId: entry.thread_id,
    createdAt: entry.created_at,
  };
  return [userMsg, aiMsg];
}

function escapeAttr(value: string) {
  return value
    .replace(/&/g, "&amp;")
    .replace(/"/g, "&quot;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;");
}

/**
 * Turns a graph proposal into a small PNG bar chart and returns the HTML that goes into the summary:
 * a paragraph holding one inline <img>. A raster data URI is used on purpose: the saved summary is
 * sanitised (no SVG, no remote images), so only an inline PNG survives saving, a refresh, sharing and
 * the PDF export. Labels and the title never reach the HTML as markup (alt text is escaped).
 */
function buildGraphHtml(p: GraphProposal): string {
  const labels = p.labels.map((l) => String(l));
  const data = p.data.map((v) => (Number.isFinite(Number(v)) ? Number(v) : 0));
  const max = Math.max(...data, 1);
  const barW = 56;
  const gap = 16;
  const h = 220;
  const top = 28;
  const w = Math.max(labels.length, 1) * (barW + gap) + gap;

  const canvas = document.createElement("canvas");
  canvas.width = w;
  canvas.height = h;
  const ctx = canvas.getContext("2d");
  if (!ctx) return `<p>${escapeAttr(p.title)}</p>`;

  ctx.fillStyle = "#ffffff";
  ctx.fillRect(0, 0, w, h);
  ctx.textAlign = "center";
  labels.forEach((label, i) => {
    const barH = Math.round((Math.max(data[i] ?? 0, 0) / max) * (h - top - 30));
    const x = gap + i * (barW + gap);
    const y = h - 24 - barH;
    ctx.fillStyle = "#4f46e5";
    ctx.fillRect(x, y, barW, barH);
    ctx.fillStyle = "#374151";
    ctx.font = "12px sans-serif";
    ctx.fillText(String(data[i] ?? 0), x + barW / 2, y - 6);
    ctx.fillStyle = "#6b7280";
    ctx.fillText(label.slice(0, 10), x + barW / 2, h - 8);
  });
  ctx.fillStyle = "#111827";
  ctx.font = "bold 13px sans-serif";
  ctx.fillText(p.title.slice(0, 60), w / 2, 18);

  const src = canvas.toDataURL("image/png");
  return `<p><img src="${src}" alt="${escapeAttr(p.title)}" width="${w}" height="${h}" /></p>`;
}

// ---------------------------------------------------------------------------
// Sub-components
// ---------------------------------------------------------------------------

function UserBubble({ msg, t }: { msg: ChatMessage; t: ReturnType<typeof useAppT>["t"] }) {
  return (
    <div className="flex items-end justify-end gap-2">
      <div className="max-w-[80%] rounded-2xl rounded-ee-sm bg-primary px-4 py-2.5 text-sm text-primary-foreground">
        {msg.selection && (
          <p className="mb-1.5 border-b border-primary-foreground/30 pb-1.5 text-xs italic opacity-80">
            "{msg.selection.length > 100 ? msg.selection.slice(0, 100) + "…" : msg.selection}"
          </p>
        )}
        <p className="whitespace-pre-wrap leading-relaxed">{msg.text}</p>
      </div>
      <span className="mb-0.5 shrink-0 text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">
        {t.aiPanel.you}
      </span>
    </div>
  );
}

function AiBubble({
  msg,
  onApplyRewrite,
  onApplyGraph,
  t,
}: {
  msg: ChatMessage;
  onApplyRewrite?: (original: string, proposed: string) => void;
  onApplyGraph?: (p: GraphProposal) => void;
  t: ReturnType<typeof useAppT>["t"];
}) {
  const [rewriteApplied, setRewriteApplied] = useState<null | "applied" | "discarded">(null);
  const [graphInserted, setGraphInserted] = useState(false);

  return (
    <div className="flex items-end gap-2">
      <div className="shrink-0">
        <div className="flex h-7 w-7 items-center justify-center rounded-full bg-secondary">
          <Sparkles className="h-3.5 w-3.5 text-primary" />
        </div>
      </div>
      <div className="max-w-[85%] min-w-0">
        <span className="mb-1 block text-[10px] font-semibold uppercase tracking-wide text-muted-foreground">
          {t.aiPanel.ai}
        </span>
        <div className="rounded-2xl rounded-es-sm bg-secondary/70 px-4 py-2.5 text-sm">
          {/* Rewrite proposal */}
          {msg.action === "rewrite" && msg.proposal && "original" in msg.proposal ? (
            <div className="space-y-2">
              <p className="text-xs font-semibold text-muted-foreground">
                {t.aiPanel.proposedVersion}
              </p>
              <p className="whitespace-pre-wrap leading-relaxed">
                {(msg.proposal as RewriteProposal).proposed}
              </p>
              {rewriteApplied === null && onApplyRewrite && (
                <div className="mt-2 flex gap-2">
                  <Button
                    size="sm"
                    variant="brand"
                    className="h-7 gap-1 px-3 text-xs"
                    onClick={() => {
                      onApplyRewrite(
                        (msg.proposal as RewriteProposal).original,
                        (msg.proposal as RewriteProposal).proposed,
                      );
                      setRewriteApplied("applied");
                    }}
                  >
                    <CheckCircle2 className="h-3.5 w-3.5" /> {t.aiPanel.apply}
                  </Button>
                  <Button
                    size="sm"
                    variant="outline"
                    className="h-7 gap-1 px-3 text-xs"
                    onClick={() => setRewriteApplied("discarded")}
                  >
                    <XCircle className="h-3.5 w-3.5" /> {t.aiPanel.discard}
                  </Button>
                </div>
              )}
              {rewriteApplied === "applied" && (
                <p className="text-xs text-success">{t.aiPanel.rewriteApplied}</p>
              )}
              {rewriteApplied === "discarded" && (
                <p className="text-xs text-muted-foreground">{t.aiPanel.rewriteDiscarded}</p>
              )}
            </div>
          ) : msg.action === "graph" && msg.proposal && "type" in msg.proposal ? (
            /* Graph proposal */
            <div className="space-y-2">
              <p className="text-xs font-semibold text-muted-foreground">
                {(msg.proposal as GraphProposal).title}
              </p>
              <div className="rounded-lg border border-border/60 bg-background p-2 overflow-x-auto">
                <SimpleBarChart proposal={msg.proposal as GraphProposal} />
              </div>
              {!graphInserted && onApplyGraph && (
                <Button
                  size="sm"
                  variant="brand"
                  className="h-7 gap-1 px-3 text-xs"
                  onClick={() => {
                    onApplyGraph(msg.proposal as GraphProposal);
                    setGraphInserted(true);
                  }}
                >
                  <BarChart3 className="h-3.5 w-3.5" /> {t.aiPanel.insertGraph}
                </Button>
              )}
              {graphInserted && <p className="text-xs text-success">{t.aiPanel.graphInserted}</p>}
            </div>
          ) : msg.action === "graph" && !msg.proposal && msg.createdAt !== null ? (
            /* The answer arrived and holds no chartable data (while it is still loading createdAt is null) */
            <p className="text-muted-foreground">{t.aiPanel.noGraphData}</p>
          ) : (
            /* Plain answer */
            <p className="whitespace-pre-wrap leading-relaxed text-foreground/90">{msg.text}</p>
          )}
        </div>
      </div>
    </div>
  );
}

function SimpleBarChart({ proposal: p }: { proposal: GraphProposal }) {
  const max = Math.max(...p.data, 1);
  return (
    <div className="flex items-end gap-1" style={{ height: 80 }}>
      {p.labels.map((label, i) => {
        const heightPct = Math.round((p.data[i] / max) * 100);
        return (
          <div key={i} className="flex flex-1 flex-col items-center gap-0.5">
            <span className="text-[9px] text-foreground/70">{p.data[i]}</span>
            <div
              className="w-full rounded-t bg-primary/70"
              style={{ height: `${heightPct}%`, minHeight: 2 }}
            />
            <span className="max-w-full overflow-hidden text-ellipsis whitespace-nowrap text-[9px] text-muted-foreground">
              {label.slice(0, 8)}
            </span>
          </div>
        );
      })}
    </div>
  );
}

// ---------------------------------------------------------------------------
// Main panel
// ---------------------------------------------------------------------------

export function AskAiPanel({
  summaryId,
  open,
  onClose,
  onApplyRewrite,
  onApplyGraph,
  preselectedText,
}: AskAiPanelProps) {
  const { t } = useAppT();
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [historyLoading, setHistoryLoading] = useState(false);
  const [historyError, setHistoryError] = useState("");
  const [input, setInput] = useState("");
  const [sending, setSending] = useState(false);
  const [sendError, setSendError] = useState("");
  const [mode, setMode] = useState<"ask" | "rewrite" | "graph">("ask");
  const [selection, setSelection] = useState(preselectedText ?? "");
  const [instruction, setInstruction] = useState("");
  /** thread_id of the last sent message, used for follow-up context */
  const [threadId, setThreadId] = useState<number | null>(null);
  const scrollRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLTextAreaElement>(null);
  const historyLoadedForRef = useRef<string | number | null>(null);

  // Sync preselected text from parent (e.g. user highlighted something).
  useEffect(() => {
    if (preselectedText && preselectedText !== selection) {
      setSelection(preselectedText);
      setMode("rewrite");
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [preselectedText]);

  // Load conversation history once per summaryId.
  useEffect(() => {
    if (!open || historyLoadedForRef.current === summaryId) return;
    if (!/^\d+$/.test(String(summaryId))) {
      setMessages([]);
      return;
    }
    historyLoadedForRef.current = summaryId;
    setHistoryLoading(true);
    setHistoryError("");
    studentApi
      .aiHistory(summaryId)
      .then((entries) => {
        // Transform history entries into message pairs (user + ai).
        const msgs: ChatMessage[] = [];
        // History is newest-first; reverse for chronological order.
        const chronological = [...entries].reverse();
        for (const entry of chronological) {
          const [userMsg, aiMsg] = historyEntryToMessages(entry);
          msgs.push(userMsg, aiMsg);
        }
        // The student may already have sent a question while history was loading: keep those messages
        // (after the saved ones) instead of replacing them, which would drop their question.
        setMessages((current) => (current.length ? [...msgs, ...current] : msgs));
      })
      .catch((err) => {
        setHistoryError(err instanceof ApiError ? tx(err.message) : t.aiPanel.historyLoadFailed);
        setMessages((current) => current);
      })
      .finally(() => setHistoryLoading(false));
  }, [open, summaryId, t]);

  // Scroll to bottom when messages change.
  useEffect(() => {
    if (open) {
      requestAnimationFrame(() => {
        if (scrollRef.current) {
          scrollRef.current.scrollTop = scrollRef.current.scrollHeight;
        }
      });
    }
  }, [messages, open]);

  // Focus input when panel opens.
  useEffect(() => {
    if (open) {
      requestAnimationFrame(() => inputRef.current?.focus());
    }
  }, [open]);

  const canSend = useMemo(() => {
    if (sending) return false;
    if (mode === "ask") return input.trim().length > 0;
    if (mode === "rewrite") return selection.trim().length > 0 && input.trim().length > 0;
    if (mode === "graph") return true; // question field optional for graph
    return false;
  }, [sending, mode, input, selection]);

  const send = useCallback(async () => {
    if (!canSend) return;
    setSending(true);
    setSendError("");

    const question = input.trim();
    const payload = {
      summary_id: summaryId,
      action: mode,
      ...(question ? { question } : {}),
      ...(selection.trim() ? { selection: selection.trim() } : {}),
      ...(mode === "rewrite" && instruction.trim() ? { instruction: instruction.trim() } : {}),
      ...(threadId !== null ? { thread_id: threadId } : {}),
    };

    // Optimistically add user message.
    const optimisticUser: ChatMessage = {
      role: "user",
      text: mode === "graph" ? question || t.aiPanel.graphMode : question,
      action: mode,
      selection: selection.trim() || null,
      createdAt: new Date().toISOString(),
    };
    // Placeholder AI message.
    const optimisticAi: ChatMessage = {
      role: "assistant",
      text: "…",
      action: mode,
      createdAt: null,
    };
    setMessages((prev) => [...prev, optimisticUser, optimisticAi]);
    setInput("");

    try {
      const result = await studentApi.askAi(payload);

      setMessages((prev) => {
        const without = prev.slice(0, -1); // remove placeholder
        const aiMsg: ChatMessage = {
          id: result.history_id ?? undefined,
          role: "assistant",
          text:
            result.answer ??
            (result.action === "graph" && !result.proposal ? t.aiPanel.noGraphData : ""),
          action: (result.action as MsgAction) || mode,
          proposal: result.proposal ?? null,
          threadId: result.thread_id ?? null,
          createdAt: new Date().toISOString(),
        };
        return [...without, aiMsg];
      });

      // For graph action the user message doesn't get a history_id if no data.
      if (result.history_id) {
        setMessages((prev) => {
          const copy = [...prev];
          // Update the penultimate (user) message with the saved id.
          const userIdx = copy.length - 2;
          if (userIdx >= 0) {
            copy[userIdx] = { ...copy[userIdx], id: result.history_id ?? undefined };
          }
          return copy;
        });
      }

      // Track thread for follow-ups.
      // On the first message, set thread_id = history_id of that first question.
      // On subsequent messages, keep the existing thread_id.
      if (threadId === null && result.history_id) {
        setThreadId(result.history_id);
      }
    } catch (err) {
      setSendError(normalizeError(err, t));
      // Remove the optimistic placeholder.
      setMessages((prev) => prev.slice(0, -2));
      // QA C-01: the question must not disappear when the assistant fails: put it back so the student can retry.
      setInput((current) => current || question);
    } finally {
      setSending(false);
    }
  }, [canSend, input, instruction, mode, selection, summaryId, t, threadId]);

  function startNewConversation() {
    setThreadId(null);
    setInput("");
    setSelection("");
    setInstruction("");
    setSendError("");
    setMode("ask");
  }

  if (!open) return null;

  const panelContent = (
    <div className="flex h-full flex-col">
      {/* Header */}
      <div className="flex shrink-0 items-center justify-between border-b border-border px-4 py-3">
        <div className="flex items-center gap-2">
          <Bot className="h-5 w-5 text-primary" />
          <span className="font-semibold">{t.aiPanel.title}</span>
          {messages.length > 0 && (
            <Badge variant="secondary" className="text-xs">
              {Math.floor(messages.length / 2)}
            </Badge>
          )}
        </div>
        <div className="flex items-center gap-1">
          {messages.length > 0 && (
            <Button
              variant="ghost"
              size="sm"
              className="h-8 px-2 text-xs text-muted-foreground"
              onClick={startNewConversation}
              title={t.aiPanel.newChat}
            >
              <RefreshCw className="h-3.5 w-3.5" />
            </Button>
          )}
          <Button
            variant="ghost"
            size="icon"
            className="h-8 w-8"
            onClick={onClose}
            aria-label={t.aiPanel.closePanel}
          >
            <X className="h-4 w-4" />
          </Button>
        </div>
      </div>

      {/* Mode selector */}
      <div className="shrink-0 border-b border-border/50 px-4 py-2">
        <div className="flex gap-1">
          {(["ask", "rewrite", "graph"] as const).map((m) => (
            <button
              key={m}
              onClick={() => setMode(m)}
              className={cn(
                "flex items-center gap-1 rounded-full px-3 py-1 text-xs font-medium transition-colors",
                mode === m
                  ? "bg-primary text-primary-foreground"
                  : "bg-secondary/50 text-muted-foreground hover:bg-secondary",
              )}
            >
              {m === "ask" && <Sparkles className="h-3 w-3" />}
              {m === "rewrite" && <Wand2 className="h-3 w-3" />}
              {m === "graph" && <BarChart3 className="h-3 w-3" />}
              {m === "ask"
                ? t.summaryEditor.askAi
                : m === "rewrite"
                  ? t.aiPanel.rewriteMode
                  : t.aiPanel.graphMode}
            </button>
          ))}
        </div>
      </div>

      {/* Messages */}
      <div ref={scrollRef} className="min-h-0 flex-1 space-y-4 overflow-y-auto px-4 py-4">
        {historyLoading && (
          <p className="text-center text-xs text-muted-foreground">{t.aiPanel.loadingHistory}</p>
        )}
        {historyError && <p className="text-center text-xs text-destructive">{historyError}</p>}
        {!historyLoading && messages.length === 0 && !historyError && (
          <div className="mt-4 rounded-xl border border-dashed border-border p-4 text-center text-xs text-muted-foreground">
            {t.aiPanel.emptyState}
          </div>
        )}
        {messages.map((msg, idx) =>
          msg.role === "user" ? (
            <UserBubble key={idx} msg={msg} t={t} />
          ) : (
            <AiBubble
              key={idx}
              msg={msg}
              onApplyRewrite={onApplyRewrite}
              onApplyGraph={onApplyGraph}
              t={t}
            />
          ),
        )}
      </div>

      {/* Send error */}
      {sendError && (
        <div className="shrink-0 border-t border-destructive/20 bg-destructive/5 px-4 py-2">
          <p className="text-xs text-destructive" role="alert">
            {sendError}
          </p>
          <Button
            variant="ghost"
            size="sm"
            className="mt-1 h-6 px-2 text-xs"
            onClick={() => {
              setSendError("");
              void send();
            }}
          >
            <RefreshCw className="me-1 h-3 w-3" /> {t.aiPanel.retry}
          </Button>
        </div>
      )}

      {/* Compose area */}
      <div className="shrink-0 border-t border-border bg-background p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
        {/* Selection field for rewrite */}
        {mode === "rewrite" && (
          <Textarea
            value={selection}
            onChange={(e) => setSelection(e.target.value)}
            placeholder={t.summaryEditor.askPlaceholder}
            className="mb-2 min-h-[56px] resize-none text-xs"
            dir="auto"
          />
        )}
        {/* Instruction / question input */}
        <div className="flex gap-2">
          <Textarea
            ref={inputRef}
            value={input}
            onChange={(e) => setInput(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === "Enter" && !e.shiftKey && !e.nativeEvent.isComposing) {
                e.preventDefault();
                void send();
              }
            }}
            placeholder={
              mode === "rewrite"
                ? t.aiPanel.rewritePromptPlaceholder
                : mode === "graph"
                  ? t.aiPanel.graphMode
                  : t.aiPanel.placeholder
            }
            className="min-h-[44px] flex-1 resize-none text-sm"
            dir="auto"
            disabled={sending}
          />
          <Button
            variant="brand"
            size="icon"
            className="h-11 w-11 shrink-0 self-end"
            disabled={!canSend}
            onClick={() => void send()}
            aria-label={sending ? t.aiPanel.sending : t.aiPanel.send}
          >
            {sending ? (
              <RefreshCw className="h-4 w-4 animate-spin" />
            ) : (
              <Send className="h-4 w-4" />
            )}
          </Button>
        </div>
        {/* Thread context indicator */}
        {threadId !== null && (
          <p className="mt-1.5 text-[10px] text-muted-foreground">
            <ChevronDown className="inline h-3 w-3" /> {t.aiPanel.followUp}
            <button className="ms-1 underline hover:no-underline" onClick={startNewConversation}>
              {t.aiPanel.newChat}
            </button>
          </p>
        )}
      </div>
    </div>
  );

  // -------------------------------------------------------------------------
  // Responsive layout: desktop fixed rail, mobile overlay
  // -------------------------------------------------------------------------
  return (
    <>
      {/* Desktop: fixed right rail */}
      <div
        className={cn(
          "fixed inset-y-0 end-0 z-[70] hidden w-96 flex-col border-s border-border bg-background shadow-2xl transition-transform duration-200 lg:flex",
          open ? "translate-x-0" : "translate-x-full rtl:-translate-x-full",
        )}
        role="complementary"
        aria-label={t.aiPanel.title}
        data-testid="ask-ai-panel"
      >
        {panelContent}
      </div>

      {/* Mobile: bottom sheet */}
      <div
        className={cn(
          "fixed inset-x-0 bottom-0 z-[70] flex flex-col rounded-t-2xl border-t border-border bg-background shadow-2xl transition-transform duration-300 lg:hidden",
          open ? "translate-y-0" : "translate-y-full",
        )}
        style={{ maxHeight: "85dvh" }}
        role="complementary"
        aria-label={t.aiPanel.title}
        data-testid="ask-ai-panel-mobile"
      >
        {/* Drag handle */}
        <div className="flex justify-center py-2">
          <div className="h-1 w-10 rounded-full bg-border" />
        </div>
        {panelContent}
      </div>

      {/* Mobile backdrop */}
      {open && (
        <div
          className="fixed inset-0 z-40 bg-background/50 backdrop-blur-sm lg:hidden"
          onClick={onClose}
          aria-hidden="true"
        />
      )}
    </>
  );
}

// Export helper so the host can build graph HTML to inject into the editor.
export { buildGraphHtml };
