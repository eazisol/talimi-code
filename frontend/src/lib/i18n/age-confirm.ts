/** Minimum-age confirmation on sign-up (D-3). The age itself is an administrator setting. EN/AR/HE. */
import { useI18n } from "@/lib/i18n";

const en = { label: "I confirm that I am at least {age} years old." };
const ar = { label: "أؤكد أن عمري {age} سنة على الأقل." };
const he = { label: "אני מאשר/ת שגילי לפחות {age}." };
const dicts = { en, ar, he } as const;

export function useAgeConfirmText() {
  const { lang } = useI18n();
  return dicts[lang] ?? en;
}
