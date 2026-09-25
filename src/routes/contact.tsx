import { createFileRoute } from "@tanstack/react-router";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { PageHeader } from "@/components/marketing/PageHeader";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { Label } from "@/components/ui/label";
import { Mail, MessageSquare, Calendar } from "lucide-react";
import { useI18n } from "@/lib/i18n";

export const Route = createFileRoute("/contact")({
  head: () => ({
    meta: [
      { title: "Contact — Talimi" },
      {
        name: "description",
        content:
          "Get in touch with the Talimi team. Request a demo, ask a question, or talk to sales.",
      },
      { property: "og:title", content: "Contact Talimi" },
      { property: "og:description", content: "We'd love to hear from you." },
    ],
  }),
  component: Contact,
});

function Contact() {
  const { t } = useI18n();

  return (
    <MarketingShell>
      <PageHeader
        eyebrow={t.footer.contact}
        title={t.contactPage.title}
        subtitle={t.contactPage.subtitle}
      />
      <section className="py-16">
        <div className="mx-auto grid max-w-5xl gap-8 px-4 sm:px-6 lg:grid-cols-[1fr_1.2fr] lg:px-8">
          <div className="space-y-4">
            {[
              { icon: Mail, title: t.contactPage.emailTitle, desc: "hello@talimi.com" },
              {
                icon: MessageSquare,
                title: t.contactPage.supportTitle,
                desc: t.contactPage.supportDesc,
              },
              { icon: Calendar, title: t.contactPage.demoTitle, desc: t.contactPage.demoDesc },
            ].map((c) => (
              <Card
                key={c.title}
                className="flex items-start gap-4 border-border/70 p-5 shadow-soft"
              >
                <div className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-secondary text-primary">
                  <c.icon className="h-5 w-5" />
                </div>
                <div>
                  <h3 className="font-semibold">{c.title}</h3>
                  <p className="text-sm text-muted-foreground">{c.desc}</p>
                </div>
              </Card>
            ))}
          </div>

          <Card className="border-border/70 p-6 shadow-soft sm:p-8">
            <form className="space-y-4" onSubmit={(e) => e.preventDefault()}>
              <div className="grid gap-4 sm:grid-cols-2">
                <div className="space-y-2">
                  <Label htmlFor="name">{t.contactPage.nameLabel}</Label>
                  <Input id="name" placeholder={t.contactPage.namePlaceholder} />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="email">{t.contactPage.emailLabel}</Label>
                  <Input id="email" type="email" placeholder="you@email.com" />
                </div>
              </div>
              <div className="space-y-2">
                <Label htmlFor="subject">{t.contactPage.subjectLabel}</Label>
                <Input id="subject" placeholder={t.contactPage.subjectPlaceholder} />
              </div>
              <div className="space-y-2">
                <Label htmlFor="message">{t.contactPage.messageLabel}</Label>
                <Textarea id="message" rows={5} placeholder={t.contactPage.messagePlaceholder} />
              </div>
              <Button variant="hero" size="lg" className="w-full">
                {t.contactPage.send}
              </Button>
            </form>
          </Card>
        </div>
      </section>
    </MarketingShell>
  );
}
