import { useCallback, useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { Label } from "@/components/ui/label";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Skeleton } from "@/components/ui/skeleton";
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
  DialogTrigger,
} from "@/components/ui/dialog";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { RadioGroup, RadioGroupItem } from "@/components/ui/radio-group";
import { toast } from "sonner";
import { cn } from "@/lib/utils";
import {
  ArrowLeft,
  MessageSquare,
  Plus,
  Search,
  Send,
  ArrowUp,
  Pin,
  Clock,
  GraduationCap,
  Heart,
  Bookmark,
  Flag,
  Loader2,
  AlertCircle,
  Trash2,
  Flame,
  Pencil,
} from "lucide-react";
import { REPORT_REASONS, type ReportReason } from "@/lib/community-data";
import { ApiError } from "@/lib/api";
import {
  forumApi,
  colorFor,
  initialsOf,
  isVerifiedMentor,
  timeAgo,
  type ForumSort,
  type ForumThreadDto,
  type ReactionType,
} from "@/lib/forum-api";
import { authSections } from "@/lib/i18n/auth";
import { fill, useAppT } from "@/lib/i18n-app";

const categories = [
  { id: "all", label: "All Topics", accent: "bg-primary" },
  { id: "study-tips", label: "Study Tips", accent: "bg-chart-1" },
  { id: "qa", label: "Q&A", accent: "bg-chart-2" },
  { id: "resources", label: "Resources", accent: "bg-chart-3" },
  { id: "off-topic", label: "Off Topic", accent: "bg-chart-4" },
] as const;

const SAVED_LABEL = { en: "Saved", ar: "المحفوظة", he: "שמורים" } as const;

