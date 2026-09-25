import { useEffect, useRef } from "react";
import { useAuth } from "@/lib/auth";
import { useI18n, type Lang } from "@/lib/i18n";

/**
 * Makes the account's saved language the one the app is displayed in, so the
 * choice on the profile page follows the student to every device.
 *
 * Only a value coming back from the server is adopted. The globe menu writes
 * its choice to the profile as well, so the two controls cannot drift apart,
 * and a switch made mid-session is never silently undone.
 */
export function LocaleSync() {
  const { setLang } = useI18n();
  const auth = useAuth();
  const savedLocale = auth.user?.locale;
  const applied = useRef<Lang | null>(null);

  useEffect(() => {
    if (!savedLocale || applied.current === savedLocale) return;
    applied.current = savedLocale;
    setLang(savedLocale);
  }, [savedLocale, setLang]);

  return null;
}
