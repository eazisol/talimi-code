import { createFileRoute } from "@tanstack/react-router";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { PageHeader } from "@/components/marketing/PageHeader";
import { Card } from "@/components/ui/card";
import { Target, Heart, Users, Rocket } from "lucide-react";
import { useI18n } from "@/lib/i18n";

export const Route = createFileRoute("/about")({
  head: () => ({
    meta: [
      { title: "About — Talimi" },
      {
        name: "description",
        content:
          "Talimi is on a mission to help every student learn smarter with AI-powered lecture summaries and study tools.",
      },
      { property: "og:title", content: "About Talimi" },
      {
        property: "og:description",
        content:
          "Built by students, for students — helping learners capture, summarize and master lectures.",
      },
    ],
  }),
  component: About,
});

const valueIcons = [Target, Heart, Users, Rocket];

function About() {
  const { t } = useI18n();
  const values = t.aboutPage.values.map((v, i) => ({ ...v, icon: valueIcons[i] }));
  const stats = [
    ["50k+", t.aboutPage.stats.students],
    ["2M+", t.aboutPage.stats.minutes],
    ["120+", t.aboutPage.stats.universities],
  ];

  return (
    <MarketingShell>
      <PageHeader
        eyebrow={t.aboutPage.eyebrow}
        title={t.aboutPage.title}
        subtitle={t.aboutPage.subtitle}
      />
      <section className="py-20">
        <div className="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
          <div className="prose-lg mx-auto max-w-none text-center">
            <p className="text-lg text-muted-foreground">{t.aboutPage.mission}</p>
          </div>
          <div className="mt-14 grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
            {values.map((v) => (
              <Card key={v.title} className="border-border/70 p-6 text-center shadow-soft">
                <div className="mx-auto grid h-12 w-12 place-items-center rounded-xl bg-gradient-brand text-primary-foreground">
                  <v.icon className="h-6 w-6" />
                </div>
                <h3 className="mt-4 font-semibold">{v.title}</h3>
                <p className="mt-2 text-sm text-muted-foreground">{v.desc}</p>
              </Card>
            ))}
          </div>
          <div className="mt-16 grid gap-6 rounded-3xl bg-gradient-hero p-8 text-center sm:grid-cols-3">
            {stats.map(([n, l]) => (
              <div key={l}>
                <p className="font-display text-4xl font-extrabold text-gradient-brand">{n}</p>
                <p className="mt-1 text-sm text-muted-foreground">{l}</p>
              </div>
            ))}
          </div>
        </div>
      </section>
    </MarketingShell>
  );
}
