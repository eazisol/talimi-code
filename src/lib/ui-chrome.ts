import { useEffect, useState } from "react";

/**
 * Tiny global flag used to temporarily hide app chrome (mobile tab bar,
 * assistant bot) while a page shows a full-width contextual toolbar.
 */
let hidden = false;
const listeners = new Set<(value: boolean) => void>();

export function setChromeHidden(value: boolean) {
  if (hidden === value) return;
  hidden = value;
  listeners.forEach((listener) => listener(value));
}

export function useChromeHidden() {
  const [value, setValue] = useState(hidden);
  useEffect(() => {
    listeners.add(setValue);
    setValue(hidden);
    return () => {
      listeners.delete(setValue);
    };
  }, []);
  return value;
}
