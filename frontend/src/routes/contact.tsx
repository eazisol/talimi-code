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
import { pick, useSiteSettings } from "@/lib/site-settings";
import { apiRequest } from "@/lib/api";
import { useState } from "react";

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
  const { t, lang } = useI18n();
  const site = useSiteSettings();
  const [form, setForm] = useState({ name: "", email: "", subject: "", message: "", website: "" });
  const [state, setState] = useState<"idle" | "sending" | "sent" | "failed">("idle");
  const field = (key: keyof typeof form) => ({
    value: form[key],
    onChange: (e: { target: { value: string } }) =>
      setForm((f) => ({ ...f, [key]: e.target.value })),
  });

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    setState("sending");
    try {
      await apiRequest("/contact", {
        method: "POST",
        auth: false,
        body: { ...form, locale: lang },
      });
      setState("sent");
      setForm({ name: "", email: "", subject: "", message: "", website: "" });
    } catch {
      setState("failed");
    }
  }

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
              // Shown only when an administrator has entered the address / hours (Admin > Platform Settings): nothing is invented.
              ...(site.support_email
                ? [{ icon: Mail, title: t.contactPage.emailTitle, desc: site.support_email }]
                : []),
              {
                icon: MessageSquare,
                title: t.contactPage.supportTitle,
                desc: pick(site.content?.support_hours, lang) ?? t.contactPage.supportDesc,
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
            <form className="space-y-4" onSubmit={submit}>
              <input
                type="text"
                name="website"
                tabIndex={-1}
                autoComplete="off"
                aria-hidden="true"
                className="hidden"
                {...field("website")}
              />
              <div className="grid gap-4 sm:grid-cols-2">
                <div className="space-y-2">
                  <Label htmlFor="name">{t.contactPage.nameLabel}</Label>
                  <Input
                    id="name"
                    required
                    maxLength={120}
                    placeholder={t.contactPage.namePlaceholder}
                    {...field("name")}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="email">{t.contactPage.emailLabel}</Label>
                  <Input
                    id="email"
                    type="email"
                    required
                    placeholder="you@email.com"
                    {...field("email")}
                  />
                </div>
              </div>
              <div className="space-y-2">
                <Label htmlFor="subject">{t.contactPage.subjectLabel}</Label>
                <Input
                  id="subject"
                  maxLength={190}
                  placeholder={t.contactPage.subjectPlaceholder}
                  {...field("subject")}
                />
              </div>
              <div className="space-y-2">
                <Label htmlFor="message">{t.contactPage.messageLabel}</Label>
                <Textarea
                  id="message"
                  rows={5}
                  required
                  minLength={5}
                  maxLength={4000}
                  placeholder={t.contactPage.messagePlaceholder}
                  {...field("message")}
                />
              </div>
              {state === "sent" && (
                <p role="status" className="text-sm text-success">
                  {t.contactPage.sent}
                </p>
              )}
              {state === "failed" && (
                <p role="alert" className="text-sm text-destructive">
                  {t.contactPage.failed}
                </p>
              )}
              <Button variant="hero" size="lg" className="w-full" disabled={state === "sending"}>
                {state === "sending" ? t.contactPage.sending : t.contactPage.send}
              </Button>
            </form>
          </Card>
        </div>
      </section>
    </MarketingShell>
  );
}
