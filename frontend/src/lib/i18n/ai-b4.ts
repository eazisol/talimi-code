/**
 * Translations for the user-facing messages the AI endpoints (Ask AI, questions,
 * glossary, assistant) return in English. `tx()` looks an exact phrase up in `known`;
 * these are merged into the app dictionaries by `mergeAiKnown` (see i18n-app.ts).
 *
 * Arabic (MSA) and Hebrew wording needs a native-speaker review before launch.
 */
import type { Lang } from "@/lib/i18n";

const phrases = [
  // [en, ar, he]
  [
    "The assistant is busy right now. Please try again in a moment.",
    "المساعد مشغول حاليًا. يرجى المحاولة مرة أخرى بعد قليل.",
    "העוזר עסוק כרגע. נסו שוב בעוד רגע.",
  ],
  [
    "The assistant could not answer. Please try again.",
    "تعذّر على المساعد الإجابة. يرجى المحاولة مرة أخرى.",
    "העוזר לא הצליח לענות. נסו שוב.",
  ],
  // Batch 12 (AR/HE unreviewed plain translations).
  [
    "AI daily quota reached. Please try again later.",
    "تم بلوغ حصة الذكاء الاصطناعي اليومية. يرجى المحاولة لاحقًا.",
    "הגעתם למכסת הבינה המלאכותית היומית. נסו שוב מאוחר יותר.",
  ],
  [
    "The glossary generator is busy right now. Please try again in a moment.",
    "مولّد المصطلحات مشغول حاليًا. يرجى المحاولة مرة أخرى بعد قليل.",
    "מחולל המונחים עסוק כרגע. נסו שוב בעוד רגע.",
  ],
  [
    "The glossary could not be generated. Please try again.",
    "تعذّر إنشاء قائمة المصطلحات. يرجى المحاولة مرة أخرى.",
    "לא ניתן היה ליצור את רשימת המונחים. נסו שוב.",
  ],
  [
    "The question generator is busy right now. Please try again in a moment.",
    "مولّد الأسئلة مشغول حاليًا. يرجى المحاولة مرة أخرى بعد قليل.",
    "מחולל השאלות עסוק כרגע. נסו שוב בעוד רגע.",
  ],
  [
    "Questions could not be generated. Please try again.",
    "تعذّر إنشاء الأسئلة. يرجى المحاولة مرة أخرى.",
    "לא ניתן היה ליצור שאלות. נסו שוב.",
  ],
  [
    "There is no study material to answer from yet.",
    "لا توجد مادة دراسية للإجابة منها بعد.",
    "אין עדיין חומר לימוד שאפשר לענות ממנו.",
  ],
  [
    "There is no study material to build a glossary from yet.",
    "لا توجد مادة دراسية لإنشاء قائمة مصطلحات منها بعد.",
    "אין עדיין חומר לימוד שאפשר ליצור ממנו רשימת מונחים.",
  ],
  [
    "There is no study material to build questions from yet.",
    "لا توجد مادة دراسية لإنشاء أسئلة منها بعد.",
    "אין עדיין חומר לימוד שאפשר ליצור ממנו שאלות.",
  ],
  ["Summary not found.", "لم يتم العثور على الملخص.", "הסיכום לא נמצא."],
  [
    "You have reached today's AI limit. Please try again tomorrow.",
    "لقد بلغت حد الذكاء الاصطناعي لهذا اليوم. يرجى المحاولة غدًا.",
    "הגעתם למגבלת הבינה המלאכותית להיום. נסו שוב מחר.",
  ],
  [
    "Open a summary to ask questions about it.",
    "افتح ملخصًا لتتمكن من طرح أسئلة عنه.",
    "פתחו סיכום כדי לשאול עליו שאלות.",
  ],
] as const;

const known: Record<Lang, Record<string, string>> = { en: {}, ar: {}, he: {} };
for (const [en, ar, he] of phrases) {
  known.en[en] = en;
  known.ar[en] = ar;
  known.he[en] = he;
}

/** Adds the AI phrases to each language's `known` map without replacing existing entries. */
export function mergeAiKnown(dictionaries: Record<Lang, { known: Record<string, string> }>) {
  (Object.keys(known) as Lang[]).forEach((lang) => {
    dictionaries[lang].known = { ...known[lang], ...dictionaries[lang].known };
  });
}
