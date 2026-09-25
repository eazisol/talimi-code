import { createFileRoute } from "@tanstack/react-router";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { PageHeader } from "@/components/marketing/PageHeader";
import { useI18n } from "@/lib/i18n";
import { fill } from "@/lib/i18n-app";

export const Route = createFileRoute("/terms")({
  head: () => ({
    meta: [
      { title: "Terms of Service — Talimi" },
      { name: "description", content: "The terms that govern your use of Talimi." },
      { property: "og:title", content: "Terms of Service — Talimi" },
      { property: "og:description", content: "The terms that govern your use of Talimi." },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: TermsPage,
});

function TermsPage() {
  const { t } = useI18n();

  return (
    <MarketingShell>
      <PageHeader
        eyebrow={t.termsPage.eyebrow}
        title={t.termsPage.title}
        subtitle={t.termsPage.subtitle}
      />
      <section className="mx-auto max-w-3xl px-4 py-12 sm:px-6 lg:px-8">
        <div className="prose prose-neutral max-w-none text-foreground">
          <p className="text-sm text-muted-foreground">
            {fill(t.termsPage.lastUpdated, { year: new Date().getFullYear() })}
          </p>

          {t.termsPage.sections.map((s) => (
            <div key={s.title}>
              <h2 className="mt-8 font-display text-xl font-bold">{s.title}</h2>
              <p className="mt-2 text-muted-foreground">{s.body}</p>
            </div>
          ))}
        </div>
      </section>
    </MarketingShell>
  );
}
