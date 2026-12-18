import { dateLocale, dateOnlyLocale } from "@/lib/i18n-lang";
import { useCallback, useEffect, useRef, useState } from "react";
import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Textarea } from "@/components/ui/textarea";
import { Separator } from "@/components/ui/separator";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from "@/components/ui/dialog";
import {
  AskAiPanel,
  buildGraphHtml,
  type ApplyResult,
  type GraphProposal,
} from "@/components/app/AskAiPanel";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import {
  ArrowLeft,
  Edit3,
  Check,
  Layers,
  Sparkles,
  Share2,
  Download,
  ListChecks,
  BookOpen,
  Save,
  Bot,
  Wand2,
  BarChart3,
  FolderInput,
  HelpCircle,
  FolderPlus,
  Bold,
  Italic,
  Underline,
  Highlighter,
  MoreVertical,
  Pencil,
  Trash2,
  History,
  AlignLeft,
  AlignCenter,
  AlignRight,
  PilcrowLeft,
  PilcrowRight,
  Eraser,
  Undo2,
  Redo2,
  Table,
  ImagePlus,
  FunctionSquare,
  ChevronDown,
} from "lucide-react";

import {
  studentApi,
  type AiHistoryEntryDto,
  type CourseDto,
  type FolderDto,
  type QuizDto,
} from "@/lib/student-api";

// CM-B4: Highlight colour palette — matches the PDF blade CSS.
const HIGHLIGHT_COLORS: { label: string; value: string; className: string }[] = [
  { label: "Yellow", value: "#fef08a", className: "bg-yellow-200" },
  { label: "Green", value: "#bbf7d0", className: "bg-green-200" },
  { label: "Blue", value: "#bfdbfe", className: "bg-blue-200" },
  { label: "Pink", value: "#fbcfe8", className: "bg-pink-200" },
];
import { toList } from "@/lib/api";
import { apiDownload, apiRequest, ApiError } from "@/lib/api";
import { isTalimiMobileApp } from "@/lib/mobile-app";
import { cn } from "@/lib/utils";
import { setChromeHidden } from "@/lib/ui-chrome";
import { toast } from "sonner";
import { announceStudentDataChange } from "@/lib/student-refresh";
import { simplifyInlineMath } from "@/lib/math-text";
import { fill, useAppT, tx } from "@/lib/i18n-app";
import { SafeMarkdown } from "@/components/ui/safe-markdown";
import { ShareByUsername } from "@/components/app/ShareByUsername";

export const Route = createFileRoute("/summaries/$id")({
  head: () => ({ meta: [{ title: "Summary — Talimi" }] }),
  component: SummaryDetail,
});

const RTL_CHARS = /[\u0590-\u05FF\u0600-\u06FF\u0700-\u074F]/;
const LTR_CHARS = /[A-Za-z\u00C0-\u024F]/;
const BLOCK_SELECTOR = "p, div, h1, h2, h3, h4, h5, h6, li, blockquote, section, article, pre, td";

/**
 * Give every block its own direction based on the language of its own text.
 * Blocks the user explicitly set (they carry a `dir` attribute) are never
 * touched, so manual overrides always win over the language default.
 */
function applyLanguageDirection(root: HTMLElement, fallback: "ltr" | "rtl") {
  const blocks = [...root.querySelectorAll<HTMLElement>(BLOCK_SELECTOR)].filter(
    (el) => !el.querySelector(BLOCK_SELECTOR),
  );
  const targets = blocks.length ? blocks : [root];
  targets.forEach((block) => {
    if (block.hasAttribute("dir")) return; // user override
    const text = block.textContent ?? "";
    const rtl = RTL_CHARS.test(text);
    const ltr = LTR_CHARS.test(text);
    const dir =
      rtl && !ltr
        ? "rtl"
        : rtl && ltr
          ? text.search(RTL_CHARS) < text.search(LTR_CHARS)
            ? "rtl"
            : "ltr"
          : ltr
            ? "ltr"
            : fallback;
    block.style.direction = dir;
    if (!block.style.textAlign) block.style.textAlign = dir === "rtl" ? "right" : "left";
  });
}

/**
 * The summary body is the whole point of this page, so a throttled (429), briefly
 * unavailable (502/503) or dropped request is retried a few times, honouring Retry-After,
 * instead of leaving the student with an empty page on a hard reload.
 */
async function loadWithRetry<T>(load: () => Promise<T>, tries = 4): Promise<T> {
  for (let attempt = 0; ; attempt += 1) {
    try {
      return await load();
    } catch (error) {
      const transient =
        !(error instanceof ApiError) ||
        error.status === 429 ||
        error.status === 502 ||
        error.status === 503 ||
        error.status === 504;
      if (!transient || attempt >= tries - 1) throw error;
      const wait =
        error instanceof ApiError && error.retryAfter
          ? Math.min(error.retryAfter * 1000 + 250, 20_000)
          : 1_200 * (attempt + 1);
      await new Promise((resolve) => setTimeout(resolve, wait));
    }
  }
}

function escapeHtml(value: string) {
  return value.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;");
}

/** Render the stored markdown into the HTML the rich editor works on. */
function markdownToHtml(markdown: string) {
  return markdown
    .split("\n")
    .filter((line) => line.trim().length > 0)
    .map((line) => {
      const safe = escapeHtml(line)
        .replace(/\*\*(.+?)\*\*/g, "<strong>$1</strong>")
        .replace(/\*(.+?)\*/g, "<em>$1</em>");
      if (safe.startsWith("### ")) return `<h4>${safe.slice(4)}</h4>`;
      if (safe.startsWith("## ")) return `<h4>${safe.slice(3)}</h4>`;
      if (safe.startsWith("# ")) return `<h3>${safe.slice(2)}</h3>`;
      if (safe.startsWith("- ") || safe.startsWith("* ")) return `<p>• ${safe.slice(2)}</p>`;
      return `<p>${safe}</p>`;
    })
    .join("");
}

/** Best-effort HTML → markdown so the plain-text editor and backend stay in sync. */
function htmlToMarkdown(html: string) {
  if (typeof document === "undefined") return html;
  const host = document.createElement("div");
  host.innerHTML = html;
  const lines: string[] = [];
  host.childNodes.forEach((node) => {
    if (node.nodeType !== 1) {
      const text = node.textContent?.trim();
      if (text) lines.push(text);
      return;
    }
    const el = node as HTMLElement;
    const text = el.innerText.trim();
    if (!text) return;
    if (el.tagName === "H3") lines.push(`# ${text}`);
    else if (el.tagName === "H4") lines.push(`## ${text}`);
    else lines.push(text);
  });
  return lines.join("\n\n");
}

/** Clean up and reformat the summary HTML: convert stray Markdown syntax,
 *  normalize bullets into real lists, and apply per-block language direction. */
