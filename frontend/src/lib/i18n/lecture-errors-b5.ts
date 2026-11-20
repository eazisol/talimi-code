/**
 * Friendly, translated messages for the stable `failure_code` the API attaches to a
 * failed lecture (see backend App\Support\LectureFailure). The raw English
 * `failure_reason` is only a fallback for unknown codes.
 *
 * Arabic (MSA) and Hebrew wording needs a native-speaker review before launch.
 */
const en = {
  lectureErrors: {
    timeout: "Processing took too long and was stopped. Please try again.",
    provider_blocked:
      "The AI could not produce a summary from this recording. It may be silent or unclear. Please try again or upload a clearer file.",
    provider_unavailable: "The AI service is busy right now. Please try again in a few minutes.",
    invalid_file:
      "We could not read this file. Check that it is a supported audio or video file and not too large, then upload it again.",
    quota: "The AI service is over its limit right now. Please try again later.",
    quota_exhausted:
      "The AI service has reached its daily limit. Your recording is saved. Please use Retry later today or tomorrow.",
    provider_unreachable:
      "We could not reach the AI service for a while. Your recording is saved. Please use Retry in a few minutes.",
    processing_failed: "Talimi could not process this recording. Please try again.",
  },
};

const ar: typeof en = {
  lectureErrors: {
    timeout: "استغرقت المعالجة وقتًا طويلًا فتوقفت. يرجى المحاولة مرة أخرى.",
    provider_blocked:
      "تعذّر على الذكاء الاصطناعي إنشاء ملخص من هذا التسجيل. قد يكون صامتًا أو غير واضح. حاول مرة أخرى أو ارفع ملفًا أوضح.",
    provider_unavailable: "خدمة الذكاء الاصطناعي مشغولة حاليًا. يرجى المحاولة بعد بضع دقائق.",
    invalid_file:
      "تعذّرت قراءة هذا الملف. تأكد من أنه ملف صوتي أو مرئي مدعوم وأن حجمه ليس كبيرًا جدًا، ثم ارفعه من جديد.",
    quota: "خدمة الذكاء الاصطناعي تجاوزت حدّها حاليًا. يرجى المحاولة لاحقًا.",
    quota_exhausted:
      "بلغت خدمة الذكاء الاصطناعي حدّها اليومي. تسجيلك محفوظ. يرجى استخدام «إعادة المحاولة» لاحقًا اليوم أو غدًا.",
    provider_unreachable:
      "تعذّر الوصول إلى خدمة الذكاء الاصطناعي لفترة. تسجيلك محفوظ. يرجى استخدام «إعادة المحاولة» بعد بضع دقائق.",
    processing_failed: "تعذّرت على تعليمي معالجة هذا التسجيل. يرجى المحاولة مرة أخرى.",
  },
};

const he: typeof en = {
  lectureErrors: {
    timeout: "העיבוד נמשך זמן רב מדי ונעצר. נסו שוב.",
    provider_blocked:
      "הבינה המלאכותית לא הצליחה ליצור סיכום מההקלטה הזו. ייתכן שהיא שקטה או לא ברורה. נסו שוב או העלו קובץ ברור יותר.",
    provider_unavailable: "שירות הבינה המלאכותית עמוס כרגע. נסו שוב בעוד כמה דקות.",
    invalid_file:
      "לא הצלחנו לקרוא את הקובץ הזה. ודאו שזה קובץ שמע או וידאו נתמך ושאינו גדול מדי, והעלו אותו שוב.",
    quota: "שירות הבינה המלאכותית חרג מהמכסה כרגע. נסו שוב מאוחר יותר.",
    quota_exhausted:
      "שירות הבינה המלאכותית הגיע למגבלה היומית. ההקלטה שלכם שמורה. השתמשו ב״נסה שוב״ בהמשך היום או מחר.",
    provider_unreachable:
      "לא הצלחנו להגיע לשירות הבינה המלאכותית זמן מה. ההקלטה שלכם שמורה. השתמשו ב״נסה שוב״ בעוד כמה דקות.",
    processing_failed: "Talimi לא הצליחה לעבד את ההקלטה הזו. נסו שוב.",
  },
};

export const lectureErrorsB5Sections = { en, ar, he };

/** Translated message for a known `failure_code`, or null so callers fall back to the raw text. */
export function lectureFailureMessage(
  t: { lectureErrors: Record<string, string> },
  code: string | null | undefined,
): string | null {
  return code && Object.prototype.hasOwnProperty.call(t.lectureErrors, code)
    ? t.lectureErrors[code]
    : null;
}
