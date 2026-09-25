import { createFileRoute } from "@tanstack/react-router";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { PageHeader } from "@/components/marketing/PageHeader";
import { useI18n } from "@/lib/i18n";
import { fill } from "@/lib/i18n-app";

export const Route = createFileRoute("/privacy")({
  head: () => ({
    meta: [
      { title: "Privacy Policy — Talimi" },
      { name: "description", content: "How Talimi collects, uses and protects your data." },
      { property: "og:title", content: "Privacy Policy — Talimi" },
      { property: "og:description", content: "How Talimi collects, uses and protects your data." },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: PrivacyPage,
});

function PrivacyPage() {
  const { t } = useI18n();

  return (
    <MarketingShell>
      <PageHeader
        eyebrow={t.privacyPage.eyebrow}
        title={t.privacyPage.title}
        subtitle={t.privacyPage.subtitle}
      />
      <section className="mx-auto max-w-3xl px-4 py-12 sm:px-6 lg:px-8">
        <div className="prose prose-neutral max-w-none text-foreground">
          <p className="text-sm text-muted-foreground">
            {fill(t.privacyPage.lastUpdated, { year: new Date().getFullYear() })}
          </p>

          {t.privacyPage.sections.map((s) => (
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
