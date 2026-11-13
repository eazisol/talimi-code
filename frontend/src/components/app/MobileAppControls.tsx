import { useEffect, useRef, useState } from "react";
import { Browser } from "@capacitor/browser";
import { App } from "@capacitor/app";
import { RefreshCw } from "lucide-react";
import { isTalimiMobileApp } from "@/lib/mobile-app";
import { cn } from "@/lib/utils";

const REFRESH_TRIGGER = 72;
const MAX_PULL = 108;

function isEditableTarget(target: EventTarget | null) {
  if (!(target instanceof HTMLElement)) return false;
  return Boolean(target.closest("input, textarea, select, [contenteditable='true']"));
}

function hasScrollableParentAboveTop(target: EventTarget | null) {
  if (!(target instanceof HTMLElement)) return window.scrollY > 0;
  let node: HTMLElement | null = target;

  while (node && node !== document.body) {
    const style = window.getComputedStyle(node);
    const canScrollY = /(auto|scroll)/.test(style.overflowY);
    if (canScrollY && node.scrollHeight > node.clientHeight && node.scrollTop > 0) return true;
    node = node.parentElement;
  }

  return window.scrollY > 0;
}

export function MobileAppControls() {
  const [enabled, setEnabled] = useState(false);
  const [pull, setPull] = useState(0);
  const [refreshing, setRefreshing] = useState(false);
  const startYRef = useRef(0);
  const pullingRef = useRef(false);
  const pullRef = useRef(0);
  const refreshingRef = useRef(false);

  useEffect(() => {
    const active = isTalimiMobileApp();
    setEnabled(active);
    if (!active) return;

    const viewport = document.querySelector<HTMLMetaElement>("meta[name='viewport']");
    const previousViewport = viewport?.getAttribute("content") ?? null;
    const nextViewport =
      "width=device-width, initial-scale=1, minimum-scale=1, maximum-scale=1, user-scalable=no";
    viewport?.setAttribute("content", nextViewport);

    document.documentElement.classList.add("talimi-mobile-app");
    document.body.classList.add("talimi-mobile-app");

    const preventGesture = (event: Event) => event.preventDefault();
    const preventPinchTouch = (event: TouchEvent) => {
      if (event.touches.length > 1) event.preventDefault();
    };
    const preventZoomWheel = (event: WheelEvent) => {
      if (event.ctrlKey || event.metaKey) event.preventDefault();
    };

    document.addEventListener("gesturestart", preventGesture, { passive: false });
    document.addEventListener("gesturechange", preventGesture, { passive: false });
    document.addEventListener("gestureend", preventGesture, { passive: false });
    document.addEventListener("touchmove", preventPinchTouch, { passive: false });
    document.addEventListener("wheel", preventZoomWheel, { passive: false });

    return () => {
      if (previousViewport) viewport?.setAttribute("content", previousViewport);
      document.documentElement.classList.remove("talimi-mobile-app");
      document.body.classList.remove("talimi-mobile-app");
      document.removeEventListener("gesturestart", preventGesture);
      document.removeEventListener("gesturechange", preventGesture);
      document.removeEventListener("gestureend", preventGesture);
      document.removeEventListener("touchmove", preventPinchTouch);
      document.removeEventListener("wheel", preventZoomWheel);
    };
  }, []);

  useEffect(() => {
    if (!enabled) return;

    let cancelled = false;
    let cleanup: (() => void) | undefined;

    const openCallback = async (url: string) => {
      if (!url.startsWith("co.talimi.mobile://")) return;
      await Browser.close().catch(() => undefined);

      const parsed = new URL(url);
      const path = `${parsed.hostname ? `/${parsed.hostname}` : ""}${parsed.pathname}`;
      if (path !== "/auth/callback") return;

      window.location.assign(`${window.location.origin}${path}${parsed.search}`);
    };

    void App.getLaunchUrl()
      .then((launch) => {
        if (launch?.url) void openCallback(launch.url);
      })
      .catch(() => undefined);

    App.addListener("appUrlOpen", ({ url }) => {
      void openCallback(url);
    })
      .then((handle) => {
        if (cancelled) void handle.remove();
        else
          cleanup = () => {
            void handle.remove();
          };
      })
      .catch(() => undefined);

    return () => {
      cancelled = true;
      cleanup?.();
    };
  }, [enabled]);

  useEffect(() => {
    refreshingRef.current = refreshing;
  }, [refreshing]);

  useEffect(() => {
    if (!enabled) return;

    const resetPull = () => {
      pullingRef.current = false;
      pullRef.current = 0;
      setPull(0);
    };

    const onTouchStart = (event: TouchEvent) => {
      if (refreshingRef.current || event.touches.length !== 1) return;
      if (isEditableTarget(event.target) || hasScrollableParentAboveTop(event.target)) return;
      startYRef.current = event.touches[0]?.clientY ?? 0;
      pullingRef.current = true;
      pullRef.current = 0;
      setPull(0);
    };

    const onTouchMove = (event: TouchEvent) => {
      if (!pullingRef.current || refreshingRef.current || event.touches.length !== 1) return;
      if (hasScrollableParentAboveTop(event.target)) return resetPull();

      const y = event.touches[0]?.clientY ?? 0;
      const delta = y - startYRef.current;
      if (delta <= 0) return resetPull();
      if (delta < 8) return;

      event.preventDefault();
      const nextPull = Math.min(MAX_PULL, (delta - 8) * 0.55);
      pullRef.current = nextPull;
      setPull(nextPull);
    };

    const onTouchEnd = () => {
      if (!pullingRef.current) return;
      pullingRef.current = false;
      if (pullRef.current >= REFRESH_TRIGGER) {
        setPull(REFRESH_TRIGGER);
        setRefreshing(true);
        window.setTimeout(() => window.location.reload(), 120);
        return;
      }
      pullRef.current = 0;
      setPull(0);
    };

    document.addEventListener("touchstart", onTouchStart, { passive: true });
    document.addEventListener("touchmove", onTouchMove, { passive: false });
    document.addEventListener("touchend", onTouchEnd);
    document.addEventListener("touchcancel", onTouchEnd);

    return () => {
      document.removeEventListener("touchstart", onTouchStart);
      document.removeEventListener("touchmove", onTouchMove);
      document.removeEventListener("touchend", onTouchEnd);
      document.removeEventListener("touchcancel", onTouchEnd);
    };
  }, [enabled]);

  if (!enabled && !pull && !refreshing) return null;

  return (
    <div
      aria-hidden
      className={cn(
        "pointer-events-none fixed left-1/2 top-3 z-[70] grid h-11 w-11 -translate-x-1/2 place-items-center rounded-full border border-border/70 bg-background/95 shadow-card backdrop-blur-xl transition-[opacity,transform]",
        pull > 0 || refreshing ? "opacity-100" : "-translate-y-8 opacity-0",
      )}
      style={{
        transform: `translate(-50%, ${refreshing ? 10 : Math.max(-32, pull - REFRESH_TRIGGER)}px) scale(${Math.max(0.72, Math.min(1, pull / REFRESH_TRIGGER))})`,
      }}
    >
      <RefreshCw
        className={cn("h-5 w-5 text-primary", refreshing && "animate-spin")}
        style={{ transform: refreshing ? undefined : `rotate(${pull * 2.6}deg)` }}
      />
    </div>
  );
}
