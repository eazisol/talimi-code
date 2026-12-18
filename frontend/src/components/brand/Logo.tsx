import { Link } from "@tanstack/react-router";
import { cn } from "@/lib/utils";
import { useAppT } from "@/lib/i18n-app";
import { useI18n } from "@/lib/i18n";
import { brandName, useSiteSettings } from "@/lib/site-settings";

/** The real Talimi artwork supplied by the client, served from this site (`public/brand/`). */
export const BRAND = {
  logo: "/brand/talimi-logo.png", // full logo, dark wordmark: for light backgrounds
  icon: "/brand/talimi-icon.png", // standalone icon: works on any background
} as const;

/**
 * Talimi logo.
 *
 *  - default: the full logo on light backgrounds (its wordmark is dark purple). In dark mode, where that wordmark would not be
 *    readable, the icon with a themed text wordmark is shown instead.
 *  - `onDark`: the icon with a light text wordmark, for the gradient brand panel. A dark-background version of the full logo was
 *    not part of the supplied artwork, so the wordmark is plain text there.
 *
 * The artwork is never stretched: only the height is set and the width follows.
 */
export function Logo({
  className,
  to = "/",
  onDark = false,
}: {
  className?: string;
  showTagline?: boolean;
  to?: string;
  onDark?: boolean;
}) {
  const { t } = useAppT();
  const { lang } = useI18n();
  const brand = brandName(useSiteSettings(), lang);

  const iconWithText = (extra: string, textClass: string) => (
    <span className={cn("items-center gap-2", extra)}>
      <img src={BRAND.icon} alt="" width={40} height={40} className="h-9 w-auto sm:h-10" />
      <span className={cn("text-xl font-extrabold tracking-tight sm:text-2xl", textClass)}>
        {brand}
      </span>
    </span>
  );

  return (
    <Link
      to={to}
      className={cn("inline-flex items-center", className)}
      aria-label={t.a11y.homeLink}
      data-testid="brand-logo"
    >
      {onDark ? (
        iconWithText("inline-flex", "text-primary-foreground")
      ) : (
        <>
          <img
            src={BRAND.logo}
            alt="Talimi"
            width={146}
            height={81}
            className="h-9 w-auto object-contain sm:h-10 dark:hidden"
          />
          {iconWithText("hidden dark:inline-flex", "text-foreground")}
        </>
      )}
    </Link>
  );
}

/** Standalone icon, e.g. for the collapsed sidebar. */
export function LogoIcon({ className, to = "/" }: { className?: string; to?: string }) {
  const { t } = useAppT();

  return (
    <Link
      to={to}
      aria-label={t.a11y.homeLink}
      className={cn("inline-flex", className)}
      data-testid="brand-icon"
    >
      <img
        src={BRAND.icon}
        alt="Talimi"
        width={32}
        height={32}
        className="h-8 w-8 object-contain"
      />
    </Link>
  );
}
