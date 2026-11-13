/**
 * Public share page strings added in batch 5 (Arabic and Hebrew need a native review).
 */
const en = {
  studyB5: {
    sharedBadge: "Shared summary",
    sharedBy: "Shared via Talimi",
    loading: "Loading shared summary...",
    notFoundTitle: "This link is no longer available",
    notFoundBody: "The owner may have stopped sharing this summary, or the link is not valid.",
    errorTitle: "We couldn't load this summary",
    errorBody: "Check your connection and try again.",
    retry: "Try again",
    cta: "Make your own study summaries with Talimi",
    home: "Go to Talimi",
    emptyBody: "This summary has no content yet.",
    fileTooLarge: "This file is larger than 100 MB. Choose a smaller PDF or EPUB.",
    fileRejected: "The file could not be uploaded. Use a PDF or EPUB of up to 100 MB.",
  },
};

const ar: typeof en = {
  studyB5: {
    sharedBadge: "ملخص مشترك",
    sharedBy: "تمت المشاركة عبر Talimi",
    loading: "جارٍ تحميل الملخص المشترك...",
    notFoundTitle: "هذا الرابط لم يعد متاحًا",
    notFoundBody: "ربما أوقف المالك مشاركة هذا الملخص، أو أن الرابط غير صالح.",
    errorTitle: "تعذّر تحميل هذا الملخص",
    errorBody: "تحقق من اتصالك بالإنترنت وحاول مرة أخرى.",
    retry: "حاول مرة أخرى",
    cta: "أنشئ ملخصاتك الدراسية الخاصة مع Talimi",
    home: "الانتقال إلى Talimi",
    emptyBody: "لا يحتوي هذا الملخص على محتوى بعد.",
    fileTooLarge: "حجم هذا الملف أكبر من 100 ميغابايت. اختر ملف PDF أو EPUB أصغر.",
    fileRejected: "تعذّر رفع الملف. استخدم ملف PDF أو EPUB بحجم لا يتجاوز 100 ميغابايت.",
  },
};

const he: typeof en = {
  studyB5: {
    sharedBadge: "סיכום משותף",
    sharedBy: "שותף דרך Talimi",
    loading: "טוען את הסיכום המשותף...",
    notFoundTitle: "הקישור הזה כבר אינו זמין",
    notFoundBody: "ייתכן שהבעלים הפסיק לשתף את הסיכום, או שהקישור אינו תקין.",
    errorTitle: "לא הצלחנו לטעון את הסיכום",
    errorBody: "בדקו את החיבור ונסו שוב.",
    retry: "נסו שוב",
    cta: "צרו סיכומי לימוד משלכם עם Talimi",
    home: "מעבר ל-Talimi",
    emptyBody: "לסיכום הזה אין עדיין תוכן.",
    fileTooLarge: "הקובץ גדול מ-100 מ״ב. בחרו קובץ PDF או EPUB קטן יותר.",
    fileRejected: "לא ניתן היה להעלות את הקובץ. השתמשו בקובץ PDF או EPUB עד 100 מ״ב.",
  },
};

export const studyB5Sections = { en, ar, he };
