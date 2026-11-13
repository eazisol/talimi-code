import { useEffect, useRef } from "react";

/**
 * Cross-screen "your data changed" signal.
 *
 * Screens keep their own local copies of courses, folders and books. When one
 * screen creates or moves something, it announces it here so any other mounted
 * screen refetches, and every screen also refetches when the tab regains focus.
 */
export type StudentDataKind = "courses" | "folders" | "books" | "summaries";

const EVENT_NAME = "talimi:student-data";

export function announceStudentDataChange(...kinds: StudentDataKind[]) {
  if (typeof window === "undefined") return;
  window.dispatchEvent(new CustomEvent<StudentDataKind[]>(EVENT_NAME, { detail: kinds }));
}

/**
 * Runs `refresh` when any of `kinds` is announced, and when the page becomes
 * visible or the window regains focus (throttled so focus+visibility fire once).
 */
export function useStudentDataRefresh(
  kinds: StudentDataKind[],
  refresh: () => void | Promise<unknown>,
) {
  const latest = useRef(refresh);
  latest.current = refresh;
  const key = kinds.join(",");

  useEffect(() => {
    if (typeof window === "undefined") return;
    const watched = new Set(key.split(",").filter(Boolean) as StudentDataKind[]);
    let lastRun = 0;

    const run = () => {
      const now = Date.now();
      if (now - lastRun < 1000) return;
      lastRun = now;
      void latest.current();
    };

    const onChange = (event: Event) => {
      const detail = (event as CustomEvent<StudentDataKind[]>).detail ?? [];
      if (detail.some((kind) => watched.has(kind))) run();
    };
    const onVisible = () => {
      if (document.visibilityState === "visible") run();
    };

    window.addEventListener(EVENT_NAME, onChange);
    window.addEventListener("focus", run);
    document.addEventListener("visibilitychange", onVisible);
    return () => {
      window.removeEventListener(EVENT_NAME, onChange);
      window.removeEventListener("focus", run);
      document.removeEventListener("visibilitychange", onVisible);
    };
  }, [key]);
}
