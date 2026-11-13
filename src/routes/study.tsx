import { createFileRoute } from "@tanstack/react-router";
import { z } from "zod";
import { StudyLive } from "@/components/app/StudyLive";

const studySearch = z.object({
  // The router JSON-parses search values, so ?deck=12 arrives as the number 12: coerce it.
  deck: z.coerce.string().optional(),
  tab: z.enum(["flashcards", "quiz", "glossary"]).optional(),
});

export const Route = createFileRoute("/study")({
  head: () => ({
    meta: [
      { title: "Study tools — Talimi" },
      { name: "description", content: "Study your Talimi flashcards and quizzes." },
      { property: "og:title", content: "Study tools — Talimi" },
      { property: "og:description", content: "Study your Talimi flashcards and quizzes." },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  validateSearch: (search: Record<string, unknown>) => studySearch.parse(search),
  component: StudyPage,
});

function StudyPage() {
  const { deck, tab } = Route.useSearch();
  return <StudyLive requestedDeck={deck} initialTab={tab} />;
}
