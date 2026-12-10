import { createFileRoute, Link } from "@tanstack/react-router";
import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { apiRequest, toList } from "@/lib/api";
import { MarketingShell } from "@/components/marketing/MarketingShell";
import { PageHeader } from "@/components/marketing/PageHeader";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import {
  Accordion,
  AccordionContent,
  AccordionItem,
  AccordionTrigger,
} from "@/components/ui/accordion";
import { Check, X } from "lucide-react";
import { cn } from "@/lib/utils";
import { useAuth } from "@/lib/auth";
import { useI18n } from "@/lib/i18n";
import { fill, tx, useAppT } from "@/lib/i18n-app";
import { usePricingFaqText } from "@/lib/i18n/pricing-faq";
import { formatMoney, useSiteSettings } from "@/lib/site-settings";

export const Route = createFileRoute("/pricing")({
  head: () => ({
    meta: [
      { title: "Pricing — Talimi" },
      {
        name: "description",
        content: "Simple Talimi pricing for free learners, students, and service providers.",
      },
      { property: "og:title", content: "Talimi Pricing" },
      {
        property: "og:description",
        content: "Free, Student and Service provider plans built for learning and mentoring.",
      },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: Pricing,
});

type PlanDto = {
  id: number;
  code: string;
  name: string;
  description?: string | null;
  price_cents: number;
  verified_price_cents?: number | null;
  interval: string;
  highlights?: string[];
  featured?: boolean;
  translations?: Record<
    string,
    { name?: string | null; description?: string | null; highlights?: string[] }
  > | null;
  annual_discount_percent?: number;
  trial_days?: number;
  verified_student_discount_percent?: number;
};

function Pricing() {
  const [yearly, setYearly] = useState(false);
  const { t: mt, lang } = useI18n();
  const { t } = useAppT();
  const { me } = useAuth();
  const site = useSiteSettings();
  const faqText = usePricingFaqText();
  const verifiedStudent = me?.student_verification?.status === "approved";
  const { data, isLoading } = useQuery({
    queryKey: ["plans"],
    queryFn: async () =>
      toList<PlanDto>((await apiRequest<PlanDto[]>("/plans", { auth: false })) as never),
  });

  // Text per language comes from the administrator-managed translations; the stored English text is the fallback.
  const tr = (p: PlanDto) => (lang !== "en" ? p.translations?.[lang] : undefined);
  // The yearly switch and its discount are administrator settings (Admin > Plans): hidden while no plan has an annual discount.
  const maxDiscount = Math.max(
    0,
    ...(data ?? []).map((p) => Number(p.annual_discount_percent ?? 0)),
  );
  const plans = (data ?? []).map((p) => ({
    name: tr(p)?.name || tx(p.name),
    discount: Number(p.annual_discount_percent ?? 0),
    code: p.code,
    monthly: p.price_cents / 100,
    verifiedMonthly: p.verified_price_cents ? p.verified_price_cents / 100 : null,
    desc: tr(p)?.description || tx(p.description ?? ""),
    features: tr(p)?.highlights?.length
      ? tr(p)!.highlights!
      : (p.highlights ?? []).map((h) => tx(h)),
    featured: !!p.featured,
    variant: (p.featured ? "hero" : "outline") as "hero" | "outline",
    cta:
      p.price_cents === 0 ? t.pricing.startFree : fill(t.pricing.choosePlan, { name: tx(p.name) }),
  }));

  // FAQ answers come from the real plan settings (Admin > Plans), never from fixed promises.
  const paid = (data ?? []).filter((p) => p.price_cents > 0);
  const maxTrial = Math.max(0, ...paid.map((p) => Number(p.trial_days ?? 0)));
  const maxVerified = Math.max(
    0,
    ...paid.map((p) => Number(p.verified_student_discount_percent ?? 0)),
  );
  const trialAnswer =
    paid.length === 0
      ? faqText.noPaid
      : maxTrial > 0
        ? fill(faqText.trialYes, { days: String(maxTrial) })
        : faqText.trialNo;
  const discountAnswer =
    maxVerified > 0
      ? fill(faqText.discountVerified, { pct: String(maxVerified) })
      : maxDiscount > 0
        ? fill(faqText.discountAnnual, { pct: String(maxDiscount) })
        : faqText.discountNone;
  const billingFaqs = t.pricing.faqs.map((f, i) =>
    i === 0 ? { ...f, a: trialAnswer } : i === 2 ? { ...f, a: discountAnswer } : f,
  );

  const compare = Array.from(new Set(plans.flatMap((p) => p.features))).map((label) => ({
    label,
    vals: plans.map((p) => p.features.includes(label)),
  }));

  return (
    <MarketingShell>
      <PageHeader eyebrow={mt.pricing.tag} title={mt.pricing.title} subtitle={mt.pricing.subtitle}>
        {maxDiscount > 0 && (
          <div className="inline-flex items-center gap-3 rounded-full border border-border bg-background p-1 shadow-soft">
            <button
              onClick={() => setYearly(false)}
              className={cn(
                "rounded-full px-5 py-2 text-sm font-medium transition-colors",
                !yearly ? "bg-primary text-primary-foreground" : "text-muted-foreground",
              )}
            >
              {t.pricing.monthly}
            </button>
            <button
              onClick={() => setYearly(true)}
              className={cn(
                "rounded-full px-5 py-2 text-sm font-medium transition-colors",
                yearly ? "bg-primary text-primary-foreground" : "text-muted-foreground",
              )}
            >
              {t.pricing.yearly} <span className="text-accent">−{maxDiscount}%</span>
            </button>
          </div>
        )}
      </PageHeader>

      <section className="pb-16">
        <div className="mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
          {isLoading && (
            <p className="text-center text-muted-foreground">{t.pricing.loadingPlans}</p>
          )}
          <div className="grid gap-6 lg:grid-cols-3">
            {plans.map((p) => {
              const isStudentPlan = p.code === "student";
              const effectiveMonthly =
                verifiedStudent && p.verifiedMonthly ? p.verifiedMonthly : p.monthly;
              const price = yearly
                ? Math.round(effectiveMonthly * 12 * (1 - p.discount / 100))
                : effectiveMonthly;
              const notePrice = p.verifiedMonthly ?? 0;
              return (
                <Card
                  key={p.name}
                  className={cn(
                    "relative p-8",
                    p.featured
                      ? "border-primary shadow-glow ring-1 ring-primary/30"
                      : "border-border/70 shadow-soft",
                  )}
                >
                  {p.featured && (
                    <span className="absolute -top-3 left-1/2 -translate-x-1/2 rounded-full bg-gradient-cta px-3 py-1 text-xs font-semibold text-primary-foreground">
                      {mt.pricing.mostPopular}
                    </span>
                  )}
                  <h3 className="text-lg font-semibold">{p.name}</h3>
                  <p className="mt-1 text-sm text-muted-foreground">{p.desc}</p>
                  <div className="mt-4 flex items-end gap-1">
                    <span className="font-display text-4xl font-extrabold">
                      {formatMoney(price, site)}
                    </span>
                    <span className="mb-1 text-sm text-muted-foreground">
                      {effectiveMonthly === 0
                        ? mt.pricing.forever
                        : yearly
                          ? t.pricing.perYear
                          : mt.pricing.perMonth}
                    </span>
                  </div>
                  {isStudentPlan && p.verifiedMonthly !== null && !verifiedStudent && (
                    <p className="mt-2 text-xs text-muted-foreground">
                      {fill(t.pricing.verifiedPriceNote, { price: "$" + String(notePrice) })}
                    </p>
                  )}
                  <ul className="mt-6 space-y-3">
                    {p.features.map((f) => (
                      <li key={f} className="flex items-center gap-2 text-sm">
                        <Check className="h-4 w-4 text-success" /> {f}
                      </li>
                    ))}
                  </ul>
                  <Button asChild variant={p.variant} size="lg" className="mt-8 w-full">
                    <Link
                      to={p.monthly === 0 ? "/signup" : "/checkout"}
                      search={p.monthly === 0 ? undefined : { plan: p.code }}
                    >
                      {p.cta}
                    </Link>
                  </Button>
                </Card>
              );
            })}
          </div>
        </div>
      </section>

      <section className="pb-20">
        <div className="mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
          <h2 className="mb-6 text-center text-2xl font-bold">{t.pricing.comparePlans}</h2>
          <Card className="overflow-hidden border-border/70 shadow-soft">
            <div className="overflow-x-auto">
              <table className="w-full min-w-[520px] text-sm">
                <thead>
                  <tr className="border-b border-border bg-secondary/50">
                    <th className="p-4 text-start font-semibold">{t.pricing.feature}</th>
                    {plans.map((p) => (
                      <th key={p.name} className="p-4 text-center font-semibold">
                        {p.name}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody>
                  {compare.map((row) => (
                    <tr key={row.label} className="border-b border-border last:border-0">
                      <td className="p-4 text-muted-foreground">{row.label}</td>
                      {row.vals.map((v, i) => (
                        <td key={i} className="p-4 text-center">
                          {typeof v === "boolean" ? (
                            v ? (
                              <Check className="mx-auto h-4 w-4 text-success" />
                            ) : (
                              <X className="mx-auto h-4 w-4 text-muted-foreground/40" />
                            )
                          ) : (
                            <span className="font-medium">{v}</span>
                          )}
                        </td>
                      ))}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </Card>
        </div>
      </section>

      <section className="bg-secondary/40 py-16">
        <div className="mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
          <h2 className="mb-8 text-center text-2xl font-bold">{t.pricing.billingQuestions}</h2>
          <Accordion type="single" collapsible>
            {billingFaqs.map((f, i) => (
              <AccordionItem key={i} value={`b-${i}`} className="border-border">
                <AccordionTrigger className="text-start font-semibold">{f.q}</AccordionTrigger>
                <AccordionContent className="text-muted-foreground">{f.a}</AccordionContent>
              </AccordionItem>
            ))}
          </Accordion>
        </div>
      </section>
    </MarketingShell>
  );
}
