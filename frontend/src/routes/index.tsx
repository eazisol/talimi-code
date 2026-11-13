import { createFileRoute, Link } from "@tanstack/react-router";
import {
  Mic,
  Upload,
  Sparkles,
  PenLine,
  Layers,
  ListChecks,
  FileDown,
  Users,
  GraduationCap,
  ArrowRight,
  Check,
  Star,
  Play,
  ShieldCheck,
  Zap,
  Clock,
} from "lucide-react";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import {
  Accordion,
  AccordionContent,
  AccordionItem,
  AccordionTrigger,
} from "@/components/ui/accordion";
import { useI18n } from "@/lib/i18n";
import { ImageWithFallback } from "@/components/brand/ImageWithFallback";
import heroPreview from "@/assets/home-hero.png.asset.json";
import benefitsPreview from "@/assets/home-summary.png.asset.json";

export const Route = createFileRoute("/")({
  component: Home,
});

const featureIcons = [Mic, Upload, Sparkles, PenLine, Layers, ListChecks, FileDown, Users];
const stepIcons = [Mic, Sparkles, PenLine, Layers, FileDown];
const benefitIcons = [Clock, Zap, ShieldCheck];
const testimonialMeta = [
  { name: "Reem A.", initials: "RA" },
  { name: "David L.", initials: "DL" },
  { name: "Sara C.", initials: "SC" },
];
const planMeta = [
  { price: "$0", periodKey: "forever" as const, variant: "outline" as const, featured: false },
  { price: "$25", periodKey: "perMonth" as const, variant: "hero" as const, featured: true },
  {
    price: "$50",
    periodKey: "perMonth" as const,
    variant: "outline" as const,
    featured: false,
    extraPeriod: "perSession" as const,
  },
];
const universities = ["MIT", "Stanford", "Oxford", "Tel Aviv University", "Harvard", "ETH Zürich"];

