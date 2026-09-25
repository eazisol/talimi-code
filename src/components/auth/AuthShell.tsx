import type { ReactNode } from "react";
import { Link } from "@tanstack/react-router";
import { Logo } from "@/components/brand/Logo";
import { LanguageSwitcher } from "@/components/brand/LanguageSwitcher";
import { Sparkles, Layers, Users, ArrowLeft } from "lucide-react";
import { useI18n } from "@/lib/i18n";

export function AuthShell({
  title,
  subtitle,
  children,
  footer,
}: {
  title: string;
  subtitle?: ReactNode;
  children: ReactNode;
  footer?: ReactNode;
}) {
  const { t } = useI18n();
  const features = [
    { icon: Sparkles, text: t.authShell.bulletSummaries },
    { icon: Layers, text: t.authShell.bulletFlashcards },
    { icon: Users, text: t.authShell.bulletCommunity },
  ];

  return (
    <div className="relative grid min-h-screen lg:grid-cols-2">
      <div className="absolute top-3 end-3 z-10">
        <LanguageSwitcher />
      </div>
      {/* Brand panel */}
      <div className="relative hidden overflow-hidden bg-gradient-cta p-12 lg:flex lg:flex-col">
        <Logo className="[&_span]:text-primary-foreground" />
        <div className="my-auto max-w-md">
          <h2 className="font-display text-4xl font-extrabold leading-tight text-primary-foreground">
            {t.authShell.headline}
          </h2>
          <p className="mt-4 text-primary-foreground/85">
            {t.authShell.subtitle}
          </p>
          <div className="mt-10 space-y-4">
            {features.map((f) => (
              <div key={f.text} className="flex items-center gap-3 text-primary-foreground/90">
                <div className="grid h-10 w-10 place-items-center rounded-xl bg-primary-foreground/15">
                  <f.icon className="h-5 w-5" />
                </div>
                <span className="text-sm font-medium">{f.text}</span>
              </div>
            ))}
          </div>
        </div>
        <p className="text-sm text-primary-foreground/70">{t.authShell.tagline}</p>
      </div>

      {/* Form panel */}
      <div className="flex flex-col justify-center px-4 py-10 sm:px-6 lg:px-16">
        <div className="mx-auto w-full max-w-md">
          <div className="mb-8 lg:hidden">
            <Logo />
          </div>
          <h1 className="font-display text-3xl font-extrabold">{title}</h1>
          {subtitle && <p className="mt-2 text-muted-foreground">{subtitle}</p>}
          <div className="mt-8">{children}</div>
          {footer && <div className="mt-6 text-center text-sm text-muted-foreground">{footer}</div>}
          <p className="mt-8 text-center text-xs text-muted-foreground">
            <Link to="/" className="inline-flex items-center gap-1 hover:text-primary">
              <ArrowLeft className="h-3.5 w-3.5 rtl:rotate-180" />
              {t.authShell.backHome}
            </Link>
          </p>
        </div>
      </div>
    </div>
  );
}
