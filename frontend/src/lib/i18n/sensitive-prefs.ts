/** Strings for the voluntary, consent-based sensitive provider preference (M4-12). EN/AR/HE. */
import { useI18n } from "@/lib/i18n";

const en = {
  providerTitle: "Optional: let students find you by gender",
  providerHelp:
    "Some students ask for a provider of a certain gender. This is completely optional. Your answer is never shown on your public profile, to students or to anyone else. It is only used inside a recommendation when a student explicitly asks for it, and only if you agree below. You can withdraw at any time and it stops straight away.",
  gender: "Your gender (optional)",
  none: "I prefer not to say",
  female: "Female",
  male: "Male",
  consent: "I agree that Talimi may use this only to match me when a student asks for it",
  save: "Save",
  saved: "Saved",
  failed: "Could not save.",
  withdraw: "Withdraw consent",
  active: "Consent is active.",
  inactive: "Consent is not given: this detail is not used.",
  platformOff: "This feature is currently switched off by Talimi, so nothing is used yet.",
  studentTitle: "Provider gender (only if you want it)",
  studentHelp:
    "Only providers who chose to share this and agreed to its use can match. It is never guessed from names or photos, and it is never shown to anyone else.",
  studentAny: "No preference",
};

const ar: typeof en = {
  providerTitle: "اختياري: السماح للطلاب بالعثور عليك حسب الجنس",
  providerHelp:
    "يطلب بعض الطلاب مزوّداً من جنس معيّن. هذا اختياري تماماً. لا تظهر إجابتكم أبداً في ملفكم العام ولا للطلاب ولا لأي جهة أخرى. تُستخدم فقط داخل التوصية عندما يطلبها الطالب صراحةً، وفقط إذا وافقتم أدناه. يمكنكم الانسحاب في أي وقت ويتوقف الاستخدام فوراً.",
  gender: "جنسكم (اختياري)",
  none: "أفضّل عدم الإفصاح",
  female: "أنثى",
  male: "ذكر",
  consent: "أوافق على أن تستخدم تعليمي هذه المعلومة فقط لمطابقتي عندما يطلب طالب ذلك",
  save: "حفظ",
  saved: "تم الحفظ",
  failed: "تعذّر الحفظ.",
  withdraw: "سحب الموافقة",
  active: "الموافقة مفعّلة.",
  inactive: "لم تُمنح الموافقة: لا تُستخدم هذه المعلومة.",
  platformOff: "هذه الميزة متوقفة حالياً من تعليمي، لذلك لا يُستخدم شيء بعد.",
  studentTitle: "جنس المزوّد (فقط إذا رغبتم)",
  studentHelp:
    "يمكن مطابقة المزوّدين الذين اختاروا مشاركة هذه المعلومة ووافقوا على استخدامها فقط. لا يتم تخمينها من الأسماء أو الصور ولا تُعرض لأي شخص آخر.",
  studentAny: "لا تفضيل",
};

const he: typeof en = {
  providerTitle: "אופציונלי: לאפשר לסטודנטים למצוא אתכם לפי מגדר",
  providerHelp:
    "חלק מהסטודנטים מבקשים נותן שירות ממגדר מסוים. זה אופציונלי לחלוטין. התשובה שלכם לא תוצג בפרופיל הציבורי, לסטודנטים או לאף גורם אחר. היא משמשת רק בתוך המלצה כשסטודנט מבקש זאת במפורש, ורק אם הסכמתם למטה. אפשר לבטל בכל עת והשימוש נפסק מיד.",
  gender: "המגדר שלכם (אופציונלי)",
  none: "מעדיף/ה לא לציין",
  female: "נקבה",
  male: "זכר",
  consent: "אני מסכים/ה שתלימי תשתמש במידע זה רק כדי להתאים אותי כשסטודנט מבקש זאת",
  save: "שמירה",
  saved: "נשמר",
  failed: "השמירה נכשלה.",
  withdraw: "ביטול ההסכמה",
  active: "ההסכמה פעילה.",
  inactive: "לא ניתנה הסכמה: המידע לא בשימוש.",
  platformOff: "התכונה כבויה כרגע על ידי תלימי, ולכן עדיין לא נעשה בה שימוש.",
  studentTitle: "מגדר נותן השירות (רק אם תרצו)",
  studentHelp:
    "רק נותני שירות שבחרו לשתף ואישרו את השימוש יכולים להתאים. המידע לא מנוחש משמות או מתמונות ולא מוצג לאף אחד אחר.",
  studentAny: "אין העדפה",
};

const dicts = { en, ar, he } as const;

export function useSensitivePrefsText() {
  const { lang } = useI18n();
  return dicts[lang] ?? en;
}