function Home() {
  const { t } = useI18n();

  return (
    <MarketingShell>
      {/* Hero */}
      <section className="relative overflow-hidden bg-gradient-hero">
        <div className="pointer-events-none absolute -left-32 top-10 h-72 w-72 rounded-full bg-primary/20 blur-3xl" />
        <div className="pointer-events-none absolute -right-24 top-40 h-72 w-72 rounded-full bg-accent/20 blur-3xl" />
        <div className="mx-auto max-w-7xl px-4 pb-16 pt-16 sm:px-6 lg:px-8 lg:pb-24 lg:pt-24">
          <div className="mx-auto max-w-3xl text-center">
            <span className="inline-flex items-center gap-2 rounded-full border border-border bg-background/70 px-4 py-1.5 text-sm font-medium text-primary shadow-soft">
              <Sparkles className="h-4 w-4" /> {t.hero.badge}
            </span>
            <h1 className="mt-6 font-display text-4xl font-extrabold leading-[1.05] tracking-tight sm:text-5xl lg:text-6xl">
              {t.hero.titleA} <span className="text-gradient-brand">{t.hero.titleHighlight}</span>{" "}
              {t.hero.titleB}
            </h1>
            <p className="mx-auto mt-6 max-w-2xl text-lg text-muted-foreground">
              {t.hero.subtitle}
            </p>
            <div className="mt-8 flex flex-col items-center justify-center gap-3 sm:flex-row">
              <Button asChild variant="hero" size="xl">
                <Link to="/signup">
                  {t.hero.ctaPrimary} <ArrowRight className="h-4 w-4 rtl:rotate-180" />
                </Link>
              </Button>
              <Button asChild variant="outline" size="xl">
                <Link to="/contact">
                  <Play className="h-4 w-4" /> {t.hero.ctaSecondary}
                </Link>
              </Button>
            </div>
            <p className="mt-4 text-sm text-muted-foreground">{t.hero.note}</p>
          </div>

          <div className="relative mx-auto mt-14 max-w-5xl">
            <div className="absolute inset-x-8 -bottom-4 h-24 rounded-full bg-primary/20 blur-2xl" />
            <ImageWithFallback
              src={heroPreview.url}
              alt={t.hero.imageAlt}
              width={1600}
              height={1104}
              className="relative w-full rounded-2xl border border-border/60 shadow-card"
            />
          </div>
        </div>
      </section>

      {/* Social proof */}
      <section className="border-y border-border bg-background py-10">
        <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
          <p className="text-center text-sm font-medium uppercase tracking-widest text-muted-foreground">
            {t.social.title}
          </p>
          <div className="mt-6 flex flex-wrap items-center justify-center gap-x-10 gap-y-4 text-lg font-semibold text-muted-foreground/60">
            {universities.map((u) => (
              <span key={u} className="font-display">
                {u}
              </span>
            ))}
          </div>
        </div>
      </section>

      {/* Features */}
      <section className="py-20 sm:py-28">
        <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
          <div className="mx-auto max-w-2xl text-center">
            <span className="text-sm font-semibold uppercase tracking-widest text-primary">
              {t.features.tag}
            </span>
            <h2 className="mt-3 text-3xl font-bold sm:text-4xl">{t.features.title}</h2>
            <p className="mt-4 text-muted-foreground">{t.features.subtitle}</p>
          </div>
          <div className="mt-14 grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
            {t.features.items.map((f, i) => {
              const Icon = featureIcons[i];
              return (
                <Card
                  key={f.title}
                  className="group border-border/70 p-6 shadow-soft transition-all hover:-translate-y-1 hover:shadow-card"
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
        </div>
      </section>

      {/* How it works */}
      <section className="bg-secondary/40 py-20 sm:py-28">
        <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
          <div className="mx-auto max-w-2xl text-center">
            <span className="text-sm font-semibold uppercase tracking-widest text-primary">
              {t.steps.tag}
            </span>
            <h2 className="mt-3 text-3xl font-bold sm:text-4xl">{t.steps.title}</h2>
          </div>
          <div className="mt-14 grid gap-5 md:grid-cols-3 lg:grid-cols-5">
            {t.steps.items.map((s, i) => {
              const Icon = stepIcons[i];
              return (
                <Card
                  key={s.title}
                  className="relative border-border/70 bg-background p-6 shadow-soft"
                >
                  <span className="font-display text-3xl font-extrabold text-primary/20">
                    {String(i + 1).padStart(2, "0")}
                  </span>
                  <Icon className="mt-3 h-7 w-7 text-primary" />
                  <h3 className="mt-3 font-semibold">{s.title}</h3>
                  <p className="mt-1.5 text-sm text-muted-foreground">{s.desc}</p>
                </Card>
              );
            })}
          </div>
        </div>
      </section>

      {/* Benefits */}
      <section className="py-20 sm:py-28">
        <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
          <div className="grid items-center gap-12 lg:grid-cols-2">
            <div>
              <span className="text-sm font-semibold uppercase tracking-widest text-primary">
                {t.benefits.tag}
              </span>
              <h2 className="mt-3 text-3xl font-bold sm:text-4xl">{t.benefits.title}</h2>
              <p className="mt-4 text-muted-foreground">{t.benefits.subtitle}</p>
              <div className="mt-8 space-y-5">
                {t.benefits.items.map((b, i) => {
                  const Icon = benefitIcons[i];
                  return (
                    <div key={b.title} className="flex gap-4">
                      <div className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-secondary text-primary">
                        <Icon className="h-5 w-5" />
                      </div>
                      <div>
                        <h3 className="font-semibold">{b.title}</h3>
                        <p className="text-sm text-muted-foreground">{b.desc}</p>
                      </div>
                    </div>
                  );
                })}
              </div>
            </div>
            <Card className="overflow-hidden border-border/70 p-0 shadow-card">
              <ImageWithFallback
                src={benefitsPreview.url}
                alt={t.benefits.imageAlt}
                loading="lazy"
                width={1600}
                height={1104}
                className="w-full"
              />
            </Card>
          </div>
        </div>
      </section>

      {/* Testimonials */}
      <section className="bg-secondary/40 py-20 sm:py-28">
        <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
          <div className="mx-auto max-w-2xl text-center">
            <span className="text-sm font-semibold uppercase tracking-widest text-primary">
              {t.testimonials.tag}
            </span>
            <h2 className="mt-3 text-3xl font-bold sm:text-4xl">{t.testimonials.title}</h2>
          </div>
          <div className="mt-14 grid gap-5 md:grid-cols-3">
            {t.testimonials.items.map((item, i) => {
              const meta = testimonialMeta[i];
              return (
                <Card key={meta.name} className="border-border/70 bg-background p-6 shadow-soft">
                  <div className="flex gap-1 text-accent">
                    {Array.from({ length: 5 }).map((_, j) => (
                      <Star key={j} className="h-4 w-4 fill-current" />
                    ))}
                  </div>
                  <p className="mt-4 text-sm leading-relaxed text-foreground">“{item.quote}”</p>
                  <div className="mt-6 flex items-center gap-3">
                    <span className="grid h-10 w-10 place-items-center rounded-full bg-gradient-brand text-sm font-semibold text-primary-foreground">
                      {meta.initials}
                    </span>
                    <div>
                      <p className="text-sm font-semibold">{meta.name}</p>
                      <p className="text-xs text-muted-foreground">{item.role}</p>
                    </div>
                  </div>
                </Card>
              );
            })}
          </div>
        </div>
      </section>

      {/* Pricing preview */}
      <section className="py-20 sm:py-28">
        <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
          <div className="mx-auto max-w-2xl text-center">
            <span className="text-sm font-semibold uppercase tracking-widest text-primary">
              {t.pricing.tag}
            </span>
            <h2 className="mt-3 text-3xl font-bold sm:text-4xl">{t.pricing.title}</h2>
            <p className="mt-4 text-muted-foreground">{t.pricing.subtitle}</p>
          </div>
          <div className="mx-auto mt-14 grid max-w-5xl gap-6 lg:grid-cols-3">
            {t.pricing.plans.map((p, i) => {
              const meta = planMeta[i];
              return (
                <Card
                  key={p.name}
                  className={`relative flex flex-col p-8 ${meta.featured ? "border-primary shadow-glow ring-1 ring-primary/30" : "border-border/70 shadow-soft"}`}
                >
                  {meta.featured && (
                    <span className="absolute -top-3 left-1/2 -translate-x-1/2 rounded-full bg-gradient-cta px-3 py-1 text-xs font-semibold text-primary-foreground">
                      {t.pricing.mostPopular}
                    </span>
                  )}
                  <h3 className="text-lg font-semibold">{p.name}</h3>
                  <p className="mt-1 text-sm text-muted-foreground">{p.desc}</p>
                  <div className="mt-4 flex flex-wrap items-end gap-x-1 gap-y-0">
                    <span className="font-display text-4xl font-extrabold">{meta.price}</span>
                    <span className="mb-1 text-sm text-muted-foreground">
                      {t.pricing[meta.periodKey]}
                    </span>
                    {meta.extraPeriod && (
                      <span className="mb-1 block w-full text-sm text-muted-foreground">
                        {t.pricing[meta.extraPeriod]}
                      </span>
                    )}
                  </div>
                  {i === 1 && (
                    <p className="mt-4 rounded-xl border border-primary/20 bg-primary/10 p-3 text-sm leading-snug text-primary">
                      {t.pricing.verifiedNote}
                    </p>
                  )}
                  <ul className="mt-6 space-y-3">
                    {p.features.map((f) => (
                      <li key={f} className="flex items-center gap-2 text-sm">
                        <Check className="h-4 w-4 text-success" /> {f}
                      </li>
                    ))}
                  </ul>
                  <Button asChild variant={meta.variant} className="mt-8 w-full" size="lg">
                    <Link to="/pricing">{p.cta}</Link>
                  </Button>
                </Card>
              );
            })}
          </div>
          <p className="mx-auto mt-10 max-w-3xl text-center text-sm text-muted-foreground">
            {t.pricing.verificationFooter}
          </p>
        </div>
      </section>

      {/* FAQ preview */}
      <section className="bg-secondary/40 py-20 sm:py-28">
        <div className="mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
          <div className="text-center">
            <span className="text-sm font-semibold uppercase tracking-widest text-primary">
              {t.faq.tag}
            </span>
            <h2 className="mt-3 text-3xl font-bold sm:text-4xl">{t.faq.title}</h2>
          </div>
          <Accordion type="single" collapsible className="mt-10">
            {t.faq.items.map((f, i) => (
              <AccordionItem key={i} value={`item-${i}`} className="border-border">
                <AccordionTrigger className="text-start text-base font-semibold">
                  {f.q}
                </AccordionTrigger>
                <AccordionContent className="text-muted-foreground">{f.a}</AccordionContent>
              </AccordionItem>
            ))}
          </Accordion>
          <div className="mt-8 text-center">
            <Button asChild variant="soft">
              <Link to="/faq">{t.faq.viewAll}</Link>
            </Button>
          </div>
        </div>
      </section>

      {/* Final CTA */}
      <section className="py-20 sm:py-28">
        <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
          <div className="relative overflow-hidden rounded-3xl bg-gradient-cta px-6 py-16 text-center shadow-glow sm:px-12">
            <GraduationCap className="mx-auto h-12 w-12 text-primary-foreground/90" />
            <h2 className="mt-4 text-3xl font-bold text-primary-foreground sm:text-4xl">
              {t.cta.title}
            </h2>
            <p className="mx-auto mt-3 max-w-xl text-primary-foreground/85">{t.cta.subtitle}</p>
            <Button
              asChild
              size="xl"
              className="mt-8 bg-background text-primary hover:bg-background/90"
            >
              <Link to="/signup">
                {t.cta.button} <ArrowRight className="h-4 w-4 rtl:rotate-180" />
              </Link>
            </Button>
          </div>
        </div>
      </section>
    </MarketingShell>
  );
}
