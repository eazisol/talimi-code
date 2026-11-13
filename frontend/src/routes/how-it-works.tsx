import { createFileRoute, Link } from "@tanstack/react-router";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { PageHeader } from "@/components/marketing/PageHeader";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Mic, Sparkles, PenLine, Layers, FileDown, ArrowRight } from "lucide-react";
import { useI18n } from "@/lib/i18n";

export const Route = createFileRoute("/how-it-works")({
  head: () => ({
    meta: [
      { title: "How it works — Talimi" },
      {
        name: "description",
        content:
          "See how Talimi turns your lectures into summaries and study tools in five simple steps.",
      },
      { property: "og:title", content: "How Talimi works" },
      {
        property: "og:description",
        content: "Record or upload, AI summarizes, edit, generate study tools, review and export.",
      },
    ],
  }),
  component: HowItWorks,
});

const stepIcons = [Mic, Sparkles, PenLine, Layers, FileDown];

function HowItWorks() {
  const { t } = useI18n();
  const steps = t.howItWorksPage.items.map((s, i) => ({
    ...s,
    n: String(i + 1).padStart(2, "0"),
    icon: stepIcons[i],
  }));

  return (
    <MarketingShell>
      <PageHeader
        eyebrow={t.steps.tag}
        title={t.steps.title}
        subtitle={t.howItWorksPage.subtitle}
      />
      <section className="py-20">
        <div className="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
          <div className="space-y-6">
            {steps.map((s) => (
              <Card
                key={s.n}
                className="flex items-start gap-6 border-border/70 p-6 shadow-soft sm:p-8"
              >
                <div className="grid h-14 w-14 shrink-0 place-items-center rounded-2xl bg-gradient-brand text-primary-foreground shadow-soft">
                  <s.icon className="h-6 w-6" />
                </div>
                <div className="min-w-0">
                  <span className="font-display text-sm font-bold text-primary">{s.n}</span>
                  <h3 className="text-xl font-semibold">{s.title}</h3>
                  <p className="mt-1.5 text-muted-foreground">{s.desc}</p>
                </div>
              </Card>
            ))}
          </div>
          <div className="mt-12 text-center">
            <Button asChild variant="hero" size="xl">
              <Link to="/signup">
                {t.howItWorksPage.cta} <ArrowRight className="h-4 w-4 rtl:rotate-180" />
              </Link>
            </Button>
          </div>
        </div>
      </section>
    </MarketingShell>
  );
}
