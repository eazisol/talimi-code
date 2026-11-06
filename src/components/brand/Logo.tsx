import { Link } from "@tanstack/react-router";
import logo from "@/assets/talimi-new.png.asset.json";
import { cn } from "@/lib/utils";
import { useAppT } from "@/lib/i18n-app";

/** Talimi wordmark. Uses the uploaded brand logo asset. */
export function Logo({
  className,
  to = "/",
}: {
  className?: string;
  showTagline?: boolean;
  to?: string;
}) {
  const { t } = useAppT();
  return (
    <Link
      to={to}
      className={cn("inline-flex items-center", className)}
      aria-label={t.a11y.homeLink}
    >
      <img
        src={logo.url}
        alt="Talimi"
        width={146}
        height={42}
        className="h-9 w-auto object-contain sm:h-10"
      />
    </Link>
  );
}
