import { useEffect, useRef, useState, type ImgHTMLAttributes } from "react";
import { cn } from "@/lib/utils";

type Props = Omit<ImgHTMLAttributes<HTMLImageElement>, "width" | "height" | "alt"> & {
  src: string;
  alt: string;
  /** Intrinsic size: reserves the same box when the image is missing, so layout never shifts. */
  width: number;
  height: number;
};

/**
 * An <img> that degrades to a neutral branded panel of the same shape if the file is missing.
 *
 * Several marketing images are referenced through design-host URLs that 404 on other hosts.
 * Without this the page shows a broken-image icon and collapses to alt-text height. The panel
 * keeps the original aspect ratio and the alt text (exposed to assistive tech), and the page
 * copy around it is untouched.
 */
export function ImageWithFallback({ src, alt, width, height, className, ...rest }: Props) {
  const [failed, setFailed] = useState(false);
  const ref = useRef<HTMLImageElement>(null);

  // Server-rendered images can fail before hydration, so React never sees the error event.
  useEffect(() => {
    const img = ref.current;
    if (img && img.complete && img.naturalWidth === 0) setFailed(true);
  }, [src]);

  if (failed) {
    return (
      <div
        role="img"
        aria-label={alt}
        style={{ aspectRatio: `${width} / ${height}` }}
        className={cn(
          "flex w-full items-center justify-center bg-gradient-to-br from-primary/10 via-muted to-accent/10",
          className,
        )}
      >
        <img
          src="/favicon.png"
          alt=""
          aria-hidden="true"
          width={64}
          height={64}
          className="h-16 w-16 opacity-40"
        />
      </div>
    );
  }

  return (
    <img
      ref={ref}
      src={src}
      alt={alt}
      width={width}
      height={height}
      className={className}
      onError={() => setFailed(true)}
      {...rest}
    />
  );
}