function beautifyHtml(html: string, fallbackDir: "ltr" | "rtl"): string {
  if (typeof document === "undefined") return html;
  const host = document.createElement("div");
  host.innerHTML = html;

  const blockSelector = "p, div, h1, h2, h3, h4, h5, h6, li, blockquote, section, article, pre";
  const blocks = [...host.querySelectorAll<HTMLElement>(blockSelector)].filter(
    (el) => !el.querySelector(blockSelector),
  );
  const targets = blocks.length ? blocks : [host];

  targets.forEach((block) => {
    const text = block.textContent?.trim() ?? "";
    if (!text) return;

    // Convert inline Markdown bold/italic in text nodes.
    [...block.childNodes].forEach((node) => {
      if (node.nodeType !== Node.TEXT_NODE) return;
      const value = node.textContent ?? "";
      if (!value.includes("**") && !value.includes("*")) return;
      // Never touch code, formulas ($...$ keeps its * and _) or anything inside them.
      if (value.includes("$") || block.closest("pre, code, .katex, math, [data-math]")) return;
      const span = document.createElement("span");
      span.innerHTML = value
        .replace(/\*\*(.+?)\*\*/g, "<strong>$1</strong>")
        .replace(/(^|[\s(])\*(.+?)\*([\s.,;:!?)-]|$)/g, "$1<em>$2</em>$3");
      node.replaceWith(...span.childNodes);
    });

    // Convert Markdown headings and bullet paragraphs into proper semantic markup.
    const tag = block.tagName.toLowerCase();
    if (tag === "p" || tag === "div") {
      const content = block.innerHTML;
      if (/^###\s+/.test(text)) {
        const h4 = document.createElement("h4");
        h4.innerHTML = content.replace(/^###\s+/, "");
        block.replaceWith(h4);
        return;
      }
      if (/^##\s+/.test(text)) {
        const h4 = document.createElement("h4");
        h4.innerHTML = content.replace(/^##\s+/, "");
        block.replaceWith(h4);
        return;
      }
      if (/^#\s+/.test(text)) {
        const h3 = document.createElement("h3");
        h3.innerHTML = content.replace(/^#\s+/, "");
        block.replaceWith(h3);
        return;
      }
      if (/^[-*•]\s+/.test(text)) {
        const li = document.createElement("li");
        li.innerHTML = content.replace(/^[-*•]\s+/, "");
        block.replaceWith(li);
        return;
      }
    }
  });

  // Wrap consecutive <li> elements into <ul> groups.
  const children = [...host.childNodes];
  const grouped: Node[] = [];
  let listBuffer: HTMLLIElement[] = [];
  const flushList = () => {
    if (!listBuffer.length) return;
    const ul = document.createElement("ul");
    ul.className = "list-disc space-y-1 ps-5";
    listBuffer.forEach((li) => ul.appendChild(li));
    grouped.push(ul);
    listBuffer = [];
  };
  children.forEach((node) => {
    if (node.nodeType === Node.ELEMENT_NODE && (node as HTMLElement).tagName === "LI") {
      listBuffer.push(node as HTMLLIElement);
      return;
    }
    flushList();
    grouped.push(node);
  });
  flushList();
  host.innerHTML = "";
  grouped.forEach((node) => host.appendChild(node));

  // Apply language direction to each leaf block.
  applyLanguageDirection(host, fallbackDir);

  return host.innerHTML;
}

function SummaryDetail() {
  const { id } = Route.useParams();
  const { t, lang } = useAppT();
  const navigate = useNavigate();
  const [editing, setEditing] = useState(false);
  const [body, setBody] = useState("");
  const [title, setTitle] = useState(t.summaryEditor.title);
  const [renameOpen, setRenameOpen] = useState(false);
  const [renameDraft, setRenameDraft] = useState(title);
  const [moveCourseOpen, setMoveCourseOpen] = useState(false);
  const [courseDraft, setCourseDraft] = useState("");
  const [course, setCourse] = useState("");
  const [courses, setCourses] = useState<CourseDto[]>([]);
  const [deckId, setDeckId] = useState<string | number | null>(null);
  const [duration, setDuration] = useState<number | null>(null);
  // Clickable timestamps (#t=SECONDS links in the summary) seek the owner's own recording.
  const [lectureId, setLectureId] = useState<string | number | null>(null);
  const [audioUrl, setAudioUrl] = useState<string | null>(null);
  const audioRef = useRef<HTMLAudioElement>(null);
  const pendingSeek = useRef<number | null>(null);
  const seekTo = useCallback(
    async (seconds: number) => {
      pendingSeek.current = seconds;
      if (audioUrl && audioRef.current) {
        audioRef.current.currentTime = seconds;
        void audioRef.current.play().catch(() => undefined);
        return;
      }
      if (lectureId == null) return;
      try {
        const r = await apiRequest<{ url: string }>(`/lectures/${lectureId}/audio-link`);
        setAudioUrl(r.url);
      } catch {
        toast.error(
          { en: "The recording is no longer available.", he: "ההקלטה אינה זמינה עוד.", ar: "التسجيل لم يعد متاحًا." }[
            lang as "en" | "he" | "ar"
          ] ?? "The recording is no longer available.",
        );
      }
    },
    [audioUrl, lectureId, lang],
  );
  const [createdAt, setCreatedAt] = useState<string | null>(null);

  // Highlight → actions
  const [selection, setSelection] = useState<{ text: string } | null>(null);
  // Legacy dialog state kept for the sidebar "Ask again" buttons; redirected to panel.
  const [askOpen, setAskOpen] = useState(false);
  const [askText, setAskText] = useState("");
  const [askQuestion, setAskQuestion] = useState("");
  const [askAnswer, setAskAnswer] = useState("");
  const [askError, setAskError] = useState("");
  const [asking, setAsking] = useState(false);
  const [aiHistory, setAiHistory] = useState<AiHistoryEntryDto[] | null>(null);
  const [aiHistoryError, setAiHistoryError] = useState("");
  // Persistent AI chat panel (CM-B3).
  const [panelOpen, setPanelOpen] = useState(false);
  const [panelPreselected, setPanelPreselected] = useState<string | undefined>(undefined);
  // AI-5: which selection action opened the panel (a nonce re-applies it for the same text).
  const [panelMode, setPanelMode] = useState<"ask" | "rewrite" | "graph">("ask");
  const [panelNonce, setPanelNonce] = useState(0);
  const [panelInstruction, setPanelInstruction] = useState<string | undefined>(undefined);
  function openSelectionAction(
    mode: "ask" | "rewrite" | "graph",
    text: string | undefined,
    instruction?: string,
  ) {
    setPanelPreselected(text);
    setPanelMode(mode);
    setPanelInstruction(instruction);
    setPanelNonce((n) => n + 1);
    setPanelOpen(true);
    setSelection(null);
  }
  const [moveOpen, setMoveOpen] = useState(false);
  const [moveText, setMoveText] = useState("");
  const [folders, setFolders] = useState<FolderDto[]>([]);
  const [moved, setMoved] = useState<string | null>(null);
  const [newFolder, setNewFolder] = useState("");
  const [questionsOpen, setQuestionsOpen] = useState(false);
  const [quiz, setQuiz] = useState<QuizDto | null>(null);
  const [quizLoading, setQuizLoading] = useState(false);
  const [quizError, setQuizError] = useState("");
  const [nativeMobileApp, setNativeMobileApp] = useState(false);

  const [html, setHtml] = useState("");
  const [contentDir, setContentDir] = useState<"ltr" | "rtl">("ltr");
  const [initialHtml, setInitialHtml] = useState("");
  const [dirty, setDirty] = useState(false);
  const [saving, setSaving] = useState(false);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const contentRef = useRef<HTMLDivElement>(null);
  const selectionRangeRef = useRef<Range | null>(null);
  const quizIdRef = useRef<string | number | null>(null);
  const wrapperRef = useRef<HTMLDivElement>(null);
  const appliedHtmlRef = useRef<string | null>(null);
  // Undo/redo history: snapshots of the formatted HTML. The browser's own undo stack does not see
  // edits made by direct DOM changes (highlight, bold, alignment ...), so the editor keeps its own.
  const historyRef = useRef<{ stack: string[]; index: number }>({ stack: [], index: -1 });
  const imageInputRef = useRef<HTMLInputElement>(null);

  // CM-B4: colour-highlight picker state
  const [highlightPickerOpen, setHighlightPickerOpen] = useState(false);
  // CM-B4: image uploading indicator
  const [uploadingImage, setUploadingImage] = useState(false);

  useEffect(() => {
    setNativeMobileApp(isTalimiMobileApp());
  }, []);

  // The editable node only mounts after loading finishes, so keep its markup in
  // sync with state instead of relying on a one-shot assignment at fetch time.
  useEffect(() => {
    const el = contentRef.current;
    if (!el || editing) return;
    // The guard only holds while the node still carries what we applied. A node that
    // was remounted (or emptied by hydration) is blank, so it must be filled again;
    // otherwise a hard reload could leave the summary body empty.
    if (appliedHtmlRef.current === html && el.innerHTML !== "") return;
    if (el.innerHTML !== html) el.innerHTML = html;
    applyLanguageDirection(el, contentDir);
    appliedHtmlRef.current = el.innerHTML;
  }, [html, editing, loading, contentDir]);

  // Cheap safety net on every render: if the editable node is ever blank while we
  // hold content (a remount the effect above did not see), refill it.
  useEffect(() => {
    const el = contentRef.current;
    if (!el || editing || !html || el.innerHTML !== "") return;
    el.innerHTML = html;
    applyLanguageDirection(el, contentDir);
    appliedHtmlRef.current = el.innerHTML;
  });

  // Hide the mobile tab bar and assistant while the selection toolbar is up.
  useEffect(() => {
    setChromeHidden(Boolean(selection));
  }, [selection]);
  useEffect(() => () => setChromeHidden(false), []);

  useEffect(() => {
    if (!/^\d+$/.test(String(id))) {
      // Not a real summary id: show the normal "could not load" state instead of calling the API.
      setLoadError("load-error");
      setLoading(false);
      return;
    }
    loadWithRetry(() => studentApi.summary(id))
      .then((summary) => {
        setTitle(summary.title);
        setRenameDraft(summary.title);
        const markdown = summary.content_markdown ?? "";
        setBody(markdown);
        const nextHtml = simplifyInlineMath(
          summary.content_html?.trim() ? summary.content_html : markdownToHtml(markdown),
        );
        // Hebrew/Arabic lectures read right-to-left by default; fall back to
        // sniffing the text when the language wasn't recorded.
        const lang = (summary.language ?? "").toLowerCase();
        const isRtl =
          lang === "he" ||
          lang === "ar" ||
          lang.startsWith("he-") ||
          lang.startsWith("ar-") ||
          ((lang === "" || lang === "auto") &&
            /[\u0590-\u05FF\u0600-\u06FF]/.test(markdown || nextHtml));
        setContentDir(isRtl ? "rtl" : "ltr");
        setHtml(nextHtml);
        setInitialHtml(nextHtml);
        if (contentRef.current) {
          contentRef.current.innerHTML = nextHtml;
          applyLanguageDirection(contentRef.current, isRtl ? "rtl" : "ltr");
          appliedHtmlRef.current = contentRef.current.innerHTML;
        }
        setDirty(false);
        setCourse(summary.course?.name ?? "");
        setCourseDraft(summary.course?.name ?? "");
        setDeckId(summary.deck_id ?? null);
        setDuration(summary.lecture?.duration_seconds ?? null);
        setLectureId(summary.lecture_id ?? null);
        setCreatedAt(summary.created_at ?? null);
        setFolders(summary.folders ?? []);
      })
      .catch((cause) => setLoadError(cause instanceof ApiError ? tx(cause.message) : "load-error"))
      .finally(() => setLoading(false));
    Promise.all([studentApi.folders(), studentApi.courses()])
      .then(([folderData, courseData]) => {
        setFolders(toList(folderData));
        setCourses(toList(courseData));
      })
      .catch(() => undefined);
  }, [id]);

  async function generateQuestions() {
    setQuestionsOpen(true);
    if (quizLoading) return;
    setQuizLoading(true);
    setQuizError("");
    try {
      // Reuse an already-created quiz so retries never hit the create endpoint again.
      let full = quizIdRef.current
        ? await studentApi.quiz(quizIdRef.current)
        : await studentApi.createQuiz({
            summary_id: id,
            title: fill(t.summaryEditor.practiceQuizTitle, { title }),
          });
      if (full?.id !== undefined && full?.id !== null) quizIdRef.current = full.id;
      setQuiz(full);

      // Generation may be queued — poll a few times with backoff instead of hammering.
      const delays = [3000, 5000, 8000, 12000];
      for (const delay of delays) {
        if (full.questions?.length) break;
        if (quizIdRef.current === null) break;
        await new Promise((resolve) => setTimeout(resolve, delay));
        try {
          full = await studentApi.quiz(quizIdRef.current);
          setQuiz(full);
        } catch (cause) {
          if (cause instanceof ApiError && cause.status === 429) continue;
          break;
        }
      }
      if (!(full.questions?.length ?? 0)) {
        setQuizError(t.summaryEditor.quizPending);
      }
    } catch (cause) {
      setQuizError(cause instanceof ApiError ? tx(cause.message) : t.summaryEditor.quizFailed);
    } finally {
      setQuizLoading(false);
    }
  }

  async function share() {
    try {
      const result = await studentApi.shareSummary(id);
      try {
        if (!navigator.clipboard) throw new Error("no-clipboard");
        await navigator.clipboard.writeText(result.share_url);
        toast.success(t.summaryEditor.shareCopied);
      } catch {
        // The link exists but the browser refused the clipboard: show it instead of a false
        // "share failed" or a false "copied".
        toast(result.share_url, { duration: 20000 });
      }
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.summaryEditor.shareFailed);
    }
  }
  async function deleteSummary() {
    if (!window.confirm(t.summaryEditor.deleteConfirm)) return;
    try {
      await studentApi.deleteSummary(id);
      navigate({ to: "/summaries" });
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.summaryEditor.deleteFailed);
    }
  }

  async function saveContent() {
    setSaving(true);
    try {
      const nextHtml = markdownToHtml(body);
      await studentApi.updateSummary(id, { content_markdown: body, content_html: nextHtml });
      setHtml(nextHtml);
      setInitialHtml(nextHtml);
      setDirty(false);
      setEditing(false);
      toast.success(t.summaryEditor.saved);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.summaryEditor.saveFailed);
    } finally {
      setSaving(false);
    }
  }

  async function saveFormatting() {
    const nextHtml = contentRef.current?.innerHTML ?? html;
    const nextMarkdown = htmlToMarkdown(nextHtml);
    setSaving(true);
    try {
      await studentApi.updateSummary(id, {
        content_html: nextHtml,
        content_markdown: nextMarkdown,
      });
      setHtml(nextHtml);
      setBody(nextMarkdown);
      setInitialHtml(nextHtml);
      setDirty(false);
      toast.success(t.summaryEditor.formattingSaved);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.summaryEditor.changesFailed);
    } finally {
      setSaving(false);
    }
  }

  function discardFormatting() {
    historyRef.current = { stack: [], index: -1 };
    setHtml(initialHtml);
    if (contentRef.current) {
      contentRef.current.innerHTML = initialHtml;
      appliedHtmlRef.current = initialHtml;
    }
    setDirty(false);
  }

  function beautifyContent() {
    const el = contentRef.current;
    if (!el || editing) return;
    const nextHtml = beautifyHtml(el.innerHTML, contentDir);
    commitHistory(nextHtml);
    el.innerHTML = nextHtml;
    appliedHtmlRef.current = nextHtml;
    setHtml(nextHtml);
    setDirty(true);
    toast.success(t.summaryEditor.beautified);
  }

  async function saveTitle() {
    if (!renameDraft.trim()) return;
    try {
      await studentApi.updateSummary(id, { title: renameDraft.trim() });
      setTitle(renameDraft.trim());
      setRenameOpen(false);
      toast.success(t.summaryEditor.renamed);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.summaryEditor.renameFailed);
    }
  }

  function onSelect() {
    if (editing) return;
    const sel = window.getSelection();
    const text = sel?.toString().trim();
    if (!sel || !text || text.length < 3 || !selectionInsideSummary(sel)) {
      selectionRangeRef.current = null;
      setSelection(null);
      return;
    }
    selectionRangeRef.current = sel.getRangeAt(0).cloneRange();
    setSelection({ text });
  }

  function onTouchSelectionEnd() {
    window.requestAnimationFrame(onSelect);
  }

  function suppressNativeSummaryMenu(event: React.SyntheticEvent<HTMLElement>) {
    if (!nativeMobileApp) return;
    if (!(event.target instanceof Node) || !contentRef.current?.contains(event.target)) return;
    event.preventDefault();
  }

  function suppressNativeSummaryClipboard(event: React.ClipboardEvent<HTMLDivElement>) {
    if (!nativeMobileApp) return;
    event.preventDefault();
  }

  function suppressNativeSummaryBeforeInput(event: React.FormEvent<HTMLDivElement>) {
    if (!nativeMobileApp) return;
    const inputType = (event.nativeEvent as InputEvent).inputType;
    if (inputType === "insertFromPaste" || inputType === "deleteByCut") event.preventDefault();
  }

  function selectionInsideSummary(sel: Selection) {
    const content = contentRef.current;
    if (!content || sel.rangeCount === 0) return false;
    return Boolean(
      sel.anchorNode &&
      sel.focusNode &&
      content.contains(sel.anchorNode) &&
      content.contains(sel.focusNode),
    );
  }

  function activeRange() {
    const sel = window.getSelection();
    if (sel && !sel.isCollapsed && selectionInsideSummary(sel)) {
      const range = sel.getRangeAt(0);
      selectionRangeRef.current = range.cloneRange();
      return range;
    }

    return selectionRangeRef.current?.cloneRange() ?? null;
  }

  /** Records the state after an edit so Undo/Redo can return to it (the pre-edit state is the baseline). */
  function commitHistory(nextHtml: string) {
    const h = historyRef.current;
    if (h.stack.length === 0) {
      h.stack.push(appliedHtmlRef.current ?? initialHtml ?? "");
      h.index = 0;
    }
    if (h.stack[h.index] === nextHtml) return;
    h.stack = h.stack.slice(0, h.index + 1);
    h.stack.push(nextHtml);
    if (h.stack.length > 100) h.stack.shift();
    h.index = h.stack.length - 1;
  }

  function restoreHistory(index: number) {
    const el = contentRef.current;
    const h = historyRef.current;
    if (!el || index < 0 || index >= h.stack.length) return;
    h.index = index;
    const snapshot = h.stack[index];
    el.innerHTML = snapshot;
    applyLanguageDirection(el, contentDir);
    appliedHtmlRef.current = el.innerHTML;
    setHtml(el.innerHTML);
    setDirty(el.innerHTML !== initialHtml);
    setSelection(null);
    selectionRangeRef.current = null;
    window.getSelection()?.removeAllRanges();
  }

  function finishFormatting() {
    const nextHtml = contentRef.current?.innerHTML ?? html;
    commitHistory(nextHtml);
    setHtml(nextHtml);
    setDirty(true);
    setSelection(null);
    selectionRangeRef.current = null;
    window.getSelection()?.removeAllRanges();
  }

  function wrapRange(tagName: "strong" | "em" | "u") {
    const range = activeRange();
    if (!range || range.collapsed) return;
    const node = document.createElement(tagName);
    try {
      range.surroundContents(node);
    } catch {
      node.appendChild(range.extractContents());
      range.insertNode(node);
    }
    finishFormatting();
  }

  function highlight(color?: string) {
    const range = activeRange();
    if (!range || range.collapsed) return;
    const existing = (
      (range.commonAncestorContainer.nodeType === Node.ELEMENT_NODE
        ? range.commonAncestorContainer
        : range.commonAncestorContainer.parentElement) as HTMLElement | null
    )?.closest("mark");

    // If the range is already highlighted and no specific new colour requested, remove it.
    if (existing && !color) {
      const text = document.createTextNode(existing.textContent ?? "");
      existing.replaceWith(text);
    } else {
      if (existing) {
        // Re-colour an existing mark in-place.
        existing.style.backgroundColor = color ?? "#fef08a";
      } else {
        const mark = document.createElement("mark");
        mark.style.backgroundColor = color ?? "#fef08a";
        try {
          range.surroundContents(mark);
        } catch {
          mark.appendChild(range.extractContents());
          range.insertNode(mark);
        }
      }
    }
    setHighlightPickerOpen(false);
    finishFormatting();
  }

  // CM-B4: Undo / redo via the browser's built-in command stack.
  function undo() {
    const h = historyRef.current;
    if (h.index > 0) restoreHistory(h.index - 1);
  }

  function redo() {
    const h = historyRef.current;
    if (h.index < h.stack.length - 1) restoreHistory(h.index + 1);
  }

  /**
   * Puts the caret at the end of the selected text (or where the selection was) so an inserted table,
   * formula or image goes after it instead of replacing it.
   */
  function placeCaretAfterSelection() {
    const el = contentRef.current;
    if (!el) return;
    el.focus();
    const range = selectionRangeRef.current;
    const sel = window.getSelection();
    if (range && sel) {
      sel.removeAllRanges();
      sel.addRange(range);
      sel.collapseToEnd();
    }
  }

  // CM-B4: Insert a 2-column, 3-row table at the caret.
  function insertTable() {
    const el = contentRef.current;
    if (!el) return;
    placeCaretAfterSelection();
    const tableHtml =
      `<table style="width:100%;border-collapse:collapse;margin:8px 0">` +
      `<tr>` +
      `<th style="border:1px solid #ccc;padding:6px;background:#f5f5f5">Header 1</th>` +
      `<th style="border:1px solid #ccc;padding:6px;background:#f5f5f5">Header 2</th>` +
      `</tr>` +
      `<tr>` +
      `<td style="border:1px solid #ccc;padding:6px">Cell</td>` +
      `<td style="border:1px solid #ccc;padding:6px">Cell</td>` +
      `</tr>` +
      `<tr>` +
      `<td style="border:1px solid #ccc;padding:6px">Cell</td>` +
      `<td style="border:1px solid #ccc;padding:6px">Cell</td>` +
      `</tr>` +
      `</table><p></p>`;
    document.execCommand("insertHTML", false, tableHtml);
    finishFormatting();
    setSelection(null);
  }

  // CM-B4: Insert a LaTeX math placeholder the student can edit.
  function insertMath() {
    const el = contentRef.current;
    if (!el) return;
    placeCaretAfterSelection();
    // Insert a $formula$ span so simplifyInlineMath will render it on reload.
    document.execCommand("insertHTML", false, `<span>$formula$</span>`);
    finishFormatting();
    setSelection(null);
  }

  // CM-B4: Image insertion — trigger a hidden file input, then upload.
  function triggerImageInsert() {
    imageInputRef.current?.click();
  }

  async function handleImageFileSelected(event: React.ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0];
    if (!file) return;

    // Reset input so the same file can be re-selected if needed.
    event.target.value = "";

    setUploadingImage(true);
    try {
      const result = await studentApi.uploadSummaryImage(id, file);
      const el = contentRef.current;
      if (!el) return;
      placeCaretAfterSelection();
      const imgHtml = `<img src="${result.url}" alt="${file.name.replace(/"/g, "")}" style="max-width:100%;height:auto" />`;
      document.execCommand("insertHTML", false, imgHtml);
      finishFormatting();
      setSelection(null);
    } catch {
      toast.error(t.summaryEditor.imageUploadFailed ?? "Image upload failed");
    } finally {
      setUploadingImage(false);
    }
  }

  function selectionBlocks(): HTMLElement[] {
    const root = contentRef.current;
    if (!root) return [];
    const range = activeRange();
    const blockSelector =
      "p, div, h1, h2, h3, h4, h5, h6, li, blockquote, section, article, pre, td";

    const toBlock = (node: Node | null): HTMLElement | null => {
      if (!node) return null;
      const el = node.nodeType === Node.ELEMENT_NODE ? (node as Element) : node.parentElement;
      if (!el) return null;
      const block = el.closest(blockSelector) as HTMLElement | null;
      return block && root.contains(block) ? block : null;
    };

    if (!range) return [root];

    const blocks = new Set<HTMLElement>();
    const start = toBlock(range.startContainer);
    const end = toBlock(range.endContainer);
    if (start) blocks.add(start);
    if (end) blocks.add(end);

    // Any block fully or partly covered by a multi-paragraph selection.
    root.querySelectorAll<HTMLElement>(blockSelector).forEach((el) => {
      if (el.querySelector(blockSelector)) return; // only leaf-most blocks
      if (range.intersectsNode(el)) blocks.add(el);
    });

    return blocks.size ? [...blocks] : [root];
  }

  function commitBlockStyle() {
    if (contentRef.current) {
      const next = contentRef.current.innerHTML;
      appliedHtmlRef.current = next;
      setHtml(next);
    }
    setDirty(true);
  }

  function setAlignment(align: "left" | "center" | "right" | "start") {
    // Apply an inline style instead of execCommand: browsers emit legacy
    // align="" attributes that the backend sanitizer drops on save.
    const blocks = selectionBlocks();
    if (!blocks.length) return;
    blocks.forEach((block) => {
      block.style.textAlign = align;
    });
    commitBlockStyle();
  }

  function setDirection(dir: "ltr" | "rtl") {
    const blocks = selectionBlocks();
    if (!blocks.length) return;
    blocks.forEach((block) => {
      block.setAttribute("dir", dir);
      block.style.direction = dir;
      block.style.textAlign = dir === "rtl" ? "right" : "left";
    });
    commitBlockStyle();
  }

  function format(command: string, value?: string) {
    if (nativeMobileApp) {
      if (command === "bold") wrapRange("strong");
      else if (command === "italic") wrapRange("em");
      else if (command === "underline") wrapRange("u");
      return;
    }

    document.execCommand("styleWithCSS", false, "false");
    document.execCommand(command, false, value);
    setDirty(true);
    // Refresh selection text for the fixed bottom toolbar.
    const sel = window.getSelection();
    if (!sel || sel.isCollapsed) {
      setSelection(null);
      return;
    }
    const text = sel.toString().trim();
    if (text) setSelection({ text });
  }

  function openAsk() {
    // Open the persistent panel instead of the old modal dialog.
    // If text is selected, pre-fill it and default to rewrite mode.
    const selectedText = selection?.text;
    setPanelPreselected(selectedText ?? undefined);
    setPanelOpen(true);
    setSelection(null);
    // Keep old dialog state in sync for sidebar "Ask again" buttons.
    setAskText(selectedText ?? "");
    setAskQuestion("");
    setAskAnswer("");
    setAskError("");
  }

  /**
   * Save what is in the editor right now. On failure the editor goes back to `previousHtml`, so the page never shows a
   * change that the server does not have (AI-4/AI-5: success is reported only after this resolves true).
   */
  async function persistEditor(previousHtml: string): Promise<boolean> {
    const el = contentRef.current;
    if (!el) return false;
    const nextHtml = el.innerHTML;
    const nextMarkdown = htmlToMarkdown(nextHtml);
    try {
      await studentApi.updateSummary(id, { content_html: nextHtml, content_markdown: nextMarkdown });
      setBody(nextMarkdown);
      setInitialHtml(nextHtml);
      setDirty(false);
      return true;
    } catch {
      el.innerHTML = previousHtml;
      applyLanguageDirection(el, contentDir);
      appliedHtmlRef.current = el.innerHTML;
      setHtml(el.innerHTML);
      return false;
    }
  }

  /** Apply a rewrite proposal from the AI panel to the selected passage ONLY, then save it. */
  async function applyRewrite(original: string, proposedText: string): Promise<ApplyResult> {
    const el = contentRef.current;
    if (!el) return { ok: false, reason: "save_failed" };
    // The proposal is model output (and can be steered by the document text): it is only ever text.
    const proposed = proposedText
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/\n/g, "<br>");
    const previousHtml = el.innerHTML;
    const escaped = escapeHtml(original).replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
    const replaced = previousHtml.replace(new RegExp(escaped), () => proposed);
    // No exact match: change NOTHING (never append text somewhere else) and say so.
    if (replaced === previousHtml) return { ok: false, reason: "not_found" };
    el.innerHTML = replaced;
    applyLanguageDirection(el, contentDir);
    commitHistory(el.innerHTML);
    appliedHtmlRef.current = el.innerHTML;
    setHtml(el.innerHTML);
    const saved = await persistEditor(previousHtml);
    return saved ? { ok: true } : { ok: false, reason: "save_failed" };
  }

  /** Insert a chart (an inline PNG) at the end of the summary and save it. */
  async function applyGraph(proposal: GraphProposal): Promise<ApplyResult> {
    const el = contentRef.current;
    if (!el) return { ok: false, reason: "save_failed" };
    const previousHtml = el.innerHTML;
    el.innerHTML = previousHtml + buildGraphHtml(proposal);
    applyLanguageDirection(el, contentDir);
    commitHistory(el.innerHTML);
    appliedHtmlRef.current = el.innerHTML;
    setHtml(el.innerHTML);
    const saved = await persistEditor(previousHtml);
    if (saved) toast.success(t.aiPanel?.graphInserted ?? "Graph inserted.");
    return saved ? { ok: true } : { ok: false, reason: "save_failed" };
  }

  // Loaded with the page, then kept in step locally as questions are asked or removed.
  useEffect(() => {
    setAiHistory(null);
    void loadAiHistory();
    // The loader only closes over `id` and `t`; re-running on `t` would refetch on a language switch.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id]);

  async function loadAiHistory() {
    setAiHistoryError("");
    // A malformed id (for example a sample card id) never reaches the API.
    if (!/^\d+$/.test(String(id))) {
      setAiHistory([]);
      return;
    }
    try {
      setAiHistory(await studentApi.aiHistory(id));
    } catch (cause) {
      setAiHistory([]);
      setAiHistoryError(
        cause instanceof ApiError ? tx(cause.message) : t.summaryEditor.aiHistoryLoadFailed,
      );
    }
  }

  async function removeAiHistory(entry: AiHistoryEntryDto) {
    try {
      await studentApi.deleteAiHistory(id, entry.id);
      setAiHistory((current) => (current ?? []).filter((row) => row.id !== entry.id));
      toast.success(t.summaryEditor.historyRemoved);
    } catch (cause) {
      toast.error(
        cause instanceof ApiError ? tx(cause.message) : t.summaryEditor.historyRemoveFailed,
      );
    }
  }

  async function submitAsk() {
    const question = askQuestion.trim();
    if (!question) return;
    setAsking(true);
    setAskError("");
    setAskAnswer("");
    try {
      const selection = askText || undefined;
      const result = await studentApi.askAi({
        question,
        summary_id: id,
        ...(selection ? { selection } : {}),
      });
      setAskAnswer(result.answer ?? "");
      // The server kept it; mirror that at the top of the list without a refetch.
      if (result.history_id) {
        setAiHistory((current) => [
          {
            id: result.history_id as number,
            question,
            selection: selection ?? null,
            answer: result.answer ?? "",
            action: "ask" as const,
            proposal: null,
            thread_id: null,
            created_at: new Date().toISOString(),
          },
          ...(current ?? []),
        ]);
      }
    } catch (cause) {
      setAskError(cause instanceof ApiError ? tx(cause.message) : t.summaryEditor.askFailed);
    } finally {
      setAsking(false);
    }
  }
  function openMove() {
    setMoveText(selection?.text ?? "");
    setMoved(null);
    setMoveOpen(true);
    setSelection(null);
  }
  async function moveTo(folderId: string | number) {
    try {
      const item = await studentApi.addFolderItem(folderId, {
        text: moveText,
        source: title,
        summary_id: id,
      });
      setFolders((folders) =>
        folders.map((folder) =>
          String(folder.id) === String(folderId)
            ? { ...folder, items: [...(folder.items ?? []), item] }
            : folder,
        ),
      );
      announceStudentDataChange("folders");
      setMoved(
        folders.find((folder) => String(folder.id) === String(folderId))?.name ??
          t.summaryEditor.folderFallback,
      );
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.summaryEditor.highlightFailed);
    }
  }
  async function addFolder() {
    if (!newFolder.trim()) return;
    try {
      const folder = await studentApi.createFolder(newFolder.trim());
      setFolders((folders) => [...folders, folder]);
      setNewFolder("");
      announceStudentDataChange("folders");
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.summaryEditor.folderFailed);
    }
  }

  const keyPoints = body
    .split("\n")
    .map((line) => line.trim())
    .filter((line) => /^[-*]\s+/.test(line))
    .map((line) => line.replace(/^[-*]\s+/, ""))
    .slice(0, 8);

  return (
    <AppShell
      title={t.summaryEditor.title}
      activeLabel="Study"
      action={
        <div className="flex items-center gap-2">
          <Button
            variant="ghost"
            size="icon"
            onClick={() => void share()}
            title={t.summaryEditor.share}
          >
            <Share2 className="h-5 w-5" />
          </Button>
          <Button
            variant="hero"
            size="sm"
            className="gap-1.5"
            onClick={() =>
              void apiDownload(`/summaries/${id}/pdf`, `${title}.pdf`).catch(() =>
                toast.error(t.summaryEditor.pdfFailed),
              )
            }
          >
            <Download className="h-4 w-4" />{" "}
            <span className="hidden sm:inline">{t.summaryEditor.downloadPdf}</span>
          </Button>
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <Button variant="ghost" size="icon" title={t.summaryEditor.moreActions}>
                <MoreVertical className="h-5 w-5" />
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
              <DropdownMenuItem
                onSelect={() => {
                  setRenameDraft(title);
                  setRenameOpen(true);
                }}
              >
                <Pencil className="h-4 w-4" /> {t.summaryEditor.rename}
              </DropdownMenuItem>
              <DropdownMenuItem
                onSelect={() => {
                  setCourseDraft(String(courses.find((item) => item.name === course)?.id ?? ""));
                  setMoveCourseOpen(true);
                }}
              >
                <FolderInput className="h-4 w-4" /> {t.summaryEditor.moveToCourse}
              </DropdownMenuItem>
              <DropdownMenuItem
                onSelect={() => {
                  setMoveText(title);
                  setMoved(null);
                  setMoveOpen(true);
                }}
              >
                <FolderPlus className="h-4 w-4" /> {t.summaryEditor.moveToFolder}
              </DropdownMenuItem>
              <DropdownMenuItem onSelect={() => void share()}>
                <Share2 className="h-4 w-4" /> {t.summaryEditor.shareLink}
              </DropdownMenuItem>
              <DropdownMenuSeparator />
              <DropdownMenuItem
                onSelect={() => void deleteSummary()}
                className="text-destructive focus:text-destructive"
              >
                <Trash2 className="h-4 w-4" /> {t.summaryEditor.delete}
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
        </div>
      }
    >
      <div className="mx-auto max-w-4xl">
        <Link
          to="/summaries"
          className="mb-4 inline-flex items-center gap-1.5 text-sm font-medium text-muted-foreground hover:text-foreground"
        >
          <ArrowLeft className="h-4 w-4 rtl:rotate-180" /> {t.summaryEditor.backToSummaries}
        </Link>

        {loading && (
          <div className="grid min-h-64 place-items-center text-sm text-muted-foreground">
            {t.summaryEditor.loading}
          </div>
        )}
        {loadError && (
          <div
            role="alert"
            className="mb-4 rounded-lg border border-destructive/30 p-4 text-sm text-destructive"
          >
            {loadError === "load-error" ? t.summaryEditor.loadFailed : loadError}
          </div>
        )}
        {/* Header */}
        <div className="mb-6 overflow-hidden rounded-2xl bg-gradient-hero p-6">
          <div className="flex flex-wrap items-center gap-2">
            <Badge className="bg-gradient-brand text-primary-foreground">
              {course || t.shell.general}
            </Badge>
            {duration !== null && (
              <Badge variant="secondary">
                {fill(t.summaryEditor.lectureMinutes, { count: Math.round(duration / 60) })}
              </Badge>
            )}
            {createdAt && (
              <Badge variant="secondary">
                {new Date(createdAt).toLocaleDateString(dateOnlyLocale())}
              </Badge>
            )}
          </div>
          <h1 className="mt-3 font-display text-3xl font-extrabold">{title}</h1>
          <p className="mt-2 max-w-2xl text-muted-foreground">{t.summaryEditor.heroBody}</p>
          <div className="mt-4 flex flex-wrap gap-2">
            <Button variant="brand" size="sm" onClick={() => void generateQuestions()}>
              <HelpCircle className="h-4 w-4" /> {t.summaryEditor.generateQuestions}
            </Button>
            <Button asChild variant="soft" size="sm">
              <Link
                to="/study"
                search={{ deck: deckId ? String(deckId) : undefined, tab: "flashcards" }}
              >
                <Layers className="h-4 w-4" /> {t.summaryEditor.flashcards}
              </Link>
            </Button>
            <Button
              variant="soft"
              size="sm"
              onClick={() => {
                setPanelPreselected(undefined);
                setPanelOpen(true);
              }}
            >
              <Sparkles className="h-4 w-4" /> {t.summaryEditor.askAi}
            </Button>
            <Button
              variant="soft"
              size="sm"
              onClick={() =>
                void apiDownload(`/summaries/${id}/pdf`, `${title}.pdf`).catch(() =>
                  toast.error(t.summaryEditor.pdfFailed),
                )
              }
            >
              <Download className="h-4 w-4" /> {t.summaryEditor.downloadPdf}
            </Button>
          </div>

          <Separator className="my-4" />
          <div className="flex flex-wrap gap-2">
            <Button
              variant="outline"
              size="sm"
              onClick={() => {
                setRenameDraft(title);
                setRenameOpen(true);
              }}
            >
              <Pencil className="h-4 w-4" /> {t.summaryEditor.rename}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => {
                setCourseDraft(String(courses.find((item) => item.name === course)?.id ?? ""));
                setMoveCourseOpen(true);
              }}
            >
              <FolderInput className="h-4 w-4" /> {t.summaryEditor.moveToCourse}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => {
                setMoveText(title);
                setMoved(null);
                setMoveOpen(true);
              }}
            >
              <FolderPlus className="h-4 w-4" /> {t.summaryEditor.moveToFolder}
            </Button>
            <Button variant="outline" size="sm" onClick={() => void share()}>
              <Share2 className="h-4 w-4" /> {t.summaryEditor.share}
            </Button>
            <Button
              variant="outline"
              size="sm"
              onClick={() => void deleteSummary()}
              className="text-destructive hover:text-destructive"
            >
              <Trash2 className="h-4 w-4" /> {t.summaryEditor.delete}
            </Button>
          </div>
        </div>

        <div className="grid min-w-0 gap-6 lg:grid-cols-3">
          {/* Main content */}
          <div className="min-w-0 lg:col-span-2">
            <Tabs defaultValue="summary">
              <TabsList>
                <TabsTrigger value="summary">
                  <BookOpen className="h-4 w-4" /> {t.summaryEditor.tabSummary}
                </TabsTrigger>
                <TabsTrigger value="keypoints">
                  <ListChecks className="h-4 w-4" /> {t.summaryEditor.tabKeyPoints}
                </TabsTrigger>
              </TabsList>

              <TabsContent value="summary" className="mt-4">
                <Card className="border-border/70 p-4 shadow-soft sm:p-6">
                  <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                    <h3 className="font-bold">{t.summaryEditor.aiSummary}</h3>
                    {editing ? (
                      <Button
                        variant="brand"
                        size="sm"
                        disabled={saving}
                        onClick={() => void saveContent()}
                      >
                        <Save className="h-4 w-4" />{" "}
                        {saving ? t.summaryEditor.saving : t.summaryEditor.save}
                      </Button>
                    ) : (
                      <div className="flex flex-wrap items-center gap-2">
                        {dirty && (
                          <Button variant="ghost" size="sm" onClick={discardFormatting}>
                            {t.summaryEditor.discard}
                          </Button>
                        )}
                        {/* Undo / Redo stay reachable without a text selection */}
                        <Button
                          variant="ghost"
                          size="icon"
                          className="h-8 w-8"
                          title={t.summaryEditorB8.undo}
                          aria-label={t.summaryEditorB8.undo}
                          data-testid="summary-undo"
                          disabled={saving || historyRef.current.index <= 0}
                          onClick={undo}
                        >
                          <Undo2 className="h-4 w-4" />
                        </Button>
                        <Button
                          variant="ghost"
                          size="icon"
                          className="h-8 w-8"
                          title={t.summaryEditorB8.redo}
                          aria-label={t.summaryEditorB8.redo}
                          data-testid="summary-redo"
                          disabled={
                            saving ||
                            historyRef.current.index >= historyRef.current.stack.length - 1
                          }
                          onClick={redo}
                        >
                          <Redo2 className="h-4 w-4" />
                        </Button>
                        <Button
                          variant="outline"
                          size="sm"
                          disabled={saving || editing}
                          onClick={beautifyContent}
                          title={t.summaryEditor.beautifyHint}
                          data-testid="summary-beautify"
                        >
                          <Eraser className="h-4 w-4" /> {t.summaryEditor.beautify}
                        </Button>
                        <Button
                          variant={dirty ? "brand" : "outline"}
                          size="sm"
                          disabled={saving || !dirty}
                          onClick={() => void saveFormatting()}
                        >
                          <Save className="h-4 w-4" />{" "}
                          {saving
                            ? t.summaryEditor.saving
                            : dirty
                              ? t.summaryEditor.saveChanges
                              : t.summaryEditor.savedLabel}
                        </Button>
                        <Button variant="outline" size="sm" onClick={() => setEditing(true)}>
                          <Edit3 className="h-4 w-4" /> {t.summaryEditor.editText}
                        </Button>
                      </div>
                    )}
                  </div>
                  {editing ? (
                    <Textarea
                      value={body}
                      dir={contentDir}
                      onChange={(e) => setBody(e.target.value)}
                      className="min-h-[420px] font-mono text-sm leading-relaxed"
                    />
                  ) : (
                    <>
                      <div className="relative" ref={wrapperRef}>
                        {!selection && (
                          <p className="mb-3 flex items-center gap-1.5 text-xs text-muted-foreground">
                            <Sparkles className="h-3.5 w-3.5" /> {t.summaryEditor.tip}
                          </p>
                        )}
                        {audioUrl && (
                          <audio
                            ref={audioRef}
                            data-testid="summary-audio"
                            className="sticky top-16 z-20 mb-3 w-full"
                            src={audioUrl}
                            controls
                            preload="metadata"
                            onLoadedMetadata={() => {
                              if (pendingSeek.current != null && audioRef.current) {
                                audioRef.current.currentTime = pendingSeek.current;
                                void audioRef.current.play().catch(() => undefined);
                                pendingSeek.current = null;
                              }
                            }}
                          />
                        )}
                        <div
                          ref={contentRef}
                          dir={contentDir}
                          style={{ textAlign: contentDir === "rtl" ? "right" : undefined }}
                          onClickCapture={(e) => {
                            const a = (e.target as HTMLElement).closest?.('a[href^="#t="]');
                            if (!a || editing) return;
                            e.preventDefault();
                            const s = Number((a.getAttribute("href") ?? "").slice(3));
                            if (Number.isFinite(s) && s >= 0) void seekTo(s);
                          }}
                          onMouseUp={onSelect}
                          onTouchEnd={onTouchSelectionEnd}
                          onKeyUp={onSelect}
                          onContextMenu={suppressNativeSummaryMenu}
                          onCopy={suppressNativeSummaryClipboard}
                          onCut={suppressNativeSummaryClipboard}
                          onPaste={suppressNativeSummaryClipboard}
                          onBeforeInput={suppressNativeSummaryBeforeInput}
                          onInput={() => {
                            setDirty(true);
                            setHtml(contentRef.current?.innerHTML ?? "");
                          }}
                          contentEditable={!nativeMobileApp}
                          suppressContentEditableWarning
                          className={cn(
                            "relative space-y-3 break-words rounded-lg text-sm leading-relaxed text-foreground/90 outline-none selection:bg-primary/20 focus-visible:ring-2 focus-visible:ring-primary/30 [&_h3]:font-display [&_h3]:text-lg [&_h3]:font-extrabold [&_h4]:pt-2 [&_h4]:font-display [&_h4]:text-base [&_h4]:font-bold [&_mark]:rounded [&_mark]:bg-primary/30 [&_mark]:px-0.5 [&_mark]:text-foreground [&_table]:mt-2 [&_table]:max-w-full [&_table]:w-full [&_table]:table-fixed [&_table]:border-collapse [&_td]:break-words [&_td]:border [&_td]:p-1.5 [&_td]:align-top [&_th]:break-words [&_th]:border [&_th]:p-1.5 [&_img]:max-w-full [&_img]:h-auto [&_video]:max-w-full [&_iframe]:max-w-full [&_pre]:max-w-full [&_pre]:whitespace-pre-wrap [&_pre]:break-words [&_blockquote]:max-w-full [&_ul]:ps-5 [&_ol]:ps-5",
                            nativeMobileApp && "talimi-summary-native-menu-suppressed",
                          )}
                        />
                      </div>

                      {selection && (
                        <div
                          className="fixed inset-x-0 bottom-0 z-50 overflow-x-auto overscroll-x-contain border-t border-border bg-background/95 px-2 py-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] shadow-2xl [scrollbar-width:none] touch-pan-x backdrop-blur-xl [&::-webkit-scrollbar]:hidden sm:px-4"
                          onMouseDown={(e) => e.preventDefault()}
                        >
                          <div className="mx-auto flex w-max min-w-max items-center gap-2 sm:gap-3">
                            {/* Undo / Redo — CM-B4 */}
                            <div className="flex items-center gap-0.5">
                              <Button
                                variant="ghost"
                                size="icon"
                                className="h-10 w-10"
                                title={t.summaryEditorB8.undo}
                                aria-label={t.summaryEditorB8.undo}
                                onClick={undo}
                              >
                                <Undo2 className="h-5 w-5" />
                              </Button>
                              <Button
                                variant="ghost"
                                size="icon"
                                className="h-10 w-10"
                                title={t.summaryEditorB8.redo}
                                aria-label={t.summaryEditorB8.redo}
                                onClick={redo}
                              >
                                <Redo2 className="h-5 w-5" />
                              </Button>
                            </div>
                            <Separator orientation="vertical" className="h-6" />
                            {/* Bold / Italic / Underline */}
                            <div className="flex items-center gap-0.5 sm:gap-1">
                              <Button
                                variant="ghost"
                                size="icon"
                                className="h-10 w-10"
                                title={t.summaryEditor.bold}
                                onClick={() => format("bold")}
                              >
                                <Bold className="h-5 w-5" />
                              </Button>
                              <Button
                                variant="ghost"
                                size="icon"
                                className="h-10 w-10"
                                title={t.summaryEditor.italic}
                                onClick={() => format("italic")}
                              >
                                <Italic className="h-5 w-5" />
                              </Button>
                              <Button
                                variant="ghost"
                                size="icon"
                                className="h-10 w-10"
                                title={t.summaryEditor.underline}
                                onClick={() => format("underline")}
                              >
                                <Underline className="h-5 w-5" />
                              </Button>
                              {/* CM-B4: Multi-colour highlight picker */}
                              <div className="relative">
                                <div className="flex items-center">
                                  <Button
                                    variant="ghost"
                                    size="icon"
                                    className="h-10 w-8 rounded-e-none"
                                    title={t.summaryEditor.highlight}
                                    onClick={() => highlight()}
                                  >
                                    <Highlighter className="h-5 w-5" />
                                  </Button>
                                  <Button
                                    variant="ghost"
                                    size="icon"
                                    className="h-10 w-6 rounded-s-none px-0"
                                    title="Highlight colour"
                                    onClick={() => setHighlightPickerOpen((o) => !o)}
                                  >
                                    <ChevronDown className="h-3 w-3" />
                                  </Button>
                                </div>
                                {highlightPickerOpen && (
                                  <div className="absolute bottom-full mb-1 start-0 flex gap-1 rounded-lg border border-border bg-background p-1.5 shadow-lg">
                                    {HIGHLIGHT_COLORS.map((c) => (
                                      <button
                                        key={c.value}
                                        className={cn(
                                          "h-6 w-6 rounded-full border border-border",
                                          c.className,
                                        )}
                                        title={c.label}
                                        onMouseDown={(e) => {
                                          e.preventDefault();
                                          highlight(c.value);
                                        }}
                                      />
                                    ))}
                                  </div>
                                )}
                              </div>
                            </div>
                            <Separator orientation="vertical" className="h-6" />
                            {/* Alignment */}
                            <div className="flex items-center gap-0.5 sm:gap-1">
                              <Button
                                variant="ghost"
                                size="icon"
                                className="h-10 w-10"
                                title={t.summaryEditor.alignLeft}
                                onClick={() => setAlignment("left")}
                              >
                                <AlignLeft className="h-5 w-5" />
                              </Button>
                              <Button
                                variant="ghost"
                                size="icon"
                                className="h-10 w-10"
                                title={t.summaryEditor.alignCenter}
                                onClick={() => setAlignment("center")}
                              >
                                <AlignCenter className="h-5 w-5" />
                              </Button>
                              <Button
                                variant="ghost"
                                size="icon"
                                className="h-10 w-10"
                                title={t.summaryEditor.alignRight}
                                onClick={() => setAlignment("right")}
                              >
                                <AlignRight className="h-5 w-5" />
                              </Button>
                            </div>
                            <Separator orientation="vertical" className="h-6" />
                            {/* Direction */}
                            <div className="flex items-center gap-0.5 sm:gap-1">
                              <Button
                                variant="ghost"
                                size="icon"
                                className="h-10 w-10"
                                title={t.summaryEditor.ltr}
                                onClick={() => setDirection("ltr")}
                              >
                                <PilcrowRight className="h-5 w-5" />
                              </Button>
                              <Button
                                variant="ghost"
                                size="icon"
                                className="h-10 w-10"
                                title={t.summaryEditor.rtl}
                                onClick={() => setDirection("rtl")}
                              >
                                <PilcrowLeft className="h-5 w-5" />
                              </Button>
                            </div>
                            <Separator orientation="vertical" className="h-6" />
                            {/* CM-B4: Insert table / image / math */}
                            <div className="flex items-center gap-0.5 sm:gap-1">
                              <Button
                                variant="ghost"
                                size="icon"
                                className="h-10 w-10"
                                title="Insert table"
                                onClick={insertTable}
                              >
                                <Table className="h-5 w-5" />
                              </Button>
                              <Button
                                variant="ghost"
                                size="icon"
                                className="h-10 w-10"
                                title={uploadingImage ? "Uploading…" : "Insert image"}
                                disabled={uploadingImage}
                                onClick={triggerImageInsert}
                              >
                                <ImagePlus className="h-5 w-5" />
                              </Button>
                              <Button
                                variant="ghost"
                                size="icon"
                                className="h-10 w-10"
                                title="Insert math formula ($…$)"
                                onClick={insertMath}
                              >
                                <FunctionSquare className="h-5 w-5" />
                              </Button>
                            </div>
                            <Separator orientation="vertical" className="h-6" />
                            {/* Ask AI / Move / Done */}
                            <div className="flex items-center gap-1">
                              <Button
                                variant="ghost"
                                size="sm"
                                className="h-10 gap-1.5"
                                data-testid="selection-ask"
                                onClick={() => openSelectionAction("ask", selection?.text)}
                              >
                                <Bot className="h-4 w-4" /> {t.aiPanel.askAboutThis}
                              </Button>
                              <Button
                                variant="ghost"
                                size="sm"
                                className="h-10 gap-1.5"
                                data-testid="selection-change"
                                onClick={() => openSelectionAction("rewrite", selection?.text)}
                              >
                                <Wand2 className="h-4 w-4" /> {t.aiPanel.changeThis}
                              </Button>
                              {([
                                ["quickSimplify", "Simplify this passage."],
                                ["quickShorten", "Shorten this passage."],
                                ["quickTranslate", "Translate this passage."],
                                ["quickFix", "Fix mistakes in this passage."],
                              ] as const).map(([key, instruction]) => (
                                <Button
                                  key={key}
                                  variant="ghost"
                                  size="sm"
                                  className="h-10"
                                  onClick={() => openSelectionAction("rewrite", selection?.text, instruction)}
                                >
                                  {t.aiPanel[key]}
                                </Button>
                              ))}
                              <Button
                                variant="ghost"
                                size="sm"
                                className="h-10 gap-1.5"
                                data-testid="selection-visual"
                                onClick={() => openSelectionAction("graph", selection?.text)}
                              >
                                <BarChart3 className="h-4 w-4" /> {t.aiPanel.createVisual}
                              </Button>
                              <Button
                                variant="ghost"
                                size="sm"
                                className="h-10 gap-1.5"
                                onClick={openMove}
                              >
                                <FolderInput className="h-4 w-4" /> {t.summaryEditor.move}
                              </Button>
                              <Button
                                variant="outline"
                                size="sm"
                                className="h-10 gap-1.5"
                                title={t.summaryEditor.done}
                                onClick={finishFormatting}
                              >
                                <Check className="h-4 w-4" /> {t.summaryEditor.done}
                              </Button>
                            </div>
                          </div>
                        </div>
                      )}
                      {/* CM-B4: Hidden file input for image upload */}
                      <input
                        ref={imageInputRef}
                        type="file"
                        accept="image/jpeg,image/png,image/gif,image/webp"
                        className="hidden"
                        onChange={handleImageFileSelected}
                      />
                    </>
                  )}
                </Card>
              </TabsContent>

              <TabsContent value="keypoints" className="mt-4">
                <Card className="border-border/70 p-4 shadow-soft sm:p-6">
                  <h3 className="mb-4 font-bold">{t.summaryEditor.keyTakeaways}</h3>
                  <ul className="space-y-3">
                    {keyPoints.map((k, i) => (
                      <li key={i} className="flex items-start gap-3">
                        <span className="mt-0.5 grid h-6 w-6 shrink-0 place-items-center rounded-full bg-secondary text-xs font-bold text-primary">
                          {i + 1}
                        </span>
                        <span className="text-sm leading-relaxed">{k}</span>
                      </li>
                    ))}
                    {keyPoints.length === 0 && (
                      <li className="text-sm text-muted-foreground">
                        {t.summaryEditor.noKeyPoints}
                      </li>
                    )}
                  </ul>
                </Card>
              </TabsContent>
            </Tabs>
          </div>

          {/* Sidebar */}
          <div className="space-y-6 lg:sticky lg:top-20 lg:max-h-[calc(100vh-6rem)] lg:self-start lg:overflow-y-auto">
            {/* AI Chat Panel toggle card */}
            <Card className="border-border/70 bg-gradient-hero p-5 shadow-soft">
              <Bot className="h-6 w-6 text-primary" />
              <h3 className="mt-2 font-bold">{t.aiPanel?.title ?? t.summaryEditor.askAi}</h3>
              <p className="mt-1 text-sm text-muted-foreground">
                {t.aiPanel?.emptyState ?? "Ask anything about this summary."}
              </p>
              <Button
                variant={panelOpen ? "outline" : "brand"}
                size="sm"
                className="mt-4 w-full"
                onClick={() => {
                  if (panelOpen) {
                    setPanelOpen(false);
                  } else {
                    setPanelPreselected(undefined);
                    setPanelOpen(true);
                  }
                }}
              >
                <Sparkles className="h-4 w-4" />
                {panelOpen
                  ? (t.aiPanel?.closePanel ?? "Close AI Chat")
                  : (t.aiPanel?.openPanel ?? "Open AI Chat")}
              </Button>
            </Card>

            <Card className="border-border/70 bg-gradient-hero p-5 shadow-soft">
              <Sparkles className="h-6 w-6 text-primary" />
              <h3 className="mt-2 font-bold">{t.summaryEditor.quizCardTitle}</h3>
              <p className="mt-1 text-sm text-muted-foreground">{t.summaryEditor.quizCardBody}</p>
              <Button
                variant="brand"
                size="sm"
                className="mt-4 w-full"
                onClick={() => void generateQuestions()}
              >
                <Check className="h-4 w-4" /> {t.summaryEditor.generateQuestions}
              </Button>
            </Card>

            <ShareByUsername summaryId={Number(id)} />

            {/* Everything asked about this summary through Ask AI, newest first. */}
            <Card className="border-border/70 p-5 shadow-soft">
              <div className="flex items-center justify-between gap-2">
                <h3 className="flex items-center gap-2 font-bold">
                  <History className="h-5 w-5 text-primary" /> {t.summaryEditor.aiHistory}
                </h3>
                {aiHistory && aiHistory.length > 0 && (
                  <Badge variant="secondary">{aiHistory.length}</Badge>
                )}
              </div>
              <p className="mt-1 text-sm text-muted-foreground">{t.summaryEditor.aiHistoryHint}</p>

              <div className="mt-4 max-h-[60vh] space-y-3 overflow-y-auto pe-1">
                {aiHistoryError && <p className="text-sm text-destructive">{aiHistoryError}</p>}
                {aiHistory === null && !aiHistoryError && (
                  <p className="text-sm text-muted-foreground">{t.summaryEditor.thinking}</p>
                )}
                {aiHistory !== null && aiHistory.length === 0 && !aiHistoryError && (
                  <div className="rounded-xl border border-dashed border-border p-4 text-center text-sm text-muted-foreground">
                    {t.summaryEditor.noAiHistory}
                  </div>
                )}
                {(aiHistory ?? []).map((entry) => (
                  <article
                    key={entry.id}
                    dir="auto"
                    className="rounded-xl bg-secondary/50 p-3 text-start text-sm"
                  >
                    <div className="flex items-start justify-between gap-2">
                      <p className="font-semibold">{entry.question}</p>
                      <Button
                        variant="ghost"
                        size="icon"
                        className="h-7 w-7 shrink-0 text-muted-foreground hover:text-destructive"
                        aria-label={t.summaryEditor.removeFromHistory}
                        title={t.summaryEditor.removeFromHistory}
                        onClick={() => void removeAiHistory(entry)}
                      >
                        <Trash2 className="h-3.5 w-3.5" />
                      </Button>
                    </div>
                    {entry.selection && (
                      <p className="mt-1 border-s-2 border-primary/40 ps-2 text-xs italic text-muted-foreground">
                        {fill(t.summaryEditor.aboutPassage, {
                          text:
                            entry.selection.length > 120
                              ? `${entry.selection.slice(0, 120)}…`
                              : entry.selection,
                        })}
                      </p>
                    )}
                    <SafeMarkdown text={entry.answer} className="mt-2 text-foreground/90" />
                    <div className="mt-2 flex items-center justify-between gap-2">
                      <span className="text-[11px] text-muted-foreground">
                        {entry.created_at
                          ? new Date(entry.created_at).toLocaleString(dateLocale(), {
                              dateStyle: "medium",
                              timeStyle: "short",
                            })
                          : ""}
                      </span>
                      <Button
                        variant="ghost"
                        size="sm"
                        className="h-7 gap-1 px-2 text-xs"
                        onClick={() => {
                          setAskText(entry.selection ?? "");
                          setAskQuestion(entry.question);
                          setAskAnswer("");
                          setAskError("");
                          setAskOpen(true);
                        }}
                      >
                        <Sparkles className="h-3.5 w-3.5" /> {t.summaryEditor.askAgain}
                      </Button>
                    </div>
                  </article>
                ))}
              </div>
            </Card>
          </div>
        </div>
      </div>

      {/* STUDENT-AI-1: on phones the sidebar sits below the text, so the actions are pinned above the tab bar. */}
      <div
        data-testid="summary-mobile-actions"
        className="fixed inset-x-0 bottom-16 z-40 flex gap-2 border-t border-border bg-background/95 p-2 backdrop-blur-xl lg:hidden"
      >
        <Button
          variant="brand"
          size="sm"
          className="h-auto min-h-9 flex-1 whitespace-normal py-2"
          onClick={() => {
            setPanelPreselected(undefined);
            setPanelOpen(true);
          }}
        >
          <Bot className="h-4 w-4" /> {t.summaryEditor.askAi}
        </Button>
        <Button
          variant="outline"
          size="sm"
          className="h-auto min-h-9 flex-1 whitespace-normal py-2"
          onClick={() => void generateQuestions()}
        >
          <Check className="h-4 w-4" /> {t.summaryEditor.generateQuestions}
        </Button>
      </div>

      {/* Persistent AI chat panel (CM-B3) */}
      <AskAiPanel
        summaryId={id}
        open={panelOpen}
        onClose={() => setPanelOpen(false)}
        onApplyRewrite={applyRewrite}
        onApplyGraph={applyGraph}
        onTitleChanged={setTitle}
        preselectedText={panelPreselected}
        preselectedMode={panelMode}
        preselectedNonce={panelNonce}
        preselectedInstruction={panelInstruction}
      />

      {/* Ask AI dialog — kept for backward compat (sidebar "Ask again" links redirect to panel) */}
      <Dialog open={askOpen} onOpenChange={setAskOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle className="flex items-center gap-2">
              <Bot className="h-5 w-5 text-primary" /> {t.summaryEditor.askAi}
            </DialogTitle>
            <DialogDescription>{t.summaryEditor.askDescription}</DialogDescription>
          </DialogHeader>
          {askText && (
            <blockquote className="rounded-lg border-s-2 border-primary bg-secondary/50 p-3 text-sm italic text-muted-foreground">
              "{askText}"
            </blockquote>
          )}
          <Textarea
            value={askQuestion}
            onChange={(event) => setAskQuestion(event.target.value)}
            placeholder={t.summaryEditor.askPlaceholder}
            className="min-h-[80px]"
          />
          {askError && (
            <p className="rounded-lg bg-destructive/10 p-3 text-sm text-destructive" role="alert">
              {askError}
            </p>
          )}
          {(asking || askAnswer) && (
            <div className="max-h-[40vh] overflow-y-auto rounded-lg bg-secondary/50 p-3 text-sm">
              <p className="mb-1 flex items-center gap-1.5 font-semibold">
                <Sparkles className="h-4 w-4 text-primary" /> {t.summaryEditor.aiAnswer}
              </p>
              {asking ? (
                <p className="text-muted-foreground">{t.summaryEditor.thinking}</p>
              ) : (
                <p className="whitespace-pre-wrap text-muted-foreground">{askAnswer}</p>
              )}
            </div>
          )}
          <DialogFooter>
            <Button variant="outline" onClick={() => setAskOpen(false)}>
              {t.summaryEditor.close}
            </Button>
            <Button
              variant="brand"
              disabled={asking || !askQuestion.trim()}
              onClick={() => void submitAsk()}
            >
              {asking ? t.summaryEditor.asking : t.summaryEditor.ask}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Move to folder dialog */}
      <Dialog open={moveOpen} onOpenChange={setMoveOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle className="flex items-center gap-2">
              <FolderInput className="h-5 w-5 text-primary" /> {t.summaryEditor.moveToFolder}
            </DialogTitle>
            <DialogDescription>{t.summaryEditor.moveFolderDescription}</DialogDescription>
          </DialogHeader>
          <blockquote className="rounded-lg border-s-2 border-primary bg-secondary/50 p-3 text-sm italic text-muted-foreground">
            "{moveText}"
          </blockquote>
          {moved ? (
            <div className="flex items-center gap-2 rounded-lg bg-success/10 p-3 text-sm text-success">
              <Check className="h-4 w-4" /> {fill(t.summaryEditor.savedTo, { folder: moved })}{" "}
              <Link to="/folders" className="font-semibold underline">
                {t.summaryEditor.viewFolders}
              </Link>
            </div>
          ) : (
            <>
              <div className="grid gap-2">
                {folders.map((f) => (
                  <button
                    key={f.id}
                    onClick={() => void moveTo(f.id)}
                    className="flex items-center gap-3 rounded-lg border border-border p-3 text-start text-sm transition-colors hover:border-primary hover:bg-secondary/40"
                  >
                    <span
                      className={`grid h-8 w-8 place-items-center rounded-lg ${f.color} text-primary-foreground`}
                    >
                      <FolderInput className="h-4 w-4" />
                    </span>
                    <span className="flex-1 font-medium">{f.name}</span>
                    <span className="text-xs text-muted-foreground">
                      {f.items_count ?? f.items?.length ?? 0}
                    </span>
                  </button>
                ))}
              </div>
              <div className="flex items-center gap-2">
                <input
                  value={newFolder}
                  onChange={(e) => setNewFolder(e.target.value)}
                  placeholder={t.summaryEditor.newFolderPlaceholder}
                  className="h-9 flex-1 rounded-lg border border-border bg-background px-3 text-sm"
                />
                <Button variant="outline" size="sm" onClick={() => void addFolder()}>
                  <FolderPlus className="h-4 w-4" /> {t.summaryEditor.add}
                </Button>
              </div>
            </>
          )}
        </DialogContent>
      </Dialog>

      {/* Generate questions dialog */}
      <Dialog open={questionsOpen} onOpenChange={setQuestionsOpen}>
        <DialogContent className="max-w-lg max-h-[85vh] flex flex-col">
          <DialogHeader className="shrink-0">
            <DialogTitle className="flex items-center gap-2">
              <HelpCircle className="h-5 w-5 text-primary" /> {t.summaryEditor.generatedQuestions}
            </DialogTitle>
            <DialogDescription>{t.summaryEditor.generatedDescription}</DialogDescription>
          </DialogHeader>
          <div className="space-y-3 overflow-y-auto pe-1 max-h-[55vh]">
            {quizLoading && (
              <div className="grid min-h-32 place-items-center text-sm text-muted-foreground">
                {t.summaryEditor.generating}
              </div>
            )}
            {!quizLoading && quizError && (
              <div
                role="alert"
                className="rounded-lg border border-destructive/30 p-4 text-sm text-destructive"
              >
                {quizError}
              </div>
            )}
            {!quizLoading &&
              !quizError &&
              (quiz?.questions ?? []).map((item, i) => (
                <Card
                  key={item.id ?? i}
                  className="flex items-start gap-3 border-border/70 p-4 shadow-soft"
                >
                  <span className="mt-0.5 grid h-6 w-6 shrink-0 place-items-center rounded-full bg-secondary text-xs font-bold text-primary">
                    {i + 1}
                  </span>
                  <div className="min-w-0 flex-1">
                    <p className="text-sm font-medium leading-relaxed">{item.question}</p>
                    {item.options?.length ? (
                      <ul className="mt-2 space-y-1">
                        {item.options.map((option, oi) => (
                          <li key={oi} className="text-sm text-muted-foreground">
                            <span className="font-semibold text-foreground">
                              {String.fromCharCode(65 + oi)}.
                            </span>{" "}
                            {option}
                          </li>
                        ))}
                      </ul>
                    ) : null}
                    <Badge variant="secondary" className="mt-2">
                      {item.options?.length
                        ? t.summaryEditor.multipleChoice
                        : t.summaryEditor.openQuestion}
                    </Badge>
                  </div>
                </Card>
              ))}
            {!quizLoading && !quizError && (quiz?.questions?.length ?? 0) === 0 && (
              <p className="text-sm text-muted-foreground">{t.summaryEditor.noQuestions}</p>
            )}
          </div>
          <DialogFooter className="shrink-0">
            {!quizLoading && (quizError || (quiz?.questions?.length ?? 0) === 0) && (
              <Button variant="outline" onClick={() => void generateQuestions()}>
                {t.summaryEditor.tryAgain}
              </Button>
            )}

            <Button asChild variant="soft">
              <Link to="/study" search={{ tab: "quiz" }}>
                <Layers className="h-4 w-4" /> {t.summaryEditor.practiceInStudy}
              </Link>
            </Button>
            <Button variant="brand" onClick={() => setQuestionsOpen(false)}>
              {t.summaryEditor.done}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Rename dialog */}
      <Dialog open={renameOpen} onOpenChange={setRenameOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle className="flex items-center gap-2">
              <Pencil className="h-5 w-5 text-primary" /> {t.summaryEditor.renameTitle}
            </DialogTitle>
          </DialogHeader>
          <input
            value={renameDraft}
            onChange={(e) => setRenameDraft(e.target.value)}
            className="h-10 w-full rounded-lg border border-border bg-background px-3 text-sm"
            autoFocus
          />
          <DialogFooter>
            <Button variant="outline" onClick={() => setRenameOpen(false)}>
              {t.summaryEditor.cancel}
            </Button>
            <Button variant="brand" onClick={() => void saveTitle()}>
              {t.summaryEditor.save}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Move to course dialog */}
      <Dialog open={moveCourseOpen} onOpenChange={setMoveCourseOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle className="flex items-center gap-2">
              <FolderInput className="h-5 w-5 text-primary" /> {t.summaryEditor.moveToCourse}
            </DialogTitle>
            <DialogDescription>{t.summaryEditor.moveCourseDescription}</DialogDescription>
          </DialogHeader>
          <select
            value={courseDraft}
            onChange={(event) => setCourseDraft(event.target.value)}
            className="h-10 w-full rounded-lg border border-border bg-background px-3 text-sm"
          >
            <option value="">{t.summaryEditor.selectCourse}</option>
            {courses.map((item) => (
              <option key={item.id} value={String(item.id)}>
                {item.name}
              </option>
            ))}
          </select>
          <DialogFooter>
            <Button variant="outline" onClick={() => setMoveCourseOpen(false)}>
              {t.summaryEditor.cancel}
            </Button>
            <Button
              variant="brand"
              onClick={() =>
                void (async () => {
                  if (!courseDraft) return;
                  try {
                    await studentApi.moveSummary(id, { course_id: courseDraft });
                    setCourse(
                      courses.find((item) => String(item.id) === courseDraft)?.name ?? course,
                    );
                    setMoveCourseOpen(false);
                    announceStudentDataChange("summaries", "courses");
                  } catch (cause) {
                    toast.error(
                      cause instanceof ApiError ? tx(cause.message) : t.summaryEditor.moveFailed,
                    );
                  }
                })()
              }
            >
              {t.summaryEditor.move}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </AppShell>
  );
}
