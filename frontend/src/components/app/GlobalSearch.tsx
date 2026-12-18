import { useEffect, useId, useMemo, useRef, useState } from "react";
import { useNavigate } from "@tanstack/react-router";
import {
  Search,
  FileText,
  FolderOpen,
  BookMarked,
  Layers,
  Loader2,
  Folders,
  Highlighter,
  ListChecks,
  BookA,
  CalendarClock,
  Sticker,
  MessagesSquare,
  Users,
} from "lucide-react";
import { Input } from "@/components/ui/input";
import { cn } from "@/lib/utils";
import { studentApi, type SearchResultsDto } from "@/lib/student-api";
import { ApiError } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { fill, useAppT, tx } from "@/lib/i18n-app";

type Hit = {
  key: string;
  group: string;
  title: string;
  subtitle?: string;
  icon: typeof FileText;
  go: () => void;
};

const DEBOUNCE_MS = 250;

/**
 * Top-bar search across the signed-in user's summaries, courses, books and
 * flashcard decks. Results open with the mouse, the arrow keys + Enter, or
 * Enter alone for the first match.
 */
export function GlobalSearch({ className }: { className?: string }) {
  const navigate = useNavigate();
  const { t, lang } = useAppT();
  const { user } = useAuth();
  // PROVIDER-G-7: providers search sessions, students and community, not summaries/courses/books.
  const providerPlaceholder = {
    en: "Search sessions, students, community…",
    he: "חיפוש מפגשים, סטודנטים, קהילה…",
    ar: "ابحث في الجلسات والطلاب والمجتمع…",
  } as Record<string, string>;
  const placeholder =
    user?.role === "mentor" ? (providerPlaceholder[lang] ?? providerPlaceholder.en) : t.shell.searchPlaceholder;
  const listId = useId();
  const [query, setQuery] = useState("");
  const [results, setResults] = useState<SearchResultsDto | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(0);
  const rootRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    const q = query.trim();
    if (q.length < 2) {
      setResults(null);
      setLoading(false);
      setError("");
      return;
    }
    const controller = new AbortController();
    setLoading(true);
    const timer = window.setTimeout(() => {
      studentApi
        .search(q, controller.signal)
        .then((data) => {
          setResults(data);
          setError("");
          setActive(0);
        })
        .catch((cause) => {
          if (controller.signal.aborted) return;
          setError(cause instanceof ApiError ? tx(cause.message) : "failed");
        })
        .finally(() => {
          if (!controller.signal.aborted) setLoading(false);
        });
    }, DEBOUNCE_MS);
    return () => {
      controller.abort();
      window.clearTimeout(timer);
    };
  }, [query]);

  // Close on outside click.
  useEffect(() => {
    if (!open) return;
    function onPointerDown(event: PointerEvent) {
      if (!rootRef.current?.contains(event.target as Node)) setOpen(false);
    }
    document.addEventListener("pointerdown", onPointerDown);
    return () => document.removeEventListener("pointerdown", onPointerDown);
  }, [open]);

  const hits = useMemo<Hit[]>(() => {
    if (!results) return [];
    const close = () => {
      setOpen(false);
      setQuery("");
    };
    return [
      ...results.summaries.map((s) => ({
        key: `summary-${s.id}`,
        group: t.shell.groupSummaries,
        title: s.title,
        // A match inside the body shows the passage, so the hit explains itself.
        subtitle: s.snippet ?? s.course ?? t.shell.general,
        icon: FileText,
        go: () => {
          close();
          navigate({ to: "/summaries/$id", params: { id: String(s.id) } });
        },
      })),
      ...results.courses.map((c) => ({
        key: `course-${c.id}`,
        group: t.shell.groupCourses,
        title: c.name,
        subtitle: t.shell.course,
        icon: FolderOpen,
        go: () => {
          close();
          navigate({ to: "/summaries" });
        },
      })),
      ...results.books.map((b) => ({
        key: `book-${b.id}`,
        group: t.shell.groupBooks,
        title: b.title,
        subtitle: b.author ?? t.shell.book,
        icon: BookMarked,
        go: () => {
          close();
          navigate({ to: "/books" });
        },
      })),
      ...results.decks.map((d) => ({
        key: `deck-${d.id}`,
        group: t.shell.groupDecks,
        title: d.name,
        subtitle:
          d.cards_count != null ? fill(t.shell.cards, { count: d.cards_count }) : t.shell.deck,
        icon: Layers,
        go: () => {
          close();
          navigate({ to: "/study", search: { deck: String(d.id), tab: "flashcards" } });
        },
      })),
      ...(results.folders ?? []).map((f) => ({
        key: `folder-${f.id}`,
        group: t.shell.groupFolders,
        title: f.name,
        subtitle:
          f.items_count != null
            ? fill(t.shell.highlights, { count: f.items_count })
            : t.shell.folder,
        icon: Folders,
        go: () => {
          close();
          navigate({ to: "/summaries", search: { folder: String(f.id) } });
        },
      })),
      ...(results.highlights ?? []).map((h) => ({
        key: `highlight-${h.id}`,
        group: t.shell.groupHighlights,
        title: h.text,
        subtitle: h.folder ? fill(t.shell.inFolder, { folder: h.folder }) : (h.source ?? ""),
        icon: Highlighter,
        go: () => {
          close();
          navigate({ to: "/summaries", search: { folder: String(h.folder_id) } });
        },
      })),
      ...(results.flashcards ?? []).map((c) => ({
        key: `card-${c.id}`,
        group: t.shell.groupFlashcards,
        title: c.front,
        subtitle: c.deck ? fill(t.shell.inDeck, { deck: c.deck }) : t.shell.deck,
        icon: Sticker,
        go: () => {
          close();
          navigate({ to: "/study", search: { deck: String(c.deck_id), tab: "flashcards" } });
        },
      })),
      ...(results.quizzes ?? []).map((q) => ({
        key: `quiz-${q.id}`,
        group: t.shell.groupQuizzes,
        title: q.title,
        subtitle: t.shell.quiz,
        icon: ListChecks,
        go: () => {
          close();
          navigate({ to: "/study", search: { tab: "quiz" } });
        },
      })),
      ...(results.glossary ?? []).map((g) => ({
        key: `term-${g.id}`,
        group: t.shell.groupGlossary,
        title: g.term,
        subtitle: g.definition,
        icon: BookA,
        go: () => {
          close();
          navigate({ to: "/study", search: { tab: "glossary" } });
        },
      })),
      ...(results.sessions ?? []).map((se) => ({
        key: `session-${se.id}`,
        group: t.shell.groupSessions,
        title: se.topic || t.calendar.session,
        subtitle: se.with ? fill(t.shell.sessionWith, { name: se.with }) : se.status,
        icon: CalendarClock,
        go: () => {
          close();
          navigate({ to: "/sessions" });
        },
      })),
      ...(results.threads ?? []).map((th) => ({
        key: `thread-${th.id}`,
        group: t.shell.groupThreads,
        title: th.title,
        subtitle: fill(t.shell.replies, { count: th.replies_count ?? 0 }),
        icon: MessagesSquare,
        go: () => {
          close();
          navigate({ to: "/community", search: { thread: Number(th.id) } });
        },
      })),
      ...(results.providers ?? []).map((pr) => ({
        key: `provider-${pr.id}`,
        group: t.shell.groupProviders,
        title: pr.name ?? pr.profession ?? "",
        subtitle: [pr.profession, pr.field].filter(Boolean).join(" · "),
        icon: Users,
        go: () => {
          close();
          navigate({ to: "/mentors/$id", params: { id: pr.slug } });
        },
      })),
    ];
  }, [results, navigate, t]);

  const showPanel = open && query.trim().length >= 2;
  const grouped = useMemo(() => {
    const map = new Map<string, { hit: Hit; index: number }[]>();
    hits.forEach((hit, index) => {
      const list = map.get(hit.group) ?? [];
      list.push({ hit, index });
      map.set(hit.group, list);
    });
    return [...map.entries()];
  }, [hits]);

  function onKeyDown(event: React.KeyboardEvent<HTMLInputElement>) {
    if (event.key === "Escape") {
      setOpen(false);
      (event.target as HTMLInputElement).blur();
      return;
    }
    if (!hits.length) {
      if (event.key === "Enter") event.preventDefault();
      return;
    }
    if (event.key === "ArrowDown") {
      event.preventDefault();
      setOpen(true);
      setActive((i) => (i + 1) % hits.length);
    } else if (event.key === "ArrowUp") {
      event.preventDefault();
      setOpen(true);
      setActive((i) => (i - 1 + hits.length) % hits.length);
    } else if (event.key === "Enter") {
      event.preventDefault();
      (hits[active] ?? hits[0]).go();
    }
  }

  return (
    <div ref={rootRef} className={cn("relative", className)}>
      <Search className="pointer-events-none absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
      <Input
        type="search"
        name="talimi-global-search"
        autoComplete="off"
        data-lpignore="true"
        role="combobox"
        aria-expanded={showPanel}
        aria-controls={listId}
        aria-autocomplete="list"
        aria-activedescendant={
          showPanel && hits[active] ? `${listId}-${hits[active].key}` : undefined
        }
        placeholder={placeholder}
        className="h-9 w-56 ps-9 lg:w-72"
        value={query}
        onChange={(event) => {
          setQuery(event.target.value);
          setOpen(true);
        }}
        onFocus={() => setOpen(true)}
        onKeyDown={onKeyDown}
      />
      {loading && (
        <Loader2 className="absolute end-3 top-1/2 h-4 w-4 -translate-y-1/2 animate-spin text-muted-foreground" />
      )}

      {showPanel && (
        <div
          id={listId}
          role="listbox"
          className="absolute end-0 top-11 z-50 max-h-[70vh] w-80 overflow-y-auto rounded-2xl border border-border bg-background p-1.5 shadow-glow lg:w-96"
        >
          {error && (
            <p className="px-3 py-4 text-sm text-destructive">
              {error === "failed" ? t.shell.searchFailed : error}
            </p>
          )}
          {!error && !loading && results && hits.length === 0 && (
            <p className="px-3 py-4 text-sm text-muted-foreground">
              {fill(t.shell.searchNoMatch, { query: results.query })}
            </p>
          )}
          {!error && loading && hits.length === 0 && (
            <p className="px-3 py-4 text-sm text-muted-foreground">{t.shell.searching}</p>
          )}
          {grouped.map(([group, entries]) => (
            <div key={group} className="py-1">
              <p className="px-3 py-1 text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">
                {group}
              </p>
              {entries.map(({ hit, index }) => (
                <button
                  key={hit.key}
                  id={`${listId}-${hit.key}`}
                  type="button"
                  role="option"
                  aria-selected={index === active}
                  onMouseEnter={() => setActive(index)}
                  onMouseDown={(event) => event.preventDefault()}
                  onClick={hit.go}
                  className={cn(
                    "flex w-full items-center gap-3 rounded-xl px-3 py-2 text-start transition-colors",
                    index === active ? "bg-secondary" : "hover:bg-secondary/60",
                  )}
                >
                  <span className="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-secondary text-primary">
                    <hit.icon className="h-4 w-4" />
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="block truncate text-sm font-semibold">{hit.title}</span>
                    {hit.subtitle && (
                      <span className="block truncate text-xs text-muted-foreground">
                        {hit.subtitle}
                      </span>
                    )}
                  </span>
                </button>
              ))}
            </div>
          ))}
          {hits.length > 0 && (
            <p className="border-t border-border px-3 py-2 text-[11px] text-muted-foreground">
              {t.shell.searchHint}
            </p>
          )}
        </div>
      )}
    </div>
  );
}
