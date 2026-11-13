import { createFileRoute } from "@tanstack/react-router";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { PageHeader } from "@/components/marketing/PageHeader";
import {
  Accordion,
  AccordionContent,
  AccordionItem,
  AccordionTrigger,
} from "@/components/ui/accordion";
import { useI18n } from "@/lib/i18n";

export const Route = createFileRoute("/faq")({
  head: () => ({
    meta: [
      { title: "FAQ — Talimi" },
      {
        name: "description",
        content:
          "Answers to common questions about Talimi's recording, AI summaries, privacy, languages, pricing and mentors.",
      },
      { property: "og:title", content: "Talimi FAQ" },
      {
        property: "og:description",
        content: "Everything you need to know about how Talimi works.",
      },
    ],
  }),
  component: Faq,
});

function Faq() {
  const { t } = useI18n();
  const groups = t.faqPage.groups;

  return (
    <MarketingShell>
      <PageHeader eyebrow={t.faq.tag} title={t.faq.title} subtitle={t.faqPage.subtitle} />
      <section className="py-16">
        <div className="mx-auto max-w-3xl space-y-12 px-4 sm:px-6 lg:px-8">
          {groups.map((g) => (
            <div key={g.title}>
              <h2 className="mb-4 text-xl font-bold">{g.title}</h2>
              <Accordion type="single" collapsible>
                {g.items.map((f, i) => (
                  <AccordionItem key={i} value={`${g.title}-${i}`} className="border-border">
                    <AccordionTrigger className="text-start font-semibold">{f.q}</AccordionTrigger>
                    <AccordionContent className="text-muted-foreground">{f.a}</AccordionContent>
                  </AccordionItem>
                ))}
              </Accordion>
            </div>
          ))}
        </div>
      </section>
    </MarketingShell>
  );
}
