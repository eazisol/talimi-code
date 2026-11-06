import { createFileRoute, Link, useParams } from "@tanstack/react-router";
import { useState } from "react";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Textarea } from "@/components/ui/textarea";
import { Label } from "@/components/ui/label";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from "@/components/ui/dialog";
import { RadioGroup, RadioGroupItem } from "@/components/ui/radio-group";
import {
  ArrowLeft,
  Users,
  MessageSquare,
  Lock,
  Globe,
  Send,
  Heart,
  Share2,
  Info,
  Flag,
  Loader2,
} from "lucide-react";
import { groupById, REPORT_REASONS, type ReportReason } from "@/lib/community-data";
import { forumApi } from "@/lib/forum-api";
import { ApiError } from "@/lib/api";
import { toast } from "sonner";
import { fill, useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/communities/$id")({
  head: ({ params }) => {
    const g = groupById(params.id);
    return {
      meta: [
        { title: `${g?.name ?? "Community"} — Talimi` },
        { name: "description", content: g?.description ?? "Community on Talimi." },
      ],
    };
  },
  component: GroupPage,
});

const seedPosts = [
  {
    id: "p1",
    author: "Sarah C.",
    initials: "SC",
    color: "bg-chart-1",
    when: "2h ago",
    body: "Posted the lab notes from Monday — hope they help everyone prepping for Friday's quiz!",
    likes: 24,
  },
  {
    id: "p2",
    author: "David L.",
    initials: "DL",
    color: "bg-chart-3",
    when: "Yesterday",
    body: "Weekly study session tomorrow at 6pm. DM for the Zoom link.",
    likes: 12,
  },
  {
    id: "p3",
    author: "Emma R.",
    initials: "ER",
    color: "bg-chart-2",
    when: "3 days ago",
    body: "Anyone have last year's mock exam? Willing to trade for organized flashcards.",
    likes: 8,
  },
];

