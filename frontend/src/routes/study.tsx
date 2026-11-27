import { createFileRoute } from "@tanstack/react-router";
import { z } from "zod";
import { StudyWorkspace, type WorkspaceTab } from "@/components/app/StudyWorkspace";

/**
 * /study — unified student study workspace.
 *
 * Search params:
 *  tab      — active workspace tab (default: summaries)
 *  deck     — open this flashcard deck ID directly (flashcards tab)
 *  course   — pre-filter summaries by course ID
 *  folder   — pre-filter summaries by folder ID
 *
 * Old routes /summaries, /books, /whatsapp-summaries remain functional so
 * bookmarks keep working. The sidebar now points here instead of those pages.
 */
const studySearch = z.object({
  deck: z.coerce.string().optional(),
  tab: z
    .enum(["summaries", "books", "flashcards", "review", "quiz", "glossary", "whatsapp"])
    .optional(),
  course: z.string().optional(),
  folder: z.string().optional(),
});

export const Route = createFileRoute("/study")({
  head: () => ({
    meta: [
      { title: "Study — Talimi" },
      {
        name: "description",
        content: "Your summaries, books, flashcards, quizzes and glossary — all in one place.",
      },
      { property: "og:title", content: "Study — Talimi" },
      {
        property: "og:description",
        content: "Your summaries, books, flashcards, quizzes and glossary — all in one place.",
      },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  validateSearch: (search: Record<string, unknown>) => studySearch.parse(search),
  component: StudyPage,
});

function StudyPage() {
  const { deck, tab, course, folder } = Route.useSearch();
  return (
    <StudyWorkspace
      initialTab={tab as WorkspaceTab | undefined}
      initialDeck={deck}
      initialCourse={course}
      initialFolder={folder}
    />
  );
}
