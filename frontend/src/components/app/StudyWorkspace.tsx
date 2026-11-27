/**
 * StudyWorkspace — unified student study hub.
 *
 * Hosts Summaries, Books, Flashcards, Review, Quiz, Glossary and WhatsApp
 * in one tabbed AppShell page. Tab selection, course/folder context and deck
 * identity are all synced via URL search params so deep-links and browser
 * refresh fully restore the view.
 *
 * CM-B2: Batch 2 — Unified Study Workspace (CM-B2-01 … CM-B2-08).
 */
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Link, useNavigate } from "@tanstack/react-router";
import {
  ArrowRight,
  BookMarked,
  BookOpen,
  Brain,
  CheckCircle2,
  Clock,
  Download,
  Eye,
  FileText,
  FileUp,
  Folders as FoldersIcon,
  GraduationCap,
  Languages,
  Layers,
  ListChecks,
  MessagesSquare,
  MoreVertical,
  Pencil,
  Plus,
  Search,
  Share2,
  Sparkles,
  Trash2,
  X,
  FolderInput,
} from "lucide-react";
import { toast } from "sonner";
import { AppShell } from "@/components/app/AppShell";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuSub,
  DropdownMenuSubContent,
  DropdownMenuSubTrigger,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { ReviewSession } from "@/components/app/ReviewSession";
import { PendingLectures } from "@/components/app/PendingLectures";
import {
  DeckList,
  DeckStudy,
  QuizList,
  QuizRunner,
  GlossaryPanel,
} from "@/components/app/StudyLive";
import { ApiError, toList } from "@/lib/api";
import {
  studentApi,
  type BookDto,
  type CourseDto,
  type DeckDto,
  type FolderDto,
  type QuizDto,
  type SummaryDto,
} from "@/lib/student-api";
import { announceStudentDataChange, useStudentDataRefresh } from "@/lib/student-refresh";
import { dateLocale } from "@/lib/i18n-lang";
import { currentLang } from "@/lib/i18n-lang";
import { WhatsAppStudy } from "@/components/app/WhatsAppStudy";
import { fill, useAppT, type AppDict } from "@/lib/i18n-app";

// ─── Types ───────────────────────────────────────────────────────────────────

export type WorkspaceTab =
  "summaries" | "books" | "flashcards" | "review" | "quiz" | "glossary" | "whatsapp";

type DisplaySummary = {
  id: string;
  title: string;
  course: string;
  courseId?: string;
  lecture: number;
  date: string;
  mins: number;
  status: "Completed" | "Processing";
};

function errorMessage(cause: unknown, fallback: string) {
  return cause instanceof ApiError ? cause.message : fallback;
}

function toDisplaySummary(summary: SummaryDto, generalLabel: string): DisplaySummary {
  return {
    id: String(summary.id),
    title: summary.title,
    course: summary.course?.name ?? generalLabel,
    courseId: summary.course ? String(summary.course.id) : undefined,
    lecture: summary.lecture?.lecture_no ?? 1,
    date: new Date(summary.created_at ?? Date.now()).toLocaleDateString(dateLocale(), {
      day: "2-digit",
      month: "short",
    }),
    mins: Math.round((summary.lecture?.duration_seconds ?? 0) / 60),
    status: summary.lecture?.status === "ready" ? "Completed" : "Processing",
  };
}

// ─── Books tab helpers (ported from books.tsx) ───────────────────────────────

const BOOK_LANGUAGE_CODES = ["en", "he", "ar", "fr", "es"] as const;
const OTHER_LANGUAGE = "other";
type LanguageChoice = { choice: string; other: string };

function languageLabels(t: AppDict): Record<string, string> {
  return {
    en: t.record.langEnglish,
    he: t.record.langHebrew,
    ar: t.record.langArabic,
    fr: t.record.langFrench,
    es: t.record.langSpanish,
  };
}

function languageName(t: AppDict, language?: string | null) {
  if (!language) return "";
  return languageLabels(t)[language.toLowerCase()] ?? language;
}

function choiceFromLanguage(language?: string | null): LanguageChoice {
  if (!language) return { choice: "", other: "" };
  const code = language.toLowerCase();
  if ((BOOK_LANGUAGE_CODES as readonly string[]).includes(code)) return { choice: code, other: "" };
  return { choice: OTHER_LANGUAGE, other: language };
}

