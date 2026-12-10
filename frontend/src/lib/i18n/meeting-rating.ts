/** Rating a completed chat video meeting (only when an administrator turned it on in Platform Settings). EN/AR/HE. */
import { useI18n } from "@/lib/i18n";

const en = {
  title: "How was this meeting?",
  star: "{n} of 5",
  send: "Send rating",
  thanks: "Thank you for your rating.",
  already: "You have already rated this meeting.",
  failed: "Could not send your rating.",
};
const ar: typeof en = {
  title: "كيف كان هذا الاجتماع؟",
  star: "{n} من 5",
  send: "إرسال التقييم",
  thanks: "شكرًا على تقييمك.",
  already: "لقد قيّمت هذا الاجتماع من قبل.",
  failed: "تعذّر إرسال تقييمك.",
};
const he: typeof en = {
  title: "איך הייתה הפגישה?",
  star: "{n} מתוך 5",
  send: "שליחת דירוג",
  thanks: "תודה על הדירוג.",
  already: "כבר דירגתם את הפגישה הזו.",
  failed: "שליחת הדירוג נכשלה.",
};
const dicts = { en, ar, he } as const;

export function useMeetingRatingText() {
  const { lang } = useI18n();
  return dicts[lang] ?? en;
}
