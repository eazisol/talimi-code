import { createFileRoute, Link } from "@tanstack/react-router";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { PageHeader } from "@/components/marketing/PageHeader";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import {
  Mic,
  Upload,
  Sparkles,
  PenLine,
  Highlighter,
  Layers,
  ListChecks,
  BookOpen,
  FolderArchive,
  FileDown,
  Users,
  CalendarClock,
} from "lucide-react";
import { useI18n } from "@/lib/i18n";

export const Route = createFileRoute("/features")({
  head: () => ({
    meta: [
      { title: "Features — Talimi" },
      {
        name: "description",
        content:
          "Explore Talimi's features: lecture recording, AI summaries, flashcards, quizzes, glossary, course archive, PDF export, community and mentors.",
      },
      { property: "og:title", content: "Features — Talimi" },
      {
        property: "og:description",
        content: "Everything you need to capture, summarize and study lectures with AI.",
      },
    ],
  }),
  component: Features,
});

const icons = [
  Mic,
  Upload,
  Sparkles,
  PenLine,
  Highlighter,
  Layers,
  ListChecks,
  BookOpen,
  FolderArchive,
  FileDown,
  Users,
  CalendarClock,
];

function Features() {
  const { t } = useI18n();

  return (
    <MarketingShell>
      <PageHeader
        eyebrow={t.features.tag}
        title={t.featuresPage.title}
        subtitle={t.featuresPage.subtitle}
      />
      <section className="py-20">
        <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
          <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
            {t.featuresPage.items.map((f, i) => {
              const Icon = icons[i];
              return (
                <Card
                  key={f.title}
                  className="border-border/70 p-6 shadow-soft transition-all hover:-translate-y-1 hover:shadow-card"
                >
                  <div className="grid h-12 w-12 place-items-center rounded-xl bg-gradient-brand text-primary-foreground shadow-soft">
                    <Icon className="h-6 w-6" />
                  </div>
                  <h3 className="mt-5 text-lg font-semibold">{f.title}</h3>
                  <p className="mt-2 text-sm text-muted-foreground">{f.desc}</p>
                </Card>
              );
            })}
          </div>
          <div className="mt-14 text-center">
            <Button asChild variant="hero" size="xl">
              <Link to="/signup">{t.hero.ctaPrimary}</Link>
            </Button>
          </div>
        </div>
      </section>
    </MarketingShell>
  );
}
