import { dateLocale } from "@/lib/i18n-lang";
import { useCallback, useEffect, useRef, useState } from "react";
import { createFileRoute, Link } from "@tanstack/react-router";
import { z } from "zod";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import {
  FileText,
  Search,
  Clock,
  CheckCircle2,
  ArrowRight,
  GraduationCap,
  Folders as FoldersIcon,
  MoreVertical,
  Share2,
  Pencil,
  FolderInput,
  Trash2,
  Layers,
} from "lucide-react";
import { studentApi, type CourseDto, type FolderDto, type FolderItemDto } from "@/lib/student-api";
import { PendingLectures } from "@/components/app/PendingLectures";
import { ApiError, toList } from "@/lib/api";
import { toast } from "sonner";
import { announceStudentDataChange, useStudentDataRefresh } from "@/lib/student-refresh";
import { fill, useAppT, tx } from "@/lib/i18n-app";

/** `?course=<id>` opens the page already filtered, e.g. from the dashboard. */
const summariesSearch = z.object({ course: z.string().optional(), folder: z.string().optional() });

export const Route = createFileRoute("/summaries/")({
  head: () => ({ meta: [{ title: "Summaries — Talimi" }] }),
  validateSearch: (search: Record<string, unknown>) => summariesSearch.parse(search),
  component: SummariesPage,
});

type Summary = {
  id: string;
  title: string;
  course: string;
  lecture: number;
  date: string;
  mins: number;
  status: "Completed" | "Processing";
};

const INITIAL: Summary[] = [
  {
    id: "intro-biology",
    title: "Introduction to Biology",
    course: "Biology 101",
    lecture: 1,
    date: "12 May",
    mins: 48,
    status: "Completed",
  },
  {
    id: "cell-division",
    title: "Cell Division & Mitosis",
    course: "Biology 101",
    lecture: 2,
    date: "05 May",
    mins: 41,
    status: "Completed",
  },
  {
    id: "data-trees",
    title: "Data Structures — Trees",
    course: "CS 210",
    lecture: 3,
    date: "10 May",
    mins: 62,
    status: "Completed",
  },
  {
    id: "big-o",
    title: "Big-O & Complexity",
    course: "CS 210",
    lecture: 2,
    date: "02 May",
    mins: 37,
    status: "Completed",
  },
  {
    id: "organic-chem",
    title: "Organic Chemistry Basics",
    course: "Chem 120",
    lecture: 1,
    date: "08 May",
    mins: 55,
    status: "Processing",
  },
  {
    id: "integrals",
    title: "Definite Integrals",
    course: "Calculus II",
    lecture: 4,
    date: "28 Apr",
    mins: 50,
    status: "Completed",
  },
];