export function Forum({ initialThreadId }: { initialThreadId?: number } = {}) {
  const { t: dict, lang } = useAppT();
  // PROVIDER-C-1: the year of study is rendered from the viewer's language, not from a server-built English string.
  const authorLevel = (a: { level?: string | null; study_year?: number | null }) =>
    a.study_year ? (authSections[lang].signupPage.yearLabels[a.study_year - 1] ?? a.level) : a.level;
  const tc = dict.community;
  const tb = dict.communityB4;
  const categoryLabel = (id: string) =>
    (tb.categories as Record<string, string>)[id] ?? tb.categories.general;
  const ago = (iso?: string) => timeAgo(iso, tb.time, lang);
  const [threads, setThreads] = useState<ForumThreadDto[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [activeCategory, setActiveCategory] = useState<string>("all");
  const [query, setQuery] = useState("");
  const [sort, setSort] = useState<ForumSort>("latest");
  // Server-side pagination: `page` is the last page loaded, `lastPage` the total.
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [loadingMore, setLoadingMore] = useState(false);

  const [openThread, setOpenThread] = useState<ForumThreadDto | null>(null);
  const [threadLoading, setThreadLoading] = useState(false);

  const [savedOnly, setSavedOnly] = useState(false);
  const [composerOpen, setComposerOpen] = useState(false);
  const [newTitle, setNewTitle] = useState("");
  const [newBody, setNewBody] = useState("");
  const [newCategory, setNewCategory] = useState("study-tips");
  const [posting, setPosting] = useState(false);

  const [editing, setEditing] = useState<{
    id: string | number;
    title: string;
    category: string;
    body: string;
  } | null>(null);
  const [saving, setSaving] = useState(false);

  const [replyBody, setReplyBody] = useState("");
  const [replying, setReplying] = useState(false);

  const [reportTarget, setReportTarget] = useState<{
    type: "thread" | "reply";
    id: string | number;
    title: string;
  } | null>(null);
  const [reportReason, setReportReason] = useState<ReportReason>("spam");
  const [reportNote, setReportNote] = useState("");
  const [reporting, setReporting] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const result = await forumApi.threads({
        category: activeCategory,
        q: query,
        sort,
        saved: savedOnly,
        page: 1,
      });
      setThreads(result.data);
      setPage(result.current_page);
      setLastPage(result.last_page);
      setTotal(result.total);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : tb.loadError);
    } finally {
      setLoading(false);
    }
  }, [activeCategory, query, sort, savedOnly, tb.loadError]);

  const loadMore = async () => {
    if (loadingMore || page >= lastPage) return;
    setLoadingMore(true);
    try {
      const result = await forumApi.threads({
        category: activeCategory,
        q: query,
        sort,
        saved: savedOnly,
        page: page + 1,
      });
      setThreads((ts) => {
        const seen = new Set(ts.map((t) => String(t.id)));
        return [...ts, ...result.data.filter((t) => !seen.has(String(t.id)))];
      });
      setPage(result.current_page);
      setLastPage(result.last_page);
      setTotal(result.total);
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : tc.loadMoreError);
    } finally {
      setLoadingMore(false);
    }
  };

  useEffect(() => {
    const timer = setTimeout(load, query ? 300 : 0);
    return () => clearTimeout(timer);
  }, [load, query]);

  const openThreadById = async (id: string | number) => {
    setThreadLoading(true);
    setReplyBody("");
    try {
      setOpenThread(await forumApi.thread(id));
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : tb.openError);
    } finally {
      setThreadLoading(false);
    }
  };

  // Deep link from a community notification: open that discussion once.
  const deepLinked = useRef<number | null>(null);
  useEffect(() => {
    if (!initialThreadId || deepLinked.current === initialThreadId) return;
    deepLinked.current = initialThreadId;
    void openThreadById(initialThreadId);
    // Runs once per deep-linked id (guarded by the ref above); openThreadById is recreated each render.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [initialThreadId]);

  const applyReaction = (
    id: string | number,
    type: ReactionType,
    active: boolean,
    count: number,
  ) => {
    const patch = (t: ForumThreadDto): ForumThreadDto => ({
      ...t,
      upvotes: type === "upvote" ? count : t.upvotes,
      likes: type === "like" ? count : t.likes,
      saves: type === "save" ? count : t.saves,
      viewer: {
        ...t.viewer,
        upvoted: type === "upvote" ? active : t.viewer?.upvoted,
        liked: type === "like" ? active : t.viewer?.liked,
        saved: type === "save" ? active : t.viewer?.saved,
      },
    });
    setThreads((ts) => ts.map((t) => (t.id === id ? patch(t) : t)));
    setOpenThread((t) => (t && t.id === id ? patch(t) : t));
  };

  const react = async (id: string | number, type: ReactionType) => {
    try {
      const res = await forumApi.react(id, type);
      applyReaction(id, type, res.active, res.count);
      // In the "Saved" view an unsaved post leaves the list straight away.
      if (type === "save" && !res.active && savedOnly) setThreads((ts) => ts.filter((x) => x.id !== id));
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : tb.reactError);
    }
  };

  const createThread = async () => {
    if (!newTitle.trim()) return;
    setPosting(true);
    try {
      const created = await forumApi.createThread({
        title: newTitle.trim(),
        category: newCategory,
        body: newBody.trim() || undefined,
      });
      setThreads((ts) => [created, ...ts]);
      setTotal((n) => n + 1);
      setNewTitle("");
      setNewBody("");
      setNewCategory("study-tips");
      setComposerOpen(false);
      toast.success(tb.postedToast);
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : tb.postError);
    } finally {
      setPosting(false);
    }
  };

  const addReply = async () => {
    if (!openThread || !replyBody.trim()) return;
    setReplying(true);
    try {
      const reply = await forumApi.reply(openThread.id, replyBody.trim());
      setOpenThread((t) =>
        t
          ? {
              ...t,
              replies: [...(t.replies ?? []), reply],
              replies_count: (t.replies_count ?? 0) + 1,
            }
          : t,
      );
      setThreads((ts) =>
        ts.map((t) =>
          t.id === openThread.id ? { ...t, replies_count: (t.replies_count ?? 0) + 1 } : t,
        ),
      );
      setReplyBody("");
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : tb.replyPostError);
    } finally {
      setReplying(false);
    }
  };

  const saveEdit = async () => {
    if (!editing || !editing.title.trim()) return;
    setSaving(true);
    try {
      const updated = await forumApi.updateThread(editing.id, {
        title: editing.title.trim(),
        category: editing.category,
        body: editing.body.trim() || null,
      });
      const patch = { title: updated.title, category: updated.category, body: updated.body };
      setThreads((ts) => ts.map((t) => (t.id === editing.id ? { ...t, ...patch } : t)));
      setOpenThread((t) => (t && t.id === editing.id ? { ...t, ...patch } : t));
      setEditing(null);
      toast.success(tb.updatedToast);
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : tb.updateError);
    } finally {
      setSaving(false);
    }
  };

  const deleteThread = async (id: string | number) => {
    try {
      await forumApi.deleteThread(id);
      setThreads((ts) => ts.filter((t) => t.id !== id));
      setTotal((n) => Math.max(0, n - 1));
      setOpenThread((t) => (t && t.id === id ? null : t));
      toast.success(tb.deletedToast);
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : tb.deleteError);
    }
  };

  const deleteReply = async (replyId: string | number) => {
    try {
      await forumApi.deleteReply(replyId);
      setOpenThread((t) =>
        t
          ? {
              ...t,
              replies: (t.replies ?? []).filter((r) => r.id !== replyId),
              replies_count: Math.max(0, (t.replies_count ?? 1) - 1),
            }
          : t,
      );
      toast.success(tb.replyDeletedToast);
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : tb.replyDeleteError);
    }
  };

  const submitReport = async () => {
    if (!reportTarget) return;
    setReporting(true);
    try {
      await forumApi.report({
        target_type: reportTarget.type,
        target_id: reportTarget.id,
        target_title: reportTarget.title,
        reason: reportReason,
        note: reportNote.trim() || undefined,
      });
      toast.success(tb.reportSubmitted, { description: tb.reportSubmittedBody });
      setReportTarget(null);
      setReportReason("spam");
      setReportNote("");
    } catch (cause) {
      toast.error(reportErrorText(cause));
    } finally {
      setReporting(false);
    }
  };

  const reportErrorText = (cause: unknown) => {
    if (cause instanceof ApiError) {
      if (cause.status === 429) return tb.reportThrottled;
      if (cause.status === 404) return tb.reportGone;
      if (cause.status === 422 && /already reported/i.test(cause.message)) {
        return tb.reportDuplicate;
      }
    }
    return cause instanceof Error && cause.message ? cause.message : tb.reportError;
  };

  const reportDialog = (
    <Dialog
      open={!!reportTarget}
      onOpenChange={(o) => {
        if (!o) setReportTarget(null);
      }}
    >
      <DialogContent>
        <DialogHeader>
          <DialogTitle>
            {reportTarget?.type === "reply" ? tb.reportReply : tb.reportPost}
          </DialogTitle>
          <DialogDescription>{reportTarget?.title}</DialogDescription>
        </DialogHeader>
        <div className="space-y-4">
          <div>
            <Label className="text-sm font-semibold">{tb.reportReason}</Label>
            <RadioGroup
              value={reportReason}
              onValueChange={(v) => setReportReason(v as ReportReason)}
              className="mt-2 space-y-2"
            >
              {REPORT_REASONS.map((r) => (
                <label
                  key={r.id}
                  htmlFor={`rr-${r.id}`}
                  className="flex cursor-pointer items-center gap-2 rounded-lg border border-border p-2.5 text-sm hover:bg-secondary"
                >
                  <RadioGroupItem id={`rr-${r.id}`} value={r.id} />
                  {tb.reportReasons[r.id]}
                </label>
              ))}
            </RadioGroup>
          </div>
          <div>
            <Label htmlFor="rep-note" className="text-sm font-semibold">
              {tb.reportDetails}
            </Label>
            <Textarea
              id="rep-note"
              value={reportNote}
              onChange={(e) => setReportNote(e.target.value)}
              placeholder={tb.reportDetailsPlaceholder}
              className="mt-2 min-h-20"
            />
          </div>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => setReportTarget(null)}>
            {tb.cancel}
          </Button>
          <Button variant="hero" onClick={submitReport} disabled={reporting}>
            {reporting ? (
              <Loader2 className="h-4 w-4 animate-spin" />
            ) : (
              <Flag className="h-4 w-4" />
            )}{" "}
            {tb.reportSubmit}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );

  const editDialog = (
    <Dialog
      open={!!editing}
      onOpenChange={(o) => {
        if (!o) setEditing(null);
      }}
    >
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{tb.editDiscussion}</DialogTitle>
        </DialogHeader>
        {editing && (
          <div className="space-y-4">
            <div>
              <Label htmlFor="e-title">{tb.titleLabel}</Label>
              <Input
                id="e-title"
                value={editing.title}
                onChange={(e) => setEditing({ ...editing, title: e.target.value })}
                className="mt-1.5"
                maxLength={180}
              />
            </div>
            <div>
              <Label htmlFor="e-cat">{tb.categoryLabel}</Label>
              <Select
                value={editing.category}
                onValueChange={(v) => setEditing({ ...editing, category: v })}
              >
                <SelectTrigger id="e-cat" className="mt-1.5">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {categories
                    .filter((c) => c.id !== "all")
                    .map((c) => (
                      <SelectItem key={c.id} value={c.id}>
                        {categoryLabel(c.id)}
                      </SelectItem>
                    ))}
                </SelectContent>
              </Select>
            </div>
            <div>
              <Label htmlFor="e-body">{tb.detailsLabel}</Label>
              <Textarea
                id="e-body"
                value={editing.body}
                onChange={(e) => setEditing({ ...editing, body: e.target.value })}
                className="mt-1.5 min-h-28"
                maxLength={8000}
              />
            </div>
          </div>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => setEditing(null)}>
            {tb.cancel}
          </Button>
          <Button variant="hero" onClick={saveEdit} disabled={!editing?.title.trim() || saving}>
            {saving && <Loader2 className="h-4 w-4 animate-spin" />} {tb.saveChanges}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );

  // ---- Thread detail view ----
  if (openThread) {
    const authorName = openThread.author?.name ?? tb.unknownAuthor;
    const replies = openThread.replies ?? [];
    return (
      <div className="mx-auto max-w-3xl">
        <Button variant="ghost" size="sm" className="mb-4" onClick={() => setOpenThread(null)}>
          <ArrowLeft className="h-4 w-4 rtl:rotate-180" /> {tb.backToForum}
        </Button>

        <Card className="border-border/70 p-6 shadow-soft">
          <div className="flex items-start gap-4">
            <button
              onClick={() => react(openThread.id, "upvote")}
              className={cn(
                "flex w-12 shrink-0 flex-col items-center gap-1 rounded-xl border py-2 text-sm font-semibold transition-colors",
                openThread.viewer?.upvoted
                  ? "border-primary bg-primary/10 text-primary"
                  : "border-border text-muted-foreground hover:border-primary/50",
              )}
            >
              <ArrowUp className="h-4 w-4" />
              {openThread.upvotes}
            </button>
            <div className="min-w-0 flex-1">
              <div className="mb-2 flex items-center gap-2">
                <Badge variant="secondary">{categoryLabel(openThread.category)}</Badge>
                {openThread.pinned && (
                  <Badge className="gap-1">
                    <Pin className="h-3 w-3" /> {tb.pinned}
                  </Badge>
                )}
              </div>
              <h2 dir="auto" className="font-display text-2xl font-bold">{openThread.title}</h2>
              <div className="mt-3 flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                <Avatar className="h-7 w-7">
                  <AvatarFallback
                    className={`${colorFor(authorName)} text-xs font-bold text-primary-foreground`}
                  >
                    {initialsOf(authorName)}
                  </AvatarFallback>
                </Avatar>
                <span className="font-medium text-foreground">{authorName}</span>
                <MentorBadge author={openThread.author} label={tb.mentorBadge} />
                {openThread.author?.level && (
                  <Badge variant="secondary" className="gap-1">
                    <GraduationCap className="h-3 w-3" /> {authorLevel(openThread.author)}
                  </Badge>
                )}
                <span className="flex items-center gap-1">
                  <Clock className="h-3.5 w-3.5" /> {ago(openThread.created_at)}
                </span>
              </div>
              {openThread.body && (
                <p dir="auto" className="mt-4 whitespace-pre-wrap leading-relaxed text-foreground/90">
                  {openThread.body}
                </p>
              )}
              <div className="mt-5 flex flex-wrap items-center gap-2">
                <Button
                  variant={openThread.viewer?.liked ? "default" : "outline"}
                  size="sm"
                  className="gap-1.5"
                  onClick={() => react(openThread.id, "like")}
                >
                  <Heart className={cn("h-4 w-4", openThread.viewer?.liked && "fill-current")} />{" "}
                  {fill(tb.likes, { count: openThread.likes })}
                </Button>
                <Button
                  variant={openThread.viewer?.saved ? "default" : "outline"}
                  size="sm"
                  className="gap-1.5"
                  onClick={() => react(openThread.id, "save")}
                >
                  <Bookmark className={cn("h-4 w-4", openThread.viewer?.saved && "fill-current")} />{" "}
                  {fill(tb.saved, { count: openThread.saves })}
                </Button>
                <Button
                  variant="ghost"
                  size="sm"
                  className="gap-1.5 text-muted-foreground hover:text-destructive"
                  onClick={() =>
                    setReportTarget({ type: "thread", id: openThread.id, title: openThread.title })
                  }
                >
                  <Flag className="h-4 w-4" /> {tb.report}
                </Button>
                {openThread.can_edit && (
                  <Button
                    variant="ghost"
                    size="sm"
                    className="gap-1.5 text-muted-foreground hover:text-foreground"
                    onClick={() =>
                      setEditing({
                        id: openThread.id,
                        title: openThread.title,
                        category: openThread.category,
                        body: openThread.body ?? "",
                      })
                    }
                  >
                    <Pencil className="h-4 w-4" /> {tb.edit}
                  </Button>
                )}
                {openThread.can_delete && (
                  <Button
                    variant="ghost"
                    size="sm"
                    className="gap-1.5 text-muted-foreground hover:text-destructive"
                    onClick={() => deleteThread(openThread.id)}
                  >
                    <Trash2 className="h-4 w-4" /> {tb.delete}
                  </Button>
                )}
              </div>
            </div>
          </div>
        </Card>

        <div className="mb-4 mt-6 flex items-center gap-2">
          <MessageSquare className="h-4 w-4 text-muted-foreground" />
          <h3 className="font-semibold">
            {replies.length === 1 ? tb.replyOne : fill(tb.repliesCount, { count: replies.length })}
          </h3>
        </div>

        <div className="space-y-3">
          {replies.map((r) => {
            const rName = r.author?.name ?? tb.unknownAuthor;
            return (
              <Card key={r.id} className="border-border/70 p-4 shadow-soft">
                <div className="flex items-center justify-between gap-2 text-sm">
                  <div className="flex items-center gap-2">
                    <Avatar className="h-7 w-7">
                      <AvatarFallback
                        className={`${colorFor(rName)} text-xs font-bold text-primary-foreground`}
                      >
                        {initialsOf(rName)}
                      </AvatarFallback>
                    </Avatar>
                    <span className="font-medium">{rName}</span>
                    <MentorBadge author={r.author} label={tb.mentorBadge} />
                    <span className="text-muted-foreground">· {ago(r.created_at)}</span>
                  </div>
                  <Button
                    variant="ghost"
                    size="sm"
                    className="h-7 gap-1 px-2 text-xs text-muted-foreground hover:text-destructive"
                    onClick={() =>
                      setReportTarget({
                        type: "reply",
                        id: r.id,
                        title: fill(tb.replyOn, { title: openThread.title }),
                      })
                    }
                  >
                    <Flag className="h-3.5 w-3.5" /> {tb.report}
                  </Button>
                  {r.can_delete && (
                    <Button
                      variant="ghost"
                      size="sm"
                      className="h-7 gap-1 px-2 text-xs text-muted-foreground hover:text-destructive"
                      onClick={() => deleteReply(r.id)}
                    >
                      <Trash2 className="h-3.5 w-3.5" /> {tb.delete}
                    </Button>
                  )}
                </div>
                <p dir="auto" className="mt-2 whitespace-pre-wrap text-sm leading-relaxed text-foreground/90">
                  {r.body}
                </p>
              </Card>
            );
          })}
          {replies.length === 0 && (
            <p className="rounded-xl border border-dashed border-border p-6 text-center text-sm text-muted-foreground">
              {tb.noReplies}
            </p>
          )}
        </div>

        <Card className="mt-6 border-border/70 p-4 shadow-soft">
          <Label htmlFor="reply" className="text-sm font-semibold">
            {tb.addReply}
          </Label>
          <Textarea
            id="reply"
            value={replyBody}
            onChange={(e) => setReplyBody(e.target.value)}
            placeholder={tb.replyPlaceholder}
            className="mt-2 min-h-24"
          />
          <div className="mt-3 flex justify-end">
            <Button
              variant="hero"
              size="sm"
              onClick={addReply}
              disabled={!replyBody.trim() || replying}
            >
              {replying ? (
                <Loader2 className="h-4 w-4 animate-spin" />
              ) : (
                <Send className="h-4 w-4" />
              )}{" "}
              {tb.postReply}
            </Button>
          </div>
        </Card>
        {reportDialog}
        {editDialog}
      </div>
    );
  }

  // ---- Forum list view ----
  return (
    <div>
      <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
        <div className="relative w-full max-w-sm">
          <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder={tb.searchPlaceholder}
            className="h-10 ps-9"
          />
        </div>
        <Dialog open={composerOpen} onOpenChange={setComposerOpen}>
          <DialogTrigger asChild>
            <Button variant="hero">
              <Plus className="h-4 w-4" /> {tb.newDiscussion}
            </Button>
          </DialogTrigger>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>{tb.startDiscussion}</DialogTitle>
            </DialogHeader>
            <div className="space-y-4">
              <div>
                <Label htmlFor="t-title">{tb.titleLabel}</Label>
                <Input
                  id="t-title"
                  value={newTitle}
                  onChange={(e) => setNewTitle(e.target.value)}
                  placeholder={tb.titlePlaceholder}
                  className="mt-1.5"
                />
              </div>
              <div>
                <Label htmlFor="t-cat">{tb.categoryLabel}</Label>
                <Select value={newCategory} onValueChange={setNewCategory}>
                  <SelectTrigger id="t-cat" className="mt-1.5">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {categories
                      .filter((c) => c.id !== "all")
                      .map((c) => (
                        <SelectItem key={c.id} value={c.id}>
                          {categoryLabel(c.id)}
                        </SelectItem>
                      ))}
                  </SelectContent>
                </Select>
              </div>
              <div>
                <Label htmlFor="t-body">{tb.detailsLabel}</Label>
                <Textarea
                  id="t-body"
                  value={newBody}
                  onChange={(e) => setNewBody(e.target.value)}
                  placeholder={tb.detailsPlaceholder}
                  className="mt-1.5 min-h-28"
                />
              </div>
            </div>
            <DialogFooter>
              <Button variant="outline" onClick={() => setComposerOpen(false)}>
                {tb.cancel}
              </Button>
              <Button variant="hero" onClick={createThread} disabled={!newTitle.trim() || posting}>
                {posting && <Loader2 className="h-4 w-4 animate-spin" />} {tb.postDiscussion}
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      </div>

      <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
        <div className="flex flex-wrap gap-2">
          {categories.map((c) => (
            <button
              key={c.id}
              onClick={() => setActiveCategory(c.id)}
              className={cn(
                "flex items-center gap-2 rounded-full border px-3.5 py-1.5 text-sm font-medium transition-colors",
                activeCategory === c.id
                  ? "border-primary bg-primary text-primary-foreground shadow-soft"
                  : "border-border text-muted-foreground hover:border-primary/50 hover:text-foreground",
              )}
            >
              <span
                className={cn(
                  "h-2 w-2 rounded-full",
                  activeCategory === c.id ? "bg-primary-foreground" : c.accent,
                )}
              />
              {categoryLabel(c.id)}
            </button>
          ))}
        </div>
        <button
          type="button"
          aria-pressed={savedOnly}
          onClick={() => setSavedOnly((v) => !v)}
          className={cn(
            "flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors",
            savedOnly
              ? "border-primary bg-primary text-primary-foreground shadow-soft"
              : "border-border text-muted-foreground hover:text-foreground",
          )}
        >
          <Bookmark className={cn("h-3.5 w-3.5", savedOnly && "fill-current")} />
          {SAVED_LABEL[lang as keyof typeof SAVED_LABEL] ?? SAVED_LABEL.en}
        </button>
        <div className="flex items-center gap-2" role="group" aria-label={tc.sortLabel}>
          <span className="text-xs text-muted-foreground">{tc.sortLabel}</span>
          <div className="flex rounded-lg border border-border p-0.5">
            {(
              [
                { id: "latest", label: tc.sortLatest, icon: Clock },
                { id: "active", label: tc.sortActive, icon: Flame },
              ] as const
            ).map((o) => (
              <button
                key={o.id}
                type="button"
                aria-pressed={sort === o.id}
                onClick={() => setSort(o.id)}
                className={cn(
                  "flex items-center gap-1.5 rounded-md px-2.5 py-1 text-xs font-medium transition-colors",
                  sort === o.id
                    ? "bg-primary text-primary-foreground shadow-soft"
                    : "text-muted-foreground hover:text-foreground",
                )}
              >
                <o.icon className="h-3.5 w-3.5" /> {o.label}
              </button>
            ))}
          </div>
        </div>
      </div>

      {loading || threadLoading ? (
        <div className="space-y-3">
          {[0, 1, 2].map((i) => (
            <Card key={i} className="border-border/70 p-4 shadow-soft">
              <div className="flex gap-4">
                <Skeleton className="h-12 w-11 rounded-xl" />
                <div className="flex-1 space-y-2">
                  <Skeleton className="h-4 w-24" />
                  <Skeleton className="h-5 w-2/3" />
                  <Skeleton className="h-4 w-full" />
                </div>
              </div>
            </Card>
          ))}
        </div>
      ) : error ? (
        <Card className="flex flex-col items-center gap-3 border-destructive/40 p-10 text-center shadow-soft">
          <AlertCircle className="h-6 w-6 text-destructive" />
          <p className="text-sm text-muted-foreground">{error}</p>
          <Button variant="outline" size="sm" onClick={load}>
            {tb.tryAgain}
          </Button>
        </Card>
      ) : (
        <div className="space-y-3">
          {threads.map((t) => {
            const authorName = t.author?.name ?? tb.unknownAuthor;
            return (
              <Card
                key={t.id}
                onClick={() => openThreadById(t.id)}
                className="cursor-pointer border-border/70 p-4 shadow-soft transition-all hover:-translate-y-0.5 hover:shadow-card"
              >
                <div className="flex items-start gap-4">
                  <button
                    onClick={(e) => {
                      e.stopPropagation();
                      react(t.id, "upvote");
                    }}
                    className={cn(
                      "flex w-11 shrink-0 flex-col items-center gap-0.5 rounded-xl border py-1.5 text-xs font-semibold transition-colors",
                      t.viewer?.upvoted
                        ? "border-primary bg-primary/10 text-primary"
                        : "border-border text-muted-foreground hover:border-primary/50",
                    )}
                  >
                    <ArrowUp className="h-4 w-4" />
                    {t.upvotes}
                  </button>
                  <div className="min-w-0 flex-1">
                    <div className="mb-1.5 flex flex-wrap items-center gap-2">
                      <Badge variant="secondary">{categoryLabel(t.category)}</Badge>
                      {t.pinned && (
                        <Badge className="gap-1">
                          <Pin className="h-3 w-3" /> {tb.pinned}
                        </Badge>
                      )}
                    </div>
                    <h3 dir="auto" className="truncate font-semibold">{t.title}</h3>
                    {t.body && (
                      <p dir="auto" className="mt-1 line-clamp-2 text-sm text-muted-foreground">{t.body}</p>
                    )}
                    <div className="mt-2.5 flex flex-wrap items-center gap-3 text-xs text-muted-foreground">
                      <span className="flex items-center gap-1.5">
                        <Avatar className="h-5 w-5">
                          <AvatarFallback
                            className={`${colorFor(authorName)} text-[10px] font-bold text-primary-foreground`}
                          >
                            {initialsOf(authorName)}
                          </AvatarFallback>
                        </Avatar>
                        {authorName}
                      </span>
                      <MentorBadge author={t.author} label={tb.mentorBadge} />
                      {t.author?.level && (
                        <span className="flex items-center gap-1">
                          <GraduationCap className="h-3 w-3" /> {authorLevel(t.author)}
                        </span>
                      )}
                      <span className="flex items-center gap-1">
                        <Clock className="h-3 w-3" /> {ago(t.created_at)}
                      </span>
                      <span className="flex items-center gap-1">
                        <MessageSquare className="h-3 w-3" /> {t.replies_count ?? 0}
                      </span>
                      <button
                        onClick={(e) => {
                          e.stopPropagation();
                          react(t.id, "like");
                        }}
                        className={cn(
                          "flex items-center gap-1 transition-colors hover:text-foreground",
                          t.viewer?.liked && "text-primary",
                        )}
                      >
                        <Heart className={cn("h-3 w-3", t.viewer?.liked && "fill-current")} />{" "}
                        {t.likes}
                      </button>
                      <button
                        onClick={(e) => {
                          e.stopPropagation();
                          react(t.id, "save");
                        }}
                        className={cn(
                          "flex items-center gap-1 transition-colors hover:text-foreground",
                          t.viewer?.saved && "text-primary",
                        )}
                      >
                        <Bookmark className={cn("h-3 w-3", t.viewer?.saved && "fill-current")} />{" "}
                        {t.saves}
                      </button>
                      <button
                        onClick={(e) => {
                          e.stopPropagation();
                          setReportTarget({ type: "thread", id: t.id, title: t.title });
                        }}
                        className="ms-auto flex items-center gap-1 transition-colors hover:text-destructive"
                      >
                        <Flag className="h-3 w-3" /> {tb.report}
                      </button>
                    </div>
                  </div>
                </div>
              </Card>
            );
          })}
          {threads.length === 0 && (
            <p className="rounded-xl border border-dashed border-border p-10 text-center text-sm text-muted-foreground">
              {tb.noDiscussions}
            </p>
          )}
          {threads.length > 0 && (
            <div className="flex flex-col items-center gap-2 pt-2">
              {page < lastPage ? (
                <Button variant="outline" size="sm" onClick={loadMore} disabled={loadingMore}>
                  {loadingMore && <Loader2 className="h-4 w-4 animate-spin" />} {tc.loadMore}
                </Button>
              ) : (
                <p className="text-xs text-muted-foreground">{tc.endOfList}</p>
              )}
              <p className="text-xs text-muted-foreground">
                {fill(tc.showingOf, { shown: threads.length, total })}
              </p>
            </div>
          )}
        </div>
      )}
      {reportDialog}
    </div>
  );
}

function MentorBadge({
  author,
  label,
}: {
  author?: Parameters<typeof isVerifiedMentor>[0];
  label: string;
}) {
  if (!isVerifiedMentor(author)) return null;
  return (
    <Badge
      data-testid="mentor-badge"
      className="gap-1 bg-accent text-accent-foreground hover:bg-accent"
    >
      <GraduationCap className="h-3 w-3" /> {label}
    </Badge>
  );
}