function languageValue({ choice, other }: LanguageChoice): string | null {
  if (choice === OTHER_LANGUAGE) return other.trim().replace(/\s+/g, " ").slice(0, 64) || null;
  return choice || null;
}

function missingOtherLanguage({ choice, other }: LanguageChoice) {
  return choice === OTHER_LANGUAGE && !other.trim();
}

function invalidOtherLanguage({ choice, other }: LanguageChoice) {
  return choice === OTHER_LANGUAGE && !/^[\p{L}\p{M}\s\-']*$/u.test(other.trim());
}

// ─── Main workspace ──────────────────────────────────────────────────────────

export function StudyWorkspace({
  initialTab,
  initialDeck,
  initialCourse,
  initialFolder,
}: {
  initialTab?: WorkspaceTab;
  initialDeck?: string;
  initialCourse?: string;
  initialFolder?: string;
}) {
  const { t } = useAppT();
  const navigate = useNavigate();
  const tab: WorkspaceTab = initialTab ?? (initialDeck ? "flashcards" : "summaries");

  // ── Shared data (fetched once for all tabs) ─────────────────────────────
  const [rawSummaries, setRawSummaries] = useState<SummaryDto[]>([]);
  const [decks, setDecks] = useState<DeckDto[]>([]);
  const [quizzes, setQuizzes] = useState<QuizDto[]>([]);
  const [folders, setFolders] = useState<FolderDto[]>([]);
  const [courses, setCourses] = useState<CourseDto[]>([]);
  const [books, setBooks] = useState<BookDto[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  // Deck active selection (flashcards tab)
  const [activeDeck, setActiveDeck] = useState<DeckDto | null>(null);
  const [activeQuiz, setActiveQuiz] = useState<QuizDto | null>(null);

  // Summaries tab state
  const [summarySearch, setSummarySearch] = useState("");
  const [courseFilter, setCourseFilter] = useState<string | null>(initialCourse ?? null);

  // Reload counter for summaries (triggered by PendingLectures)
  const [summaryReloadCount, setSummaryReloadCount] = useState(0);

  // ── Books tab state ──────────────────────────────────────────────────────
  const bookFileRef = useRef<HTMLInputElement>(null);
  const [uploadOpen, setUploadOpen] = useState(false);
  const [uploading, setUploading] = useState(false);
  const [bookTitle, setBookTitle] = useState("");
  const [bookAuthor, setBookAuthor] = useState("");
  const [bookLanguage, setBookLanguage] = useState<LanguageChoice>({ choice: "", other: "" });
  const [bookFile, setBookFile] = useState<File | null>(null);
  const [bookDragging, setBookDragging] = useState(false);
  const [bookFormError, setBookFormError] = useState("");
  const [bookActive, setBookActive] = useState<BookDto | null>(null);
  const [bookSummaries, setBookSummaries] = useState<SummaryDto[]>([]);

  // ── Derived summaries list ───────────────────────────────────────────────
  const displaySummaries = useMemo(
    () => rawSummaries.map((s) => toDisplaySummary(s, t.shell.general)),

    [rawSummaries, t.shell.general],
  );

  const courseNames = useMemo(
    () =>
      Array.from(
        new Set([...courses.map((c) => c.name), ...displaySummaries.map((s) => s.course)]),
      ),
    [courses, displaySummaries],
  );

  const filteredSummaries = useMemo(() => {
    let list = displaySummaries;
    if (courseFilter) list = list.filter((s) => s.course === courseFilter);
    if (summarySearch.trim()) {
      const q = summarySearch.toLowerCase();
      list = list.filter((s) => s.title.toLowerCase().includes(q));
    }
    return list;
  }, [displaySummaries, courseFilter, summarySearch]);

  // ── Tab switching ────────────────────────────────────────────────────────
  function switchTab(newTab: WorkspaceTab) {
    void navigate({
      to: "/study",
      search: (prev) => ({ ...prev, tab: newTab }),
    });
  }

  // ── Open deck / quiz helpers ─────────────────────────────────────────────
  const openDeck = useCallback(
    async (deck: DeckDto) => {
      try {
        setActiveDeck(await studentApi.deck(deck.id));
      } catch (cause) {
        toast.error(errorMessage(cause, t.studyTools.openDeckFailed));
      }
    },
    [t],
  );

  async function openQuiz(quiz: QuizDto) {
    try {
      setActiveQuiz(await studentApi.quiz(quiz.id));
    } catch (cause) {
      toast.error(errorMessage(cause, t.studyTools.openQuizFailed));
    }
  }

  // ── Load all data ────────────────────────────────────────────────────────
  const loadAll = useCallback(
    () =>
      Promise.all([
        studentApi.decks(),
        studentApi.quizzes(),
        studentApi.summaries(),
        studentApi.folders(),
        studentApi.courses(),
        studentApi.books(),
      ])
        .then(([deckData, quizData, summaryData, folderData, courseData, bookData]) => {
          const nextDecks = toList(deckData);
          setDecks(nextDecks);
          setQuizzes(toList(quizData));
          setRawSummaries(toList(summaryData));
          setFolders(toList(folderData));
          setCourses(toList(courseData));
          setBooks(toList(bookData));
          if (initialDeck) {
            const deck = nextDecks.find((d) => String(d.id) === initialDeck);
            if (deck) void openDeck(deck);
          }
        })
        .catch((cause) => setError(errorMessage(cause, t.studyTools.loadFailed)))
        .finally(() => setLoading(false)),

    [initialDeck, openDeck, t],
  );

  useEffect(() => {
    void loadAll();
  }, [loadAll]);

  // Keep course filter in sync with URL param changes
  useEffect(() => {
    setCourseFilter(initialCourse ?? null);
  }, [initialCourse]);

  // Refresh when student data changes (new recording, another tab, etc.)
  useStudentDataRefresh(["summaries", "books", "courses", "folders"], () => void loadAll());

  // ── Summaries CRUD ───────────────────────────────────────────────────────
  async function renameSummary(id: string) {
    const s = displaySummaries.find((x) => x.id === id);
    if (!s) return;
    const nextTitle = window.prompt(t.summaries.renamePrompt, s.title);
    if (!nextTitle) return;
    try {
      await studentApi.updateSummary(id, { title: nextTitle });
      setRawSummaries((xs) =>
        xs.map((x) => (String(x.id) === id ? { ...x, title: nextTitle } : x)),
      );
    } catch (cause) {
      toast.error(errorMessage(cause, t.summaries.renameFailed));
    }
  }

  async function deleteSummary(id: string) {
    if (!window.confirm(t.summaries.deleteConfirm)) return;
    try {
      await studentApi.deleteSummary(id);
      setRawSummaries((xs) => xs.filter((x) => String(x.id) !== id));
      toast.success(t.summaries.deleted);
    } catch (cause) {
      toast.error(errorMessage(cause, t.summaries.deleteFailed));
    }
  }

  async function shareSummary(id: string) {
    try {
      const result = await studentApi.shareSummary(id);
      await navigator.clipboard?.writeText(result.share_url);
      toast.success(t.summaries.shareCopied);
    } catch (cause) {
      toast.error(errorMessage(cause, t.summaries.shareFailed));
    }
  }

  async function moveSummary(id: string, courseId: string | number) {
    try {
      await studentApi.moveSummary(id, { course_id: String(courseId) });
      toast.success(t.summaries.moved);
      announceStudentDataChange("summaries", "courses");
      void loadAll();
    } catch (cause) {
      toast.error(errorMessage(cause, t.summaries.moveFailed));
    }
  }

  // ── Books CRUD ───────────────────────────────────────────────────────────
  function resetBookForm() {
    setBookTitle("");
    setBookAuthor("");
    setBookLanguage({ choice: "", other: "" });
    setBookFile(null);
    setBookFormError("");
    setBookDragging(false);
    if (bookFileRef.current) bookFileRef.current.value = "";
  }

  function pickBookFile(file: File | null) {
    if (!file) return;
    if (!/\.(pdf|epub)$/i.test(file.name)) {
      setBookFormError(t.books.invalidFile);
      return;
    }
    if (file.size > 100 * 1024 * 1024) {
      setBookFormError(t.studyB5.fileTooLarge);
      return;
    }
    setBookFormError("");
    setBookFile(file);
    if (!bookTitle.trim()) setBookTitle(file.name.replace(/\.[^.]+$/, ""));
  }

  async function uploadBook() {
    if (!bookTitle.trim()) {
      setBookFormError(t.books.titleRequired);
      return;
    }
    if (!bookFile) {
      setBookFormError(t.books.fileRequired);
      return;
    }
    if (missingOtherLanguage(bookLanguage)) {
      setBookFormError(t.books.typeLanguage);
      return;
    }
    if (invalidOtherLanguage(bookLanguage)) {
      setBookFormError(t.books.languageInvalid);
      return;
    }
    setUploading(true);
    try {
      const body = new FormData();
      body.set("title", bookTitle.trim());
      if (bookAuthor.trim()) body.set("author", bookAuthor.trim());
      const langCode = languageValue(bookLanguage);
      if (langCode) body.set("language", langCode);
      body.set("file", bookFile);
      const book = await studentApi.uploadBook(body);
      setBooks((xs) => [book, ...xs.filter((x) => String(x.id) !== String(book.id))]);
      announceStudentDataChange("books");
      toast.success(t.books.uploaded);
      setUploadOpen(false);
      resetBookForm();
    } catch (cause) {
      const msg =
        cause instanceof ApiError
          ? cause.status === 422 && cause.errors?.file
            ? t.studyB5.fileRejected
            : cause.message
          : t.books.uploadFailed;
      setBookFormError(msg);
      toast.error(msg);
    } finally {
      setUploading(false);
    }
  }

  async function downloadBook(book: BookDto) {
    try {
      const result = await studentApi.downloadBook(book.id);
      window.location.assign(result.download_url);
    } catch (cause) {
      toast.error(errorMessage(cause, t.books.downloadFailed));
    }
  }

  async function deleteBook(book: BookDto) {
    if (!window.confirm(fill(t.books.deleteConfirm, { title: book.title }))) return;
    try {
      await studentApi.deleteBook(book.id);
      setBooks((xs) => xs.filter((x) => x.id !== book.id));
      toast.success(t.books.deleted);
    } catch (cause) {
      toast.error(errorMessage(cause, t.books.deleteFailed));
    }
  }

  async function viewBookUsage(book: BookDto) {
    setBookActive(book);
    try {
      setBookSummaries(toList(await studentApi.bookSummaries(book.id)));
    } catch {
      setBookSummaries([]);
    }
  }

  // ── Render ───────────────────────────────────────────────────────────────
  return (
    <AppShell
      title={t.workspace.title}
      activeLabel="Study"
      action={
        tab === "books" ? (
          <Button variant="hero" size="sm" onClick={() => setUploadOpen(true)}>
            <FileUp className="h-4 w-4" /> {t.workspace.uploadBook}
          </Button>
        ) : undefined
      }
    >
      <div className="mb-4">
        <h1 className="font-display text-2xl font-bold">{t.workspace.title}</h1>
        <p className="mt-1 text-muted-foreground">{t.workspace.headingBody}</p>
      </div>

      {loading && (
        <div className="grid min-h-48 place-items-center text-sm text-muted-foreground">
          {t.studyTools.loading}
        </div>
      )}
      {error && (
        <Card className="border-destructive/30 p-5 text-sm text-destructive" role="alert">
          {t.studyTools.loadFailed}
        </Card>
      )}

      {!loading && !error && (
        <Tabs value={tab} onValueChange={(v) => switchTab(v as WorkspaceTab)}>
          {/* Scrollable tab bar for all viewport widths */}
          <div className="overflow-x-auto">
            <TabsList className="inline-flex min-w-full gap-0.5 sm:w-auto">
              <TabsTrigger value="summaries" className="shrink-0">
                <FileText className="h-4 w-4" /> {t.summaries.title}
              </TabsTrigger>
              <TabsTrigger value="books" className="shrink-0">
                <BookMarked className="h-4 w-4" /> {t.books.title}
              </TabsTrigger>
              <TabsTrigger value="flashcards" className="shrink-0">
                <Layers className="h-4 w-4" /> {t.studyTools.tabFlashcards}
              </TabsTrigger>
              <TabsTrigger value="review" className="shrink-0">
                <Brain className="h-4 w-4" /> {t.studyTools.tabReview}
              </TabsTrigger>
              <TabsTrigger value="quiz" className="shrink-0">
                <ListChecks className="h-4 w-4" /> {t.studyTools.tabQuiz}
              </TabsTrigger>
              <TabsTrigger value="glossary" className="shrink-0">
                <BookOpen className="h-4 w-4" /> {t.studyTools.tabGlossary}
              </TabsTrigger>
              <TabsTrigger value="whatsapp" className="shrink-0">
                <MessagesSquare className="h-4 w-4" /> {t.workspace.tabWhatsApp}
              </TabsTrigger>
            </TabsList>
          </div>

          {/* ── Summaries tab ─────────────────────────────────────────── */}
          <TabsContent value="summaries" className="mt-6">
            <SummariesTab
              displaySummaries={displaySummaries}
              filteredSummaries={filteredSummaries}
              courses={courses}
              courseNames={courseNames}
              courseFilter={courseFilter}
              setCourseFilter={setCourseFilter}
              summarySearch={summarySearch}
              setSummarySearch={setSummarySearch}
              onReloaded={() => setSummaryReloadCount((n) => n + 1)}
              onRename={renameSummary}
              onDelete={deleteSummary}
              onShare={shareSummary}
              onMove={moveSummary}
            />
          </TabsContent>

          {/* ── Books tab ─────────────────────────────────────────────── */}
          <TabsContent value="books" className="mt-6">
            <BooksTab
              books={books}
              bookActive={bookActive}
              bookSummaries={bookSummaries}
              onViewUsage={viewBookUsage}
              onDownload={downloadBook}
              onDelete={deleteBook}
              onCloseUsage={() => setBookActive(null)}
              onOpenUpload={() => setUploadOpen(true)}
              reloadCount={summaryReloadCount}
            />
          </TabsContent>

          {/* ── Flashcards tab ────────────────────────────────────────── */}
          <TabsContent value="flashcards" className="mt-8">
            {activeDeck ? (
              <DeckStudy
                deck={activeDeck}
                onBack={() => setActiveDeck(null)}
                onChange={setActiveDeck}
              />
            ) : (
              <DeckList decks={decks} onOpen={openDeck} />
            )}
          </TabsContent>

          {/* ── Review tab ────────────────────────────────────────────── */}
          <TabsContent value="review" className="mt-8">
            <ReviewSession />
          </TabsContent>

          {/* ── Quiz tab ──────────────────────────────────────────────── */}
          <TabsContent value="quiz" className="mt-8">
            {activeQuiz ? (
              <QuizRunner quiz={activeQuiz} onBack={() => setActiveQuiz(null)} />
            ) : (
              <QuizList
                quizzes={quizzes}
                summaries={rawSummaries}
                folders={folders}
                onOpen={openQuiz}
                onCreated={(quiz) => setQuizzes((xs) => [quiz, ...xs])}
              />
            )}
          </TabsContent>

          {/* ── Glossary tab ──────────────────────────────────────────── */}
          <TabsContent value="glossary" className="mt-8">
            <GlossaryPanel summaries={rawSummaries} />
          </TabsContent>

          {/* ── WhatsApp tab ──────────────────────────────────────────── */}
          <TabsContent value="whatsapp" className="mt-6">
            <WhatsAppStudy />
          </TabsContent>
        </Tabs>
      )}

      {/* ── Book upload dialog ───────────────────────────────────────── */}
      <Dialog
        open={uploadOpen}
        onOpenChange={(next) => {
          if (uploading) return;
          setUploadOpen(next);
          if (!next) resetBookForm();
        }}
      >
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>{t.books.dialogTitle}</DialogTitle>
            <DialogDescription>{t.books.dialogDescription}</DialogDescription>
          </DialogHeader>
          <form
            className="space-y-4"
            onSubmit={(e) => {
              e.preventDefault();
              void uploadBook();
            }}
          >
            <div className="space-y-1.5">
              <Label htmlFor="ws-book-title">
                {t.books.titleLabel} <span className="text-destructive">*</span>
              </Label>
              <Input
                id="ws-book-title"
                required
                value={bookTitle}
                maxLength={255}
                onChange={(e) => setBookTitle(e.target.value)}
                placeholder={t.books.titlePlaceholder}
              />
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="ws-book-author">{t.books.authorLabel}</Label>
              <Input
                id="ws-book-author"
                value={bookAuthor}
                maxLength={255}
                onChange={(e) => setBookAuthor(e.target.value)}
                placeholder={t.books.optional}
              />
            </div>
            {/* Language picker */}
            <div className="space-y-1.5">
              <Label className="flex items-center gap-1.5">
                <Languages className="h-4 w-4 text-muted-foreground" /> {t.books.languageLabel}
              </Label>
              <div
                className="flex flex-wrap gap-2"
                role="radiogroup"
                aria-label={t.books.languageLabel}
              >
                {[
                  { value: "", label: t.books.languageNotSet },
                  ...BOOK_LANGUAGE_CODES.map((code) => ({
                    value: code,
                    label: languageLabels(t)[code],
                  })),
                  { value: OTHER_LANGUAGE, label: t.record.langOther },
                ].map((option) => (
                  <button
                    key={option.value || "none"}
                    type="button"
                    role="radio"
                    aria-checked={bookLanguage.choice === option.value}
                    onClick={() => setBookLanguage({ ...bookLanguage, choice: option.value })}
                    className={`rounded-full px-3 py-1 text-xs font-medium transition-colors ${bookLanguage.choice === option.value ? "bg-primary text-primary-foreground" : "bg-secondary text-secondary-foreground hover:bg-secondary/70"}`}
                  >
                    {option.label}
                  </button>
                ))}
              </div>
              {bookLanguage.choice === OTHER_LANGUAGE && (
                <Input
                  autoFocus
                  maxLength={64}
                  value={bookLanguage.other}
                  onChange={(e) => setBookLanguage({ ...bookLanguage, other: e.target.value })}
                  placeholder={t.record.otherLangPlaceholder}
                />
              )}
            </div>
            {/* File drop zone */}
            <div className="space-y-1.5">
              <Label>
                {t.books.fileLabel} <span className="text-destructive">*</span>
              </Label>
              <div
                role="button"
                tabIndex={0}
                onClick={() => bookFileRef.current?.click()}
                onKeyDown={(e) => {
                  if (e.key === "Enter" || e.key === " ") {
                    e.preventDefault();
                    bookFileRef.current?.click();
                  }
                }}
                onDragOver={(e) => {
                  e.preventDefault();
                  setBookDragging(true);
                }}
                onDragLeave={() => setBookDragging(false)}
                onDrop={(e) => {
                  e.preventDefault();
                  setBookDragging(false);
                  pickBookFile(e.dataTransfer.files?.[0] ?? null);
                }}
                className={`grid place-items-center gap-2 rounded-xl border-2 border-dashed p-6 text-center text-sm transition ${bookDragging ? "border-primary bg-secondary/60" : "border-border hover:bg-secondary/40"}`}
              >
                <FileUp className="h-6 w-6 text-muted-foreground" />
                {bookFile ? (
                  <span className="font-medium">{bookFile.name}</span>
                ) : (
                  <span className="text-muted-foreground">{t.books.dropHint}</span>
                )}
                {bookFile && (
                  <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={(e) => {
                      e.stopPropagation();
                      setBookFile(null);
                      if (bookFileRef.current) bookFileRef.current.value = "";
                    }}
                  >
                    <X className="h-4 w-4" /> {t.books.remove}
                  </Button>
                )}
              </div>
              <input
                ref={bookFileRef}
                type="file"
                accept=".pdf,.epub"
                className="hidden"
                onChange={(e) => pickBookFile(e.target.files?.[0] ?? null)}
              />
            </div>
            {bookFormError && (
              <p role="alert" className="text-sm text-destructive">
                {bookFormError}
              </p>
            )}
            <div className="flex justify-end gap-2">
              <Button
                type="button"
                variant="ghost"
                disabled={uploading}
                onClick={() => {
                  setUploadOpen(false);
                  resetBookForm();
                }}
              >
                {t.books.cancel}
              </Button>
              <Button
                type="submit"
                variant="hero"
                disabled={uploading || !bookTitle.trim() || !bookFile}
              >
                {uploading ? t.books.uploading : t.books.uploadBook}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </AppShell>
  );
}

// ─── Summaries tab ────────────────────────────────────────────────────────────

function SummariesTab({
  displaySummaries,
  filteredSummaries,
  courses,
  courseNames,
  courseFilter,
  setCourseFilter,
  summarySearch,
  setSummarySearch,
  onReloaded,
  onRename,
  onDelete,
  onShare,
  onMove,
}: {
  displaySummaries: DisplaySummary[];
  filteredSummaries: DisplaySummary[];
  courses: CourseDto[];
  courseNames: string[];
  courseFilter: string | null;
  setCourseFilter: (c: string | null) => void;
  summarySearch: string;
  setSummarySearch: (q: string) => void;
  onReloaded: () => void;
  onRename: (id: string) => Promise<void>;
  onDelete: (id: string) => Promise<void>;
  onShare: (id: string) => Promise<void>;
  onMove: (id: string, courseId: string | number) => Promise<void>;
}) {
  const { t } = useAppT();

  return (
    <div>
      {/* Search + course pills */}
      <div className="mb-5 flex flex-col gap-3">
        <div className="relative">
          <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            value={summarySearch}
            onChange={(e) => setSummarySearch(e.target.value)}
            placeholder={t.workspace.searchSummaries}
            className="ps-9"
          />
        </div>
        {/* Horizontal course filter */}
        <div className="flex flex-wrap gap-2">
          <button
            onClick={() => setCourseFilter(null)}
            className={`rounded-full px-3.5 py-1.5 text-sm font-medium transition-colors ${!courseFilter ? "bg-primary text-primary-foreground" : "bg-secondary text-foreground hover:bg-secondary/80"}`}
          >
            {t.workspace.allCourses}
          </button>
          {courseNames.map((c) => (
            <button
              key={c}
              onClick={() => setCourseFilter(c === courseFilter ? null : c)}
              className={`rounded-full px-3.5 py-1.5 text-sm font-medium transition-colors ${courseFilter === c ? "bg-primary text-primary-foreground" : "bg-secondary text-foreground hover:bg-secondary/80"}`}
            >
              {c}
            </button>
          ))}
        </div>
      </div>

      {/* Pending lectures indicator */}
      <PendingLectures onFinished={onReloaded} />

      {filteredSummaries.length === 0 && (
        <Card className="border-dashed p-10 text-center text-sm text-muted-foreground">
          {displaySummaries.length === 0 ? t.workspace.noSummaries : t.summaries.noMatch}
        </Card>
      )}

      {/* Summary grid */}
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        {filteredSummaries.map((s) => (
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
                  {s.status === "Completed" ? t.summaries.completed : t.summaries.processing}
                </Badge>
              </div>
              <p className="mt-1 text-sm text-muted-foreground">
                {fill(t.summaries.lectureMeta, { lecture: s.lecture, date: s.date, mins: s.mins })}
              </p>
              <div className="mt-3 flex items-center justify-between">
                <span className="inline-flex items-center gap-1 text-sm font-medium text-primary">
                  {t.summaries.openSummary}
                  <ArrowRight className="h-3.5 w-3.5 rtl:rotate-180" />
                </span>
                <Badge variant="secondary">{s.course}</Badge>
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
                  <DropdownMenuItem onSelect={() => void onRename(s.id)}>
                    <Pencil className="h-4 w-4" /> {t.summaries.rename}
                  </DropdownMenuItem>
                  <DropdownMenuSub>
                    <DropdownMenuSubTrigger disabled={courses.length === 0}>
                      <FolderInput className="h-4 w-4" /> {t.summaries.moveToCourse}
                    </DropdownMenuSubTrigger>
                    <DropdownMenuSubContent className="max-h-64 overflow-y-auto">
                      {courses.map((course) => (
                        <DropdownMenuItem
                          key={course.id}
                          onSelect={() => void onMove(s.id, course.id)}
                        >
                          {course.name}
                        </DropdownMenuItem>
                      ))}
                    </DropdownMenuSubContent>
                  </DropdownMenuSub>
                  <DropdownMenuItem onSelect={() => void onShare(s.id)}>
                    <Share2 className="h-4 w-4" /> {t.summaries.shareLink}
                  </DropdownMenuItem>
                  <DropdownMenuSeparator />
                  <DropdownMenuItem
                    onSelect={() => void onDelete(s.id)}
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
    </div>
  );
}

// ─── Books tab ────────────────────────────────────────────────────────────────

function BooksTab({
  books,
  bookActive,
  bookSummaries,
  onViewUsage,
  onDownload,
  onDelete,
  onCloseUsage,
  onOpenUpload,
}: {
  books: BookDto[];
  bookActive: BookDto | null;
  bookSummaries: SummaryDto[];
  onViewUsage: (book: BookDto) => Promise<void>;
  onDownload: (book: BookDto) => Promise<void>;
  onDelete: (book: BookDto) => Promise<void>;
  onCloseUsage: () => void;
  onOpenUpload: () => void;
  reloadCount: number;
}) {
  const { t } = useAppT();

  return (
    <div>
      <div className="mb-5 flex items-center justify-between">
        <div>
          <h2 className="font-display text-lg font-bold">{t.books.heading}</h2>
          <p className="text-sm text-muted-foreground">{t.books.headingBody}</p>
        </div>
        <Button variant="hero" size="sm" onClick={onOpenUpload}>
          <FileUp className="h-4 w-4" /> {t.books.uploadBook}
        </Button>
      </div>

      {books.length === 0 && (
        <Card className="border-dashed p-10 text-center text-sm text-muted-foreground">
          {t.books.empty}
        </Card>
      )}

      <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        {books.map((book) => (
          <Card key={book.id} className="min-w-0 border-border/70 p-5 shadow-soft">
            <div className="flex items-start gap-3">
              <div className="grid h-11 w-11 shrink-0 place-items-center rounded-lg bg-secondary text-primary">
                <BookMarked className="h-5 w-5" />
              </div>
              <div className="min-w-0 flex-1">
                <h2 className="truncate font-semibold">{book.title}</h2>
                <p className="text-sm text-muted-foreground">
                  {book.author || t.books.unknownAuthor}
                </p>
                <div className="mt-2 flex flex-wrap gap-2">
                  <Badge variant="secondary">{book.course?.name ?? t.shell.general}</Badge>
                  {book.language && (
                    <Badge variant="secondary" className="min-w-0 max-w-full gap-1">
                      <Languages className="h-3 w-3 shrink-0" aria-hidden />
                      <span dir="auto" className="truncate">
                        {languageName(t, book.language)}
                      </span>
                    </Badge>
                  )}
                  <Badge variant="secondary">
                    {fill(t.books.summariesCount, { count: book.summaries_count ?? 0 })}
                  </Badge>
                </div>
              </div>
            </div>
            <div className="mt-4 flex gap-2">
              <Button variant="outline" size="sm" onClick={() => void onViewUsage(book)}>
                <Eye className="h-4 w-4" /> {t.books.view}
              </Button>
              <Button
                variant="ghost"
                size="icon"
                title={t.books.download}
                onClick={() => void onDownload(book)}
              >
                <Download className="h-4 w-4" />
              </Button>
              <Button
                variant="ghost"
                size="icon"
                title={t.books.delete}
                onClick={() => void onDelete(book)}
              >
                <Trash2 className="h-4 w-4" />
              </Button>
            </div>
          </Card>
        ))}
      </div>

      {bookActive && (
        <Card className="mt-6 border-border/70 p-5 shadow-soft">
          <div className="flex items-center justify-between">
            <h2 className="font-bold">
              {fill(t.books.summariesUsing, { title: bookActive.title })}
            </h2>
            <Button variant="ghost" size="sm" onClick={onCloseUsage}>
              {t.books.close}
            </Button>
          </div>
          <div className="mt-3 space-y-2">
            {bookSummaries.map((summary) => (
              <Link
                key={summary.id}
                to="/summaries/$id"
                params={{ id: String(summary.id) }}
                className="flex items-center justify-between rounded-lg border border-border p-3 text-sm hover:bg-secondary/50"
              >
                <span>{summary.title}</span>
                <Eye className="h-4 w-4 text-muted-foreground" />
              </Link>
            ))}
            {bookSummaries.length === 0 && (
              <p className="text-sm text-muted-foreground">{t.books.notUsed}</p>
            )}
          </div>
        </Card>
      )}
    </div>
  );
}
