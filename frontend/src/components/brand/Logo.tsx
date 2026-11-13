import { useEffect, useRef, useState } from "react";
import { Link } from "@tanstack/react-router";
import logo from "@/assets/talimi-new.png.asset.json";
import { cn } from "@/lib/utils";
import { useAppT } from "@/lib/i18n-app";

/**
 * Talimi wordmark.
 *
 * The brand PNG is referenced through a `/__l5e/assets-v1/...` pointer that only the original
 * design host serves; on any other host (Vercel staging/production) it 404s. When the image
 * fails to load we fall back to the in-repo favicon plus a text wordmark so the logo is never
 * a broken-image icon. Drop a real logo file into `public/` and point `src` at it to remove
 * the dependency entirely.
 */
export function Logo({
  className,
  to = "/",
}: {
  className?: string;
  showTagline?: boolean;
  to?: string;
}) {
  const { t } = useAppT();
  const [failed, setFailed] = useState(false);
  const imgRef = useRef<HTMLImageElement>(null);

  // The <img> is server-rendered, so it can fail before hydration and React never sees onError.
  useEffect(() => {
    const img = imgRef.current;
    if (img && img.complete && img.naturalWidth === 0) setFailed(true);
  }, []);
  return (
    <Link
      to={to}
      className={cn("inline-flex items-center", className)}
      aria-label={t.a11y.homeLink}
    >
      {failed ? (
        <span className="inline-flex items-center gap-2">
          <img src="/favicon.png" alt="" width={32} height={32} className="h-8 w-8 sm:h-9 sm:w-9" />
          <span className="text-xl font-extrabold tracking-tight sm:text-2xl">Talimi</span>
        </span>
      ) : (
        <img
          ref={imgRef}
          src={logo.url}
          alt="Talimi"
          width={146}
          height={42}
          className="h-9 w-auto object-contain sm:h-10"
          onError={() => setFailed(true)}
        />
      )}
    </Link>
  );
}