function GroupPage() {
  const { id } = useParams({ from: "/communities/$id" });
  const group = groupById(id);
  const { t } = useAppT();
  const [joined, setJoined] = useState(false);
  const [posts, setPosts] = useState(seedPosts);
  const [newPost, setNewPost] = useState("");
  const [liked, setLiked] = useState<Record<string, boolean>>({});

  const [reportTarget, setReportTarget] = useState<{
    type: "post" | "group";
    id: string;
    title: string;
  } | null>(null);
  const [reporting, setReporting] = useState(false);
  const [reportReason, setReportReason] = useState<ReportReason>("spam");
  const [reportNote, setReportNote] = useState("");

  // Reports go through the real forum moderation endpoint (persisted, shown in the
  // admin queue). Group pages have no backend model, so the target is a stable
  // string reference: "<group-id>" or "<group-id>:<post-id>".
  const submitReport = async () => {
    if (!reportTarget || !group) return;
    setReporting(true);
    try {
      await forumApi.report({
        target_type: reportTarget.type,
        target_ref: reportTarget.type === "group" ? group.id : `${group.id}:${reportTarget.id}`,
        target_title: reportTarget.title.slice(0, 255),
        reason: reportReason,
        note: reportNote.trim() || undefined,
      });
      toast.success(t.communityThread.reportSubmitted, {
        description: t.communityThread.reportSubmittedBody,
      });
      setReportTarget(null);
      setReportReason("spam");
      setReportNote("");
    } catch (cause) {
      const tb = t.communityB4;
      toast.error(
        cause instanceof ApiError && cause.status === 429
          ? tb.reportThrottled
          : cause instanceof ApiError &&
              cause.status === 422 &&
              /already reported/i.test(cause.message)
            ? tb.reportDuplicate
            : tb.reportError,
      );
    } finally {
      setReporting(false);
    }
  };

  if (!group) {
    return (
      <AppShell title={t.communityThread.title}>
        <Card className="p-10 text-center">
          <p className="text-muted-foreground">{t.communityThread.notFound}</p>
          <Button asChild variant="hero" size="sm" className="mt-4">
            <Link to="/community">{t.communityThread.backToCommunity}</Link>
          </Button>
        </Card>
      </AppShell>
    );
  }

  const Icon = group.icon;

  const submitPost = () => {
    if (!newPost.trim()) return;
    setPosts([
      {
        id: `p-${Date.now()}`,
        author: "Reem A.",
        initials: "RA",
        color: "bg-chart-5",
        when: t.communityThread.now,
        body: newPost.trim(),
        likes: 0,
      },
      ...posts,
    ]);
    setNewPost("");
    toast.success(t.communityThread.posted);
  };

  const toggleLike = (pid: string) => {
    setLiked((l) => ({ ...l, [pid]: !l[pid] }));
    setPosts((ps) =>
      ps.map((p) => (p.id === pid ? { ...p, likes: liked[pid] ? p.likes - 1 : p.likes + 1 } : p)),
    );
  };

  return (
    <AppShell title={group.name}>
      <div className="mb-4">
        <Button asChild variant="ghost" size="sm" className="gap-1">
          <Link to="/community">
            <ArrowLeft className="h-4 w-4" /> {t.communityThread.backToCommunity}
          </Link>
        </Button>
      </div>

      <Card className="mb-6 overflow-hidden border-border/70 shadow-soft">
        <div className={`h-40 ${group.cover}`} />
        <div className="flex flex-wrap items-start gap-4 p-6">
          <div className="-mt-14 grid h-20 w-20 place-items-center rounded-2xl border-4 border-card bg-background shadow-soft">
            <Icon className="h-9 w-9 text-primary" />
          </div>
          <div className="min-w-0 flex-1">
            <div className="flex flex-wrap items-center gap-2">
              <h2 className="font-display text-2xl font-extrabold">{group.name}</h2>
              <Badge className="gap-1">
                {group.privacy === "private" ? (
                  <>
                    <Lock className="h-3 w-3" /> {t.communityThread.private}
                  </>
                ) : (
                  <>
                    <Globe className="h-3 w-3" /> {t.communityThread.public}
                  </>
                )}
              </Badge>
            </div>
            <p className="mt-1 text-sm text-muted-foreground">{group.description}</p>
            <div className="mt-2 flex flex-wrap gap-3 text-sm text-muted-foreground">
              <span className="flex items-center gap-1">
                <Users className="h-4 w-4" />{" "}
                {fill(t.communityThread.members, { count: group.members.toLocaleString() })}
              </span>
              <span className="flex items-center gap-1">
                <MessageSquare className="h-4 w-4" />{" "}
                {fill(t.communityThread.posts, { count: group.posts.toLocaleString() })}
              </span>
              <span className="flex flex-wrap gap-1.5">
                {group.tags.map((t) => (
                  <span key={t} className="text-xs font-medium text-primary">
                    {t}
                  </span>
                ))}
              </span>
            </div>
          </div>
          <div className="flex gap-2">
            <Button variant="outline" size="sm">
              <Share2 className="h-4 w-4" /> {t.communityThread.share}
            </Button>
            <Button
              variant="ghost"
              size="sm"
              data-testid="report-group"
              className="text-muted-foreground hover:text-destructive"
              onClick={() => setReportTarget({ type: "group", id: group.id, title: group.name })}
            >
              <Flag className="h-4 w-4" /> {t.communityThread.report}
            </Button>
            <Button
              variant={joined ? "outline" : "hero"}
              size="sm"
              onClick={() => setJoined((j) => !j)}
            >
              {joined
                ? t.communityThread.leave
                : group.privacy === "private"
                  ? t.communityThread.requestToJoin
                  : t.communityThread.joinGroup}
            </Button>
          </div>
        </div>
      </Card>

      <Tabs defaultValue="feed">
        <TabsList className="mb-5">
          <TabsTrigger value="feed">{t.communityThread.tabFeed}</TabsTrigger>
          <TabsTrigger value="about">{t.communityThread.tabAbout}</TabsTrigger>
          <TabsTrigger value="members">{t.communityThread.tabMembers}</TabsTrigger>
        </TabsList>

        <TabsContent value="feed" className="space-y-4">
          <Card className="border-border/70 p-4 shadow-soft">
            <Textarea
              value={newPost}
              onChange={(e) => setNewPost(e.target.value)}
              placeholder={
                joined ? t.communityThread.postPlaceholder : t.communityThread.joinToPost
              }
              className="min-h-20"
              disabled={!joined}
            />
            <div className="mt-3 flex justify-end">
              <Button
                variant="hero"
                size="sm"
                onClick={submitPost}
                disabled={!joined || !newPost.trim()}
              >
                <Send className="h-4 w-4" /> {t.communityThread.post}
              </Button>
            </div>
          </Card>

          {posts.map((p) => (
            <Card key={p.id} className="border-border/70 p-5 shadow-soft">
              <div className="flex items-center gap-2 text-sm">
                <Avatar className="h-8 w-8">
                  <AvatarFallback
                    className={`${p.color} text-xs font-bold text-primary-foreground`}
                  >
                    {p.initials}
                  </AvatarFallback>
                </Avatar>
                <span className="font-semibold">{p.author}</span>
                <span className="text-muted-foreground">· {p.when}</span>
              </div>
              <p className="mt-3 text-sm leading-relaxed">{p.body}</p>
              <div className="mt-3 flex items-center gap-3 text-xs text-muted-foreground">
                <button
                  onClick={() => toggleLike(p.id)}
                  className={`flex items-center gap-1 transition-colors hover:text-foreground ${liked[p.id] ? "text-primary" : ""}`}
                >
                  <Heart className={`h-4 w-4 ${liked[p.id] ? "fill-current" : ""}`} /> {p.likes}
                </button>
                <span className="flex items-center gap-1">
                  <MessageSquare className="h-4 w-4" /> {t.communityThread.reply}
                </span>
                <button
                  data-testid={`report-post-${p.id}`}
                  onClick={() => setReportTarget({ type: "post", id: p.id, title: p.body })}
                  className="flex items-center gap-1 transition-colors hover:text-destructive"
                >
                  <Flag className="h-4 w-4" /> {t.communityThread.report}
                </button>
              </div>
            </Card>
          ))}
        </TabsContent>

        <TabsContent value="about">
          <Card className="border-border/70 p-6 shadow-soft">
            <div className="flex items-center gap-2">
              <Info className="h-4 w-4 text-muted-foreground" />
              <h3 className="font-semibold">{t.communityThread.aboutTitle}</h3>
            </div>
            <p className="mt-3 text-sm text-muted-foreground">{group.description}</p>
            <div className="mt-4 grid gap-2 text-sm">
              <div>
                <span className="text-muted-foreground">{t.communityThread.field}</span>{" "}
                <span className="font-medium">{group.field}</span>
              </div>
              {group.university && (
                <div>
                  <span className="text-muted-foreground">{t.communityThread.university}</span>{" "}
                  <span className="font-medium">{group.university}</span>
                </div>
              )}
              <div>
                <span className="text-muted-foreground">{t.communityThread.privacy}</span>{" "}
                <span className="font-medium capitalize">
                  {group.privacy === "private"
                    ? t.communityThread.private
                    : t.communityThread.public}
                </span>
              </div>
            </div>
          </Card>
        </TabsContent>

        <TabsContent value="members">
          <Card className="border-border/70 p-6 shadow-soft">
            <p className="text-sm text-muted-foreground">
              {fill(t.communityThread.membersInCommunity, {
                count: group.members.toLocaleString(),
              })}
            </p>
          </Card>
        </TabsContent>
      </Tabs>

      <Dialog
        open={!!reportTarget}
        onOpenChange={(o) => {
          if (!o) setReportTarget(null);
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>
              {reportTarget?.type === "group"
                ? t.communityB4.reportGroup
                : t.communityThread.reportPost}
            </DialogTitle>
            <DialogDescription className="line-clamp-2">{reportTarget?.title}</DialogDescription>
          </DialogHeader>
          <div className="space-y-4">
            <div>
              <Label className="text-sm font-semibold">{t.communityThread.reason}</Label>
              <RadioGroup
                value={reportReason}
                onValueChange={(v) => setReportReason(v as ReportReason)}
                className="mt-2 space-y-2"
              >
                {REPORT_REASONS.map((r) => (
                  <label
                    key={r.id}
                    htmlFor={`cr-${r.id}`}
                    className="flex cursor-pointer items-center gap-2 rounded-lg border border-border p-2.5 text-sm hover:bg-secondary"
                  >
                    <RadioGroupItem id={`cr-${r.id}`} value={r.id} />
                    {t.communityThread.reportReasons[r.id]}
                  </label>
                ))}
              </RadioGroup>
            </div>
            <div>
              <Label htmlFor="cr-note" className="text-sm font-semibold">
                {t.communityThread.detailsLabel}
              </Label>
              <Textarea
                id="cr-note"
                value={reportNote}
                onChange={(e) => setReportNote(e.target.value)}
                placeholder={t.communityThread.detailsPlaceholder}
                className="mt-2 min-h-20"
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setReportTarget(null)}>
              {t.communityThread.cancel}
            </Button>
            <Button variant="hero" onClick={submitReport} disabled={reporting}>
              {reporting ? (
                <Loader2 className="h-4 w-4 animate-spin" />
              ) : (
                <Flag className="h-4 w-4" />
              )}{" "}
              {t.communityThread.submitReport}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </AppShell>
  );
}
