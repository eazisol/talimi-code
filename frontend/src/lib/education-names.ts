import type { Lang } from "@/lib/i18n";

/** Display names for the seeded institutions and majors (QA T-06). Unknown names (anything an admin adds) are shown as typed. */
const NAMES: Record<string, { ar: string; he: string }> = {
  "Harvard University": { ar: "جامعة هارفارد", he: "אוניברסיטת הרווארד" },
  "Stanford University": { ar: "جامعة ستانفورد", he: "אוניברסיטת סטנפורד" },
  Stanford: { ar: "ستانفورد", he: "סטנפורד" },
  MIT: { ar: "معهد ماساتشوستس للتكنولوجيا (MIT)", he: "MIT" },
  "University of Cambridge": { ar: "جامعة كامبريدج", he: "אוניברסיטת קיימברידג׳" },
  "Oxford University": { ar: "جامعة أكسفورد", he: "אוניברסיטת אוקספורד" },
  Oxford: { ar: "أكسفورد", he: "אוקספורד" },
  "Tel Aviv University": { ar: "جامعة تل أبيب", he: "אוניברסיטת תל אביב" },
  "Hebrew University of Jerusalem": {
    ar: "الجامعة العبرية في القدس",
    he: "האוניברסיטה העברית בירושלים",
  },
  "Technion - Israel Institute of Technology": {
    ar: "التخنيون - معهد إسرائيل للتكنولوجيا",
    he: "הטכניון - מכון טכנולוגי לישראל",
  },
  Technion: { ar: "التخنيون", he: "הטכניון" },
  "University of Toronto": { ar: "جامعة تورنتو", he: "אוניברסיטת טורונטו" },
  "McGill University": { ar: "جامعة ماكغيل", he: "אוניברסיטת מקגיל" },
  "Computer Science": { ar: "علوم الحاسوب", he: "מדעי המחשב" },
  "Software Engineering": { ar: "هندسة البرمجيات", he: "הנדסת תוכנה" },
  "Data Science": { ar: "علم البيانات", he: "מדע הנתונים" },
  "Artificial Intelligence": { ar: "الذكاء الاصطناعي", he: "בינה מלאכותית" },
  "Business Administration": { ar: "إدارة الأعمال", he: "מנהל עסקים" },
  Economics: { ar: "الاقتصاد", he: "כלכלה" },
  Psychology: { ar: "علم النفس", he: "פסיכולוגיה" },
  Medicine: { ar: "الطب", he: "רפואה" },
  Law: { ar: "الحقوق", he: "משפטים" },
  Engineering: { ar: "الهندسة", he: "הנדסה" },
  Physics: { ar: "الفيزياء", he: "פיזיקה" },
  Mathematics: { ar: "الرياضيات", he: "מתמטיקה" },
  Chemistry: { ar: "الكيمياء", he: "כימיה" },
  Biology: { ar: "الأحياء", he: "ביולוגיה" },
  Communications: { ar: "الاتصال والإعلام", he: "תקשורת" },
};

export function eduName(
  name: string,
  lang: Lang,
  own?: { nameAr?: string; nameHe?: string },
): string {
  if (lang === "en") return name;
  // Names an administrator entered for the institution win over the built-in list.
  const entered = lang === "ar" ? own?.nameAr : own?.nameHe;
  if (entered) return entered;
  return NAMES[name]?.[lang] ?? name;
}
