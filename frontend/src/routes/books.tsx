import { useCallback, useEffect, useRef, useState } from "react";
import { createFileRoute, Link } from "@tanstack/react-router";
import {
  BookMarked,
  Download,
  Eye,
  FileUp,
  Languages,
  PenLine,
  Pencil,
  Trash2,
  UploadCloud,
  X,
} from "lucide-react";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { studentApi, type BookDto, type SummaryDto } from "@/lib/student-api";
import { ApiError, toList } from "@/lib/api";
import { announceStudentDataChange, useStudentDataRefresh } from "@/lib/student-refresh";
import { toast } from "sonner";
import { fill, useAppT, type AppDict } from "@/lib/i18n-app";

export const Route = createFileRoute("/books")({
  head: () => ({
    meta: [
      { title: "My Books — Talimi" },
      { name: "description", content: "Manage course reference books used by Talimi summaries." },
      { property: "og:title", content: "My Books — Talimi" },
      {
        property: "og:description",
        content: "Manage course reference books used by Talimi summaries.",
      },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: BooksPage,
});

/**
 * Book language, same contract as the Record screen's lecture language: a known
 * code, or a language name typed after picking "Other" (max 64 characters).
 */
const BOOK_LANGUAGE_CODES = ["en", "he", "ar", "fr", "es"] as const;
const OTHER_LANGUAGE = "other";

function languageLabels(t: AppDict): Record<string, string> {
  return {
    en: t.record.langEnglish,
    he: t.record.langHebrew,
    ar: t.record.langArabic,
    fr: t.record.langFrench,
    es: t.record.langSpanish,
  };
}

/** Display text for a stored language: a translated name for codes, the typed name otherwise. */
function languageName(t: AppDict, language?: string | null) {
  if (!language) return "";
  return languageLabels(t)[language.toLowerCase()] ?? language;
}

type LanguageChoice = { choice: string; other: string };

function choiceFromLanguage(language?: string | null): LanguageChoice {
  if (!language) return { choice: "", other: "" };
  const code = language.toLowerCase();
  if ((BOOK_LANGUAGE_CODES as readonly string[]).includes(code)) return { choice: code, other: "" };
  return { choice: OTHER_LANGUAGE, other: language };
}

/** The API value for a choice: null when unset, the trimmed name for "Other". */
function languageValue({ choice, other }: LanguageChoice): string | null {
  if (choice === OTHER_LANGUAGE) return other.trim().replace(/\s+/g, " ").slice(0, 64) || null;
  return choice || null;
}

function missingOtherLanguage({ choice, other }: LanguageChoice) {
  return choice === OTHER_LANGUAGE && !other.trim();
}

/** Same rule as the API: a typed language name is letters, spaces, hyphens and apostrophes. */
function invalidOtherLanguage({ choice, other }: LanguageChoice) {
  return choice === OTHER_LANGUAGE && !/^[\p{L}\p{M}\s\-']*$/u.test(other.trim());
}

function BookLanguageField({
  t,
  value,
  onChange,
}: {
  t: AppDict;
  value: LanguageChoice;
  onChange: (next: LanguageChoice) => void;
}) {
  const labels = languageLabels(t);
  const options = [
    { value: "", label: t.books.languageNotSet },
    ...BOOK_LANGUAGE_CODES.map((code) => ({ value: code, label: labels[code] })),
    { value: OTHER_LANGUAGE, label: t.record.langOther },
  ];
  return (
    <div className="space-y-1.5">
      <Label className="flex items-center gap-1.5">
        <Languages className="h-4 w-4 text-muted-foreground" /> {t.books.languageLabel}
      </Label>
      <div className="flex flex-wrap gap-2" role="radiogroup" aria-label={t.books.languageLabel}>
        {options.map((option) => (
          <button
            key={option.value || "none"}
            type="button"
            role="radio"
            aria-checked={value.choice === option.value}
            onClick={() => onChange({ ...value, choice: option.value })}
            className={`rounded-full px-3 py-1 text-xs font-medium transition-colors ${value.choice === option.value ? "bg-primary text-primary-foreground" : "bg-secondary text-secondary-foreground hover:bg-secondary/70"}`}
          >
            {option.label}
          </button>
        ))}
      </div>
      {value.choice === OTHER_LANGUAGE && (
        <div className="relative mt-2">
          <PenLine className="pointer-events-none absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
          <Input
            autoFocus
            className="ps-9"
            maxLength={64}
            value={value.other}
            onChange={(event) => onChange({ ...value, other: event.target.value })}
            placeholder={t.record.otherLangPlaceholder}
            aria-label={t.books.languageLabel}
          />
        </div>
      )}
    </div>
  );
}

function BooksPage() {
  const { t } = useAppT();
  const inputRef = useRef<HTMLInputElement>(null);
  const [books, setBooks] = useState<BookDto[]>([]);
  const [summaries, setSummaries] = useState<SummaryDto[]>([]);
  const [active, setActive] = useState<BookDto | null>(null);
  const [loading, setLoading] = useState(true);
  const [uploading, setUploading] = useState(false);
  const [error, setError] = useState("");
  const [open, setOpen] = useState(false);
  const [title, setTitle] = useState("");
  const [author, setAuthor] = useState("");
  const [language, setLanguage] = useState<LanguageChoice>({ choice: "", other: "" });
  const [file, setFile] = useState<File | null>(null);
  const [dragging, setDragging] = useState(false);
  const [formError, setFormError] = useState("");
  const [editing, setEditing] = useState<BookDto | null>(null);
  const [editTitle, setEditTitle] = useState("");
  const [editAuthor, setEditAuthor] = useState("");
  const [editLanguage, setEditLanguage] = useState<LanguageChoice>({ choice: "", other: "" });
  const [editError, setEditError] = useState("");
  const [saving, setSaving] = useState(false);

  const loadBooks = useCallback(
    () =>
      studentApi
        .books()
        .then((result) => {
          setBooks(toList(result));
          setError("");
        })
        .catch((cause) => setError(cause instanceof ApiError ? cause.message : t.books.loadFailed))
        .finally(() => setLoading(false)),
    [t],
  );

  useEffect(() => {
    void loadBooks();
  }, [loadBooks]);
  // A book uploaded or edited on another screen, or in another tab, shows up without a reload.
  useStudentDataRefresh(["books"], loadBooks);

  function resetForm() {
    setTitle("");
    setAuthor("");
    setLanguage({ choice: "", other: "" });
    setFile(null);
    setFormError("");
    setDragging(false);
    if (inputRef.current) inputRef.current.value = "";
  }

  function pickFile(next: File | null) {
    if (!next) return;
    if (!/\.(pdf|epub)$/i.test(next.name)) {
      setFormError(t.books.invalidFile);
      return;
    }
    if (next.size > 100 * 1024 * 1024) {
      setFormError(t.studyB5.fileTooLarge);
      return;
    }
    setFormError("");
    setFile(next);
    if (!title.trim()) setTitle(next.name.replace(/\.[^.]+$/, ""));
  }

  async function upload() {
    if (!title.trim()) {
      setFormError(t.books.titleRequired);
      return;
    }
    if (!file) {
      setFormError(t.books.fileRequired);
      return;
    }
    if (missingOtherLanguage(language)) {
      setFormError(t.books.typeLanguage);
      return;
    }
    if (invalidOtherLanguage(language)) {
      setFormError(t.books.languageInvalid);
      return;
    }
    setUploading(true);
    try {
      const body = new FormData();
      body.set("title", title.trim());
      if (author.trim()) body.set("author", author.trim());
      const languageCode = languageValue(language);
      if (languageCode) body.set("language", languageCode);
      body.set("file", file);
      const book = await studentApi.uploadBook(body);
      setBooks((items) => [book, ...items.filter((item) => String(item.id) !== String(book.id))]);
      announceStudentDataChange("books");
      toast.success(t.books.uploaded);
      setOpen(false);
      resetForm();
    } catch (cause) {
      // Server-side file rejections arrive as English text; show the localised hint instead.
      const message =
        cause instanceof ApiError
          ? cause.status === 422 && cause.errors?.file
            ? t.studyB5.fileRejected
            : cause.message
          : t.books.uploadFailed;
      setFormError(message);
      toast.error(message);
    } finally {
      setUploading(false);
    }
  }

  function startEdit(book: BookDto) {
    setEditing(book);
    setEditTitle(book.title);
    setEditAuthor(book.author ?? "");
    setEditLanguage(choiceFromLanguage(book.language));
    setEditError("");
  }

  async function saveEdit() {
    if (!editing) return;
    if (!editTitle.trim()) {
      setEditError(t.books.titleRequired);
      return;
    }
    if (missingOtherLanguage(editLanguage)) {
      setEditError(t.books.typeLanguage);
      return;
    }
    if (invalidOtherLanguage(editLanguage)) {
      setEditError(t.books.languageInvalid);
      return;
    }
    setSaving(true);
    try {
      const book = await studentApi.updateBook(editing.id, {
        title: editTitle.trim(),
        author: editAuthor.trim() || null,
        language: languageValue(editLanguage),
      });
      setBooks((items) =>
        items.map((item) => (String(item.id) === String(book.id) ? { ...item, ...book } : item)),
      );
      setActive((current) =>
        current && String(current.id) === String(book.id) ? { ...current, ...book } : current,
      );
      // Other screens (Record, Summaries) keep their own book lists.
      announceStudentDataChange("books");
      toast.success(t.books.updated);
      setEditing(null);
    } catch (cause) {
      const message = cause instanceof ApiError ? cause.message : t.books.updateFailed;
      setEditError(message);
      toast.error(message);
    } finally {
      setSaving(false);
    }
  }

  async function viewUsage(book: BookDto) {
    setActive(book);
    try {
      setSummaries(toList(await studentApi.bookSummaries(book.id)));
    } catch (cause) {
      setSummaries([]);
      toast.error(cause instanceof ApiError ? cause.message : t.books.relatedFailed);
    }
  }

  async function remove(book: BookDto) {
    if (!window.confirm(fill(t.books.deleteConfirm, { title: book.title }))) return;
    try {
      await studentApi.deleteBook(book.id);
      setBooks((items) => items.filter((item) => item.id !== book.id));
      toast.success(t.books.deleted);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? cause.message : t.books.deleteFailed);
    }
  }

  async function download(book: BookDto) {
    try {
      const result = await studentApi.downloadBook(book.id);
      window.location.assign(result.download_url);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? cause.message : t.books.downloadFailed);
    }
  }

  return (
    <AppShell
      title={t.books.title}
      activeLabel="My Books"
      action={
        <Button variant="hero" size="sm" onClick={() => setOpen(true)}>
          <FileUp className="h-4 w-4" /> {t.books.uploadBook}
        </Button>
      }
    >
      <div className="mb-6">
        <h1 className="font-display text-2xl font-bold">{t.books.heading}</h1>
        <p className="mt-1 text-muted-foreground">{t.books.headingBody}</p>
      </div>
      {loading && (
        <div className="grid min-h-48 place-items-center text-sm text-muted-foreground">
          {t.books.loading}
        </div>
      )}
      {error && (
        <p role="alert" className="mb-4 text-sm text-destructive">
          {error}
        </p>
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
                      <span className="sr-only">{t.books.languageLabel}: </span>
                      <span dir="auto" className="truncate" title={languageName(t, book.language)}>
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
              <Button variant="outline" size="sm" onClick={() => void viewUsage(book)}>
                <Eye className="h-4 w-4" /> {t.books.view}
              </Button>
              <Button
                variant="ghost"
                size="icon"
                title={t.books.edit}
                aria-label={t.books.edit}
                onClick={() => startEdit(book)}
              >
                <Pencil className="h-4 w-4" />
              </Button>
              <Button
                variant="ghost"
                size="icon"
                title={t.books.download}
                onClick={() => void download(book)}
              >
                <Download className="h-4 w-4" />
              </Button>
              <Button
                variant="ghost"
                size="icon"
                title={t.books.delete}
                onClick={() => void remove(book)}
              >
                <Trash2 className="h-4 w-4" />
              </Button>
            </div>
          </Card>
        ))}
      </div>
      {!loading && !error && books.length === 0 && (
        <Card className="border-dashed p-10 text-center text-sm text-muted-foreground">
          {t.books.empty}
        </Card>
      )}
      {active && (
        <Card className="mt-6 border-border/70 p-5 shadow-soft">
          <div className="flex items-center justify-between">
            <h2 className="font-bold">{fill(t.books.summariesUsing, { title: active.title })}</h2>
            <Button variant="ghost" size="sm" onClick={() => setActive(null)}>
              {t.books.close}
            </Button>
          </div>
          <div className="mt-3 space-y-2">
            {summaries.map((summary) => (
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
            {summaries.length === 0 && (
              <p className="text-sm text-muted-foreground">{t.books.notUsed}</p>
            )}
          </div>
        </Card>
      )}

      <Dialog
        open={open}
        onOpenChange={(next) => {
          if (uploading) return;
          setOpen(next);
          if (!next) resetForm();
        }}
      >
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>{t.books.dialogTitle}</DialogTitle>
            <DialogDescription>{t.books.dialogDescription}</DialogDescription>
          </DialogHeader>
          <form
            className="space-y-4"
            onSubmit={(event) => {
              event.preventDefault();
              void upload();
            }}
          >
            <div className="space-y-1.5">
              <Label htmlFor="book-title">
                {t.books.titleLabel} <span className="text-destructive">*</span>
              </Label>
              <Input
                id="book-title"
                required
                value={title}
                maxLength={255}
                onChange={(event) => setTitle(event.target.value)}
                placeholder={t.books.titlePlaceholder}
              />
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="book-author">{t.books.authorLabel}</Label>
              <Input
                id="book-author"
                value={author}
                maxLength={255}
                onChange={(event) => setAuthor(event.target.value)}
                placeholder={t.books.optional}
              />
            </div>
            <BookLanguageField t={t} value={language} onChange={setLanguage} />
            <div className="space-y-1.5">
              <Label>
                {t.books.fileLabel} <span className="text-destructive">*</span>
              </Label>
              <div
                role="button"
                tabIndex={0}
                onClick={() => inputRef.current?.click()}
                onKeyDown={(event) => {
                  if (event.key === "Enter" || event.key === " ") {
                    event.preventDefault();
                    inputRef.current?.click();
                  }
                }}
                onDragOver={(event) => {
                  event.preventDefault();
                  setDragging(true);
                }}
                onDragLeave={() => setDragging(false)}
                onDrop={(event) => {
                  event.preventDefault();
                  setDragging(false);
                  pickFile(event.dataTransfer.files?.[0] ?? null);
                }}
                className={`grid place-items-center gap-2 rounded-xl border-2 border-dashed p-6 text-center text-sm transition ${dragging ? "border-primary bg-secondary/60" : "border-border hover:bg-secondary/40"}`}
              >
                <UploadCloud className="h-6 w-6 text-muted-foreground" />
                {file ? (
                  <span className="font-medium">{file.name}</span>
                ) : (
                  <span className="text-muted-foreground">{t.books.dropHint}</span>
                )}
                {file && (
                  <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={(event) => {
                      event.stopPropagation();
                      setFile(null);
                      if (inputRef.current) inputRef.current.value = "";
                    }}
                  >
                    <X className="h-4 w-4" /> {t.books.remove}
                  </Button>
                )}
              </div>
              <input
                ref={inputRef}
                type="file"
                accept=".pdf,.epub"
                className="hidden"
                onChange={(event) => pickFile(event.target.files?.[0] ?? null)}
              />
            </div>
            {formError && (
              <p role="alert" className="text-sm text-destructive">
                {formError}
              </p>
            )}
            <div className="flex justify-end gap-2">
              <Button
                type="button"
                variant="ghost"
                disabled={uploading}
                onClick={() => {
                  setOpen(false);
                  resetForm();
                }}
              >
                {t.books.cancel}
              </Button>
              <Button type="submit" variant="hero" disabled={uploading || !title.trim() || !file}>
                {uploading ? t.books.uploading : t.books.uploadBook}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog
        open={editing !== null}
        onOpenChange={(next) => {
          if (saving) return;
          if (!next) setEditing(null);
        }}
      >
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>{t.books.editTitle}</DialogTitle>
            <DialogDescription>{t.books.editDescription}</DialogDescription>
          </DialogHeader>
          <form
            className="space-y-4"
            onSubmit={(event) => {
              event.preventDefault();
              void saveEdit();
            }}
          >
            <div className="space-y-1.5">
              <Label htmlFor="edit-book-title">
                {t.books.titleLabel} <span className="text-destructive">*</span>
              </Label>
              <Input
                id="edit-book-title"
                required
                value={editTitle}
                maxLength={255}
                onChange={(event) => setEditTitle(event.target.value)}
                placeholder={t.books.titlePlaceholder}
              />
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="edit-book-author">{t.books.authorLabel}</Label>
              <Input
                id="edit-book-author"
                value={editAuthor}
                maxLength={255}
                onChange={(event) => setEditAuthor(event.target.value)}
                placeholder={t.books.optional}
              />
            </div>
            <BookLanguageField t={t} value={editLanguage} onChange={setEditLanguage} />
            {editError && (
              <p role="alert" className="text-sm text-destructive">
                {editError}
              </p>
            )}
            <div className="flex justify-end gap-2">
              <Button
                type="button"
                variant="ghost"
                disabled={saving}
                onClick={() => setEditing(null)}
              >
                {t.books.cancel}
              </Button>
              <Button type="submit" variant="hero" disabled={saving || !editTitle.trim()}>
                {saving ? t.books.saving : t.books.save}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </AppShell>
  );
}
