/** Extra labels of the Admin > Institutions form (EN/AR/HE). */
import { useI18n } from "@/lib/i18n";

const en = {
  nameAr: "Arabic name",
  nameHe: "Hebrew name",
  type: "Type",
  university: "University",
  college: "College",
  other: "Other",
  order: "Display order (smaller = earlier)",
  majorNotOffered:
    "This institution does not offer the major you chose. Please choose your major again.",
};
const ar: typeof en = {
  nameAr: "الاسم بالعربية",
  nameHe: "الاسم بالعبرية",
  type: "النوع",
  university: "جامعة",
  college: "كلية",
  other: "أخرى",
  order: "ترتيب العرض (الأصغر = أولًا)",
  majorNotOffered: "هذه المؤسسة لا تقدّم التخصص الذي اخترته. يُرجى اختيار تخصصك من جديد.",
};
const he: typeof en = {
  nameAr: "שם בערבית",
  nameHe: "שם בעברית",
  type: "סוג",
  university: "אוניברסיטה",
  college: "מכללה",
  other: "אחר",
  order: "סדר תצוגה (קטן = קודם)",
  majorNotOffered: "המוסד אינו מציע את התחום שבחרת. נא לבחור את התחום מחדש.",
};
const dicts = { en, ar, he } as const;

export function useCollegeFormText() {
  const { lang } = useI18n();
  return dicts[lang] ?? en;
}
