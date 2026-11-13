import { Link } from "@tanstack/react-router";
import { Logo } from "@/components/brand/Logo";
import { Twitter, Linkedin, Instagram } from "lucide-react";
import { useI18n } from "@/lib/i18n";

export function SiteFooter() {
  const { t } = useI18n();
  const f = t.footer;

  const columns = [
    {
      title: f.product,
      links: [
        { label: f.features, to: "/features" },
        { label: f.howItWorks, to: "/how-it-works" },
        { label: f.pricing, to: "/pricing" },
        { label: f.community, to: "/community" },
        { label: f.mentors, to: "/mentors" },
      ],
    },
    {
      title: f.company,
      links: [
        { label: f.about, to: "/about" },
        { label: f.blog, to: "/blog" },
        { label: f.contact, to: "/contact" },
        { label: f.help, to: "/support" },
      ],
    },
    {
      title: f.account,
      links: [
        { label: f.login, to: "/login" },
        { label: f.signup, to: "/signup" },
        { label: f.dashboard, to: "/dashboard" },
        { label: f.faq, to: "/faq" },
      ],
    },
  ] as const;

  return (
    <footer className="border-t border-border bg-secondary/40">
      <div className="mx-auto max-w-7xl px-4 py-14 sm:px-6 lg:px-8">
        <div className="grid gap-10 lg:grid-cols-[1.4fr_repeat(3,1fr)]">
          <div className="max-w-xs">
            <Logo showTagline />
            <p className="mt-4 text-sm text-muted-foreground">{f.tagline}</p>
            <div className="mt-5 flex gap-2">
              {[Twitter, Linkedin, Instagram].map((Icon, i) => (
                <span
                  key={i}
                  className="grid h-9 w-9 place-items-center rounded-full bg-background text-muted-foreground shadow-soft transition-colors hover:text-primary"
                >
                  <Icon className="h-4 w-4" />
                </span>
              ))}
            </div>
          </div>
          {columns.map((col) => (
            <div key={col.title}>
              <h4 className="text-sm font-semibold text-foreground">{col.title}</h4>
              <ul className="mt-4 space-y-3">
                {col.links.map((l) => (
                  <li key={l.label}>
                    <Link
                      to={l.to}
                      className="text-sm text-muted-foreground transition-colors hover:text-primary"
                    >
                      {l.label}
                    </Link>
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </div>
        <div className="mt-12 flex flex-col items-center justify-between gap-3 border-t border-border pt-6 text-sm text-muted-foreground sm:flex-row">
          <p>
            © {new Date().getFullYear()} Talimi. {f.rights}
          </p>
          <div className="flex gap-6">
            <Link to="/privacy" className="hover:text-primary">
              {f.privacy}
            </Link>
            <Link to="/terms" className="hover:text-primary">
              {f.terms}
            </Link>
          </div>
        </div>
      </div>
    </footer>
  );
}
