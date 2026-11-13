import { createFileRoute, Link } from "@tanstack/react-router";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Search, Mic, Sparkles, CreditCard, Users, Shield, Settings } from "lucide-react";
import { useI18n } from "@/lib/i18n";
import { fill } from "@/lib/i18n-app";

export const Route = createFileRoute("/support")({
  head: () => ({
    meta: [
      { title: "Help Center — Talimi" },
      {
        name: "description",
        content:
          "Search Talimi help articles and find answers about recording, summaries, billing, community and more.",
      },
      { property: "og:title", content: "Talimi Help Center" },
      { property: "og:description", content: "Find answers and get support." },
    ],
  }),
  component: Support,
});

const categoryIcons = [Mic, Sparkles, CreditCard, Users, Shield, Settings];
const categoryCounts = [12, 9, 7, 6, 5, 8];

function Support() {
  const { t } = useI18n();
  const categories = t.supportPage.categories.map((title, i) => ({
    title,
    icon: categoryIcons[i],
    count: categoryCounts[i],
  }));
  const popular = t.supportPage.popular;

  return (
    <MarketingShell>
      <section className="relative overflow-hidden bg-gradient-hero py-20 text-center">
        <div className="mx-auto max-w-2xl px-4">
          <h1 className="font-display text-4xl font-extrabold sm:text-5xl">
            {t.supportPage.title}
          </h1>
          <div className="relative mx-auto mt-8 max-w-xl">
            <Search className="absolute start-4 top-1/2 h-5 w-5 -translate-y-1/2 text-muted-foreground" />
            <Input
              placeholder={t.supportPage.searchPlaceholder}
              className="h-14 rounded-2xl ps-12 text-base shadow-soft"
            />
          </div>
        </div>
      </section>

      <section className="py-16">
        <div className="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
          <h2 className="mb-6 text-2xl font-bold">{t.supportPage.browseByCategory}</h2>
          <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
            {categories.map((c) => (
              <Card
                key={c.title}
                className="flex items-center gap-4 border-border/70 p-6 shadow-soft transition-all hover:-translate-y-1 hover:shadow-card"
              >
                <div className="grid h-12 w-12 shrink-0 place-items-center rounded-xl bg-gradient-brand text-primary-foreground">
                  <c.icon className="h-6 w-6" />
                </div>
                <div>
                  <h3 className="font-semibold">{c.title}</h3>
                  <p className="text-sm text-muted-foreground">
                    {fill(t.supportPage.articleCount, { count: c.count })}
                  </p>
                </div>
              </Card>
            ))}
          </div>

          <h2 className="mb-4 mt-14 text-2xl font-bold">{t.supportPage.popularTitle}</h2>
          <Card className="divide-y divide-border border-border/70 shadow-soft">
            {popular.map((p) => (
              <Link
                key={p}
                to="/faq"
                className="block px-6 py-4 text-sm font-medium transition-colors hover:bg-secondary/50"
              >
                {p}
              </Link>
            ))}
          </Card>
        </div>
      </section>
    </MarketingShell>
  );
}
