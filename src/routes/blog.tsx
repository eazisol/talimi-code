import { useState } from "react";
import { createFileRoute, Link } from "@tanstack/react-router";
import { useQuery } from "@tanstack/react-query";
import { fetchBlogPosts } from "@/lib/admin-api";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { PageHeader } from "@/components/marketing/PageHeader";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { useI18n } from "@/lib/i18n";
import { fill } from "@/lib/i18n-app";

export const Route = createFileRoute("/blog")({
  head: () => ({
    meta: [
      { title: "Blog — Talimi" },
      {
        name: "description",
        content: "Study tips, AI learning guides and product updates from the Talimi team.",
      },
      { property: "og:title", content: "Talimi Blog" },
      { property: "og:description", content: "Learn how to study smarter with AI." },
    ],
  }),
  component: Blog,
});

const ALL = "All";

function Blog() {
  const { t } = useI18n();
  const [category, setCategory] = useState(ALL);
  const { data, isLoading } = useQuery({ queryKey: ["blog"], queryFn: () => fetchBlogPosts() });
  const all = data ?? [];
  const categories = [ALL, ...Array.from(new Set(all.map((p) => p.category)))];
  const filtered = category === ALL ? all : all.filter((p) => p.category === category);
  const featured = filtered.find((p) => p.featured) ?? filtered[0];
  const posts = filtered.filter((p) => p.id !== featured?.id);

  return (
    <MarketingShell>
      <PageHeader eyebrow={t.nav.blog} title={t.blogPage.title} subtitle={t.blogPage.subtitle} />
      <section className="py-16">
        <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
          <div className="mb-8 flex flex-wrap gap-2">
            {categories.map((c) => (
              <Badge
                key={c}
                variant={c === category ? "default" : "secondary"}
                className="cursor-pointer px-4 py-1.5 text-sm"
                onClick={() => setCategory(c)}
              >
                {c === ALL ? t.blogPage.allCategories : c}
              </Badge>
            ))}
          </div>

          {isLoading && <p className="text-muted-foreground">{t.blogPage.loading}</p>}
          {!isLoading && !featured && <p className="text-muted-foreground">{t.blogPage.empty}</p>}

          {featured && (
            <Card className="mb-10 grid overflow-hidden border-border/70 shadow-soft transition-all hover:shadow-card md:grid-cols-2">
              <div className="min-h-[220px] bg-gradient-cta" />
              <div className="p-8">
                <Badge variant="secondary">{featured.category}</Badge>
                <h2 className="mt-4 text-2xl font-bold">
                  <Link
                    to="/blog/$slug"
                    params={{ slug: featured.slug }}
                    className="hover:underline"
                  >
                    {featured.title}
                  </Link>
                </h2>
                <p className="mt-3 text-muted-foreground">{featured.excerpt}</p>
                <p className="mt-4 text-sm font-medium text-primary">
                  {fill(t.blogPage.minReadMore, { count: featured.read_minutes ?? 4 })}
                </p>
              </div>
            </Card>
          )}

          <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
            {posts.map((p) => (
              <Card
                key={p.id}
                className="h-full overflow-hidden border-border/70 shadow-soft transition-all hover:-translate-y-1 hover:shadow-card"
              >
                <div className="h-40 bg-gradient-hero" />
                <div className="p-6">
                  <Badge variant="secondary">{p.category}</Badge>
                  <h3 className="mt-3 text-lg font-semibold">
                    <Link to="/blog/$slug" params={{ slug: p.slug }} className="hover:underline">
                      {p.title}
                    </Link>
                  </h3>
                  <p className="mt-3 text-sm text-muted-foreground">
                    {fill(t.blogPage.minRead, { count: p.read_minutes ?? 4 })}
                  </p>
                </div>
              </Card>
            ))}
          </div>
        </div>
      </section>
    </MarketingShell>
  );
}