function SummariesPage() {
  const { t } = useAppT();
  const { course: courseParam, folder: folderParam } = Route.useSearch();
  const [items, setItems] = useState<Summary[]>([]);
  const [folders, setFolders] = useState<FolderDto[]>([]);
  const [courses, setCourses] = useState<CourseDto[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [q, setQ] = useState("");
  const [view, setView] = useState<
    { kind: "all" } | { kind: "course"; name: string } | { kind: "folder"; id: string }
  >({ kind: "all" });
  const [folderItems, setFolderItems] = useState<FolderItemDto[]>([]);
  const [folderItemsLoading, setFolderItemsLoading] = useState(false);

  // Every course the student owns, including ones created moments ago with no summary yet.
  const courseNames = Array.from(
    new Set([...courses.map((c) => c.name), ...items.map((s) => s.course)]),
  );
  const courseCounts = Object.fromEntries(
    courseNames.map((c) => [c, items.filter((s) => s.course === c).length]),
  );

  const filtered = items.filter((s) => {
    if (view.kind === "course" && s.course !== view.name) return false;
    return s.title.toLowerCase().includes(q.toLowerCase());
  });
  const grouped =
    view.kind === "all"
      ? courseNames
          .map((c) => ({ course: c, list: filtered.filter((s) => s.course === c) }))
          .filter((g) => g.list.length)
      : [{ course: view.kind === "course" ? view.name : "", list: filtered }];

  const activeFolder =
    view.kind === "folder" ? folders.find((f) => String(f.id) === view.id) : null;
  const activeFolderId = view.kind === "folder" ? view.id : null;

  // The folder list only carries counts, so a folder's snippets are fetched
  // when it is opened rather than shipped with every folder on the page.
  const openedFolder = useRef<string | null>(null);
  const reloadFolderItems = useCallback(async () => {
    openedFolder.current = activeFolderId;
    if (!activeFolderId) {
      setFolderItems([]);
      return;
    }
    setFolderItemsLoading(true);
    try {
      const items = await studentApi.folderItems(activeFolderId);
      // Drop a response that arrived after the student opened another folder.
      if (openedFolder.current !== activeFolderId) return;
      setFolderItems(items);
    } catch {
      if (openedFolder.current === activeFolderId) setFolderItems([]);
    } finally {
      if (openedFolder.current === activeFolderId) setFolderItemsLoading(false);
    }
  }, [activeFolderId]);

  useEffect(() => {
    void reloadFolderItems();
  }, [reloadFolderItems]);
  // A highlight saved from the summary editor lands in an open folder too.
  useStudentDataRefresh(["folders"], reloadFolderItems);

  const reloadSummaries = useCallback(
    () =>
      Promise.all([studentApi.summaries(), studentApi.folders(), studentApi.courses()])
        .then(([summaryData, folderData, courseData]) => {
          setItems(
            toList(summaryData).map((summary) => ({
              id: String(summary.id),
              title: summary.title,
              course: summary.course?.name ?? t.shell.general,
              lecture: summary.lecture?.lecture_no ?? 1,
              date: new Date(summary.created_at ?? Date.now()).toLocaleDateString(dateLocale(), {
                day: "2-digit",
                month: "short",
              }),
              mins: Math.round((summary.lecture?.duration_seconds ?? 0) / 60),
              status: summary.lecture?.status === "ready" ? "Completed" : "Processing",
            })),
          );
          setFolders(toList(folderData));
          setCourses(toList(courseData));
        })
        .catch((cause) =>
          setLoadError(cause instanceof ApiError ? tx(cause.message) : t.summaries.loadFailed),
        )
        .finally(() => setLoading(false)),
    [t],
  );

  useEffect(() => {
    void reloadSummaries();
  }, [reloadSummaries]);

  // A course arrives as an id, but the view filters by name, so wait until the
  // course list has loaded. Applied once per id so it never fights a later click.
  const appliedCourse = useRef<string | null>(null);
  useEffect(() => {
    if (!courseParam || appliedCourse.current === courseParam) return;
    const match = courses.find((course) => String(course.id) === courseParam);
    if (!match) return;
    appliedCourse.current = courseParam;
    setView({ kind: "course", name: match.name });
  }, [courseParam, courses]);

  // Same for a folder, e.g. from a search hit on one of its highlights.
  const appliedFolder = useRef<string | null>(null);
  useEffect(() => {
    if (!folderParam || appliedFolder.current === folderParam) return;
    if (!folders.some((folder) => String(folder.id) === folderParam)) return;
    appliedFolder.current = folderParam;
    setView({ kind: "folder", id: folderParam });
  }, [folderParam, folders]);
  // Courses and folders created elsewhere (Record screen, folders page, another tab) appear on return.
  useStudentDataRefresh(["courses", "folders", "summaries", "books"], reloadSummaries);

  async function rename(id: string) {
    const s = items.find((x) => x.id === id);
    if (!s) return;
    const nextTitle = window.prompt(t.summaries.renamePrompt, s.title);
    if (!nextTitle) return;
    try {
      await studentApi.updateSummary(id, { title: nextTitle });
      setItems((xs) => xs.map((x) => (x.id === id ? { ...x, title: nextTitle } : x)));
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.summaries.renameFailed);
    }
  }
  async function remove(id: string) {
    if (!window.confirm(t.summaries.deleteConfirm)) return;
    try {
      await studentApi.deleteSummary(id);
      setItems((xs) => xs.filter((x) => x.id !== id));
      toast.success(t.summaries.deleted);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.summaries.deleteFailed);
    }
  }
  async function move(id: string) {
    const s = items.find((x) => x.id === id);
    if (!s) return;
    const courseId = window.prompt(t.summaries.moveCoursePrompt);
    if (!courseId) return;
    try {
      await studentApi.moveSummary(id, { course_id: courseId });
      toast.success(t.summaries.moved);
      announceStudentDataChange("summaries", "courses");
      void reloadSummaries();
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.summaries.moveFailed);
    }
  }
  async function share(id: string) {
    try {
      const result = await studentApi.shareSummary(id);
      await navigator.clipboard?.writeText(result.share_url);
      toast.success(t.summaries.shareCopied);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : t.summaries.shareFailed);
    }
  }

  return (
    <AppShell title={t.summaries.title} activeLabel="Summaries">
      <div className="grid gap-6 lg:grid-cols-[240px_1fr]">
        {/* Sidebar: courses + folders */}
        <aside className="space-y-6">
          <div>
            <div className="mb-2 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
              <GraduationCap className="h-3.5 w-3.5" /> {t.summaries.courses}
            </div>
            <div className="space-y-1">
              <button
                onClick={() => setView({ kind: "all" })}
                className={`flex w-full items-center justify-between rounded-lg px-3 py-1.5 text-sm transition-colors ${view.kind === "all" ? "bg-secondary font-semibold text-foreground" : "text-muted-foreground hover:bg-secondary/50"}`}
              >
                <span>{t.summaries.allSummaries}</span>
                <Badge variant="secondary" className="h-5">
                  {items.length}
                </Badge>
              </button>
              {courseNames.map((c) => (
                <button
                  key={c}
                  onClick={() => setView({ kind: "course", name: c })}
                  className={`flex w-full items-center justify-between rounded-lg px-3 py-1.5 text-sm transition-colors ${view.kind === "course" && view.name === c ? "bg-secondary font-semibold text-foreground" : "text-muted-foreground hover:bg-secondary/50"}`}
                >
                  <span className="truncate">{c}</span>
                  <Badge variant="secondary" className="h-5">
                    {courseCounts[c]}
                  </Badge>
                </button>
              ))}
            </div>
          </div>

          <div>
            <div className="mb-2 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
              <FoldersIcon className="h-3.5 w-3.5" /> {t.summaries.highlightFolders}
            </div>
            <div className="space-y-1">
              {folders.map((f) => (
                <button
                  key={f.id}
                  onClick={() => setView({ kind: "folder", id: String(f.id) })}
                  className={`flex w-full items-center justify-between rounded-lg px-3 py-1.5 text-sm transition-colors ${view.kind === "folder" && view.id === String(f.id) ? "bg-secondary font-semibold text-foreground" : "text-muted-foreground hover:bg-secondary/50"}`}
                >
                  <span className="flex items-center gap-2 truncate">
                    <span className={`h-2 w-2 shrink-0 rounded-full ${f.color ?? "bg-chart-1"}`} />
                    {f.name}
                  </span>
                  <Badge variant="secondary" className="h-5">
                    {f.items_count ?? f.items?.length ?? 0}
                  </Badge>
                </button>
              ))}
              <Button
                asChild
                variant="ghost"
                size="sm"
                className="mt-1 w-full justify-start text-muted-foreground"
              >
                <Link to="/folders">
                  {t.summaries.manageFolders}{" "}
                  <ArrowRight className="ms-auto h-3.5 w-3.5 rtl:rotate-180" />
                </Link>
              </Button>
            </div>
          </div>
        </aside>

        {/* Main */}
        <div>
          <div className="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center">
            <div className="relative flex-1">
              <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
              <Input
                value={q}
                onChange={(e) => setQ(e.target.value)}
                placeholder={t.summaries.searchPlaceholder}
                className="ps-9"
              />
            </div>
          </div>

          <PendingLectures onFinished={() => void reloadSummaries()} />

          {loading ? (
            <div className="grid min-h-64 place-items-center text-sm text-muted-foreground">
              {t.summaries.loading}
            </div>
          ) : loadError ? (
            <div
              role="alert"
              className="rounded-lg border border-destructive/30 p-4 text-sm text-destructive"
            >
              {loadError}
            </div>
          ) : activeFolder ? (
            <div>
              <div className="mb-4 flex items-center gap-2">
                <div
                  className={`grid h-9 w-9 place-items-center rounded-lg ${activeFolder.color ?? "bg-chart-1"} text-primary-foreground`}
                >
                  <FoldersIcon className="h-4 w-4" />
                </div>
                <div>
                  <h2 className="font-display text-lg font-bold">{activeFolder.name}</h2>
                  <p className="text-xs text-muted-foreground">
                    {fill(t.summaries.highlightedSnippets, {
                      count: folderItemsLoading
                        ? (activeFolder.items_count ?? 0)
                        : folderItems.length,
                    })}
                  </p>
                </div>
              </div>
              <div className="space-y-3">
                {folderItems.map((it) => (
                  <Card key={it.id} className="border-border/70 p-4 shadow-soft">
                    <p className="text-sm">{it.text}</p>
                    <p className="mt-1 text-xs text-muted-foreground">
                      {fill(t.summaries.fromSource, { source: it.source ?? "" })}
                    </p>
                  </Card>
                ))}
                {folderItemsLoading && folderItems.length === 0 && (
                  <div className="grid place-items-center rounded-xl border border-dashed border-border py-16 text-sm text-muted-foreground">
                    {t.summaries.loading}
                  </div>
                )}
                {!folderItemsLoading && folderItems.length === 0 && (
                  <div className="grid place-items-center rounded-xl border border-dashed border-border py-16 text-sm text-muted-foreground">
                    {t.summaries.noHighlights}
                  </div>
                )}
              </div>
            </div>
          ) : (
            <div className="space-y-8">
              {grouped.map(({ course, list }) => (
                <section key={course || "all"}>
                  {view.kind === "all" && (
                    <h2 className="mb-3 flex items-center gap-2 font-display text-lg font-bold">
                      <GraduationCap className="h-4 w-4 text-primary" /> {course}
                      <Badge variant="secondary">{list.length}</Badge>
                    </h2>
                  )}
                  <div className="grid gap-3 sm:grid-cols-2">
                    {list.map((s) => (
                      <Card
                        key={s.id}
                        className="group relative flex h-full items-start gap-4 border-border/70 p-5 shadow-soft transition-all hover:-translate-y-1 hover:shadow-card"
                      >
                        <Link
                          to="/summaries/$id"
                          params={{ id: s.id }}
                          className="absolute inset-0"
                          aria-label={fill(t.summaries.openSummaryAria, { title: s.title })}
                        />
                        <div className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-secondary text-primary">
                          <FileText className="h-5 w-5" />
                        </div>
                        <div className="min-w-0 flex-1">
                          <div className="flex items-start justify-between gap-2">
                            <p className="font-semibold leading-snug">{s.title}</p>
                            <Badge
                              variant={s.status === "Completed" ? "secondary" : "outline"}
                              className="shrink-0 gap-1"
                            >
                              {s.status === "Completed" ? (
                                <CheckCircle2 className="h-3 w-3 text-success" />
                              ) : (
                                <Clock className="h-3 w-3" />
                              )}
                              {s.status === "Completed"
                                ? t.summaries.completed
                                : t.summaries.processing}
                            </Badge>
                          </div>
                          <p className="mt-1 text-sm text-muted-foreground">
                            {fill(t.summaries.lectureMeta, {
                              lecture: s.lecture,
                              date: s.date,
                              mins: s.mins,
                            })}
                          </p>
                          <div className="mt-3 flex items-center justify-between">
                            <span className="inline-flex items-center gap-1 text-sm font-medium text-primary">
                              {t.summaries.openSummary}{" "}
                              <ArrowRight className="h-3.5 w-3.5 rtl:rotate-180" />
                            </span>
                            <Link
                              to="/study"
                              className="relative z-10 inline-flex items-center gap-1 rounded-full bg-secondary px-2.5 py-1 text-xs font-medium text-secondary-foreground hover:bg-secondary/80"
                            >
                              <Layers className="h-3 w-3" /> {t.summaries.flashcards}
                            </Link>
                          </div>
                        </div>
                        <div className="relative z-10">
                          <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                              <Button variant="ghost" size="icon" className="h-8 w-8">
                                <MoreVertical className="h-4 w-4" />
                              </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                              <DropdownMenuItem onSelect={() => void rename(s.id)}>
                                <Pencil className="h-4 w-4" /> {t.summaries.rename}
                              </DropdownMenuItem>
                              <DropdownMenuItem onSelect={() => void move(s.id)}>
                                <FolderInput className="h-4 w-4" /> {t.summaries.moveToCourse}
                              </DropdownMenuItem>
                              <DropdownMenuItem onSelect={() => void share(s.id)}>
                                <Share2 className="h-4 w-4" /> {t.summaries.shareLink}
                              </DropdownMenuItem>
                              <DropdownMenuSeparator />
                              <DropdownMenuItem
                                onSelect={() => void remove(s.id)}
                                className="text-destructive focus:text-destructive"
                              >
                                <Trash2 className="h-4 w-4" /> {t.summaries.delete}
                              </DropdownMenuItem>
                            </DropdownMenuContent>
                          </DropdownMenu>
                        </div>
                      </Card>
                    ))}
                  </div>
                </section>
              ))}
              {filtered.length === 0 && (
                <div className="grid place-items-center py-20 text-center">
                  <p className="text-muted-foreground">{t.summaries.noMatch}</p>
                </div>
              )}
            </div>
          )}
        </div>
      </div>
    </AppShell>
  );
}
