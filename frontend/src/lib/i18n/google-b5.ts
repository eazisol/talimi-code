/**
 * Google Drive strings added in batch 5 (Arabic and Hebrew need a native review).
 */
const en = {
  googleB5: {
    loadMore: "Load more files",
    reconnectNeeded: "Talimi no longer has access to your Google Drive. Please connect it again.",
    rateLimited: "Google is busy right now. Wait a moment and try again.",
    unavailable: "Google Drive could not be reached. Try again in a moment.",
    rejected: "Google Drive could not list those files.",
  },
};

const ar: typeof en = {
  googleB5: {
    loadMore: "تحميل المزيد من الملفات",
    reconnectNeeded:
      "لم يعد لدى تعليمي صلاحية الوصول إلى Google Drive الخاص بك. يرجى ربطه من جديد.",
    rateLimited: "خدمة Google مشغولة حاليًا. انتظر قليلًا ثم حاول مرة أخرى.",
    unavailable: "تعذر الوصول إلى Google Drive. حاول مرة أخرى بعد قليل.",
    rejected: "تعذر على Google Drive عرض هذه الملفات.",
  },
};

const he: typeof en = {
  googleB5: {
    loadMore: "טעינת קבצים נוספים",
    reconnectNeeded: "לתלימי אין עוד גישה ל-Google Drive שלכם. יש לחבר אותו מחדש.",
    rateLimited: "Google עמוס כרגע. המתינו רגע ונסו שוב.",
    unavailable: "לא ניתן להגיע ל-Google Drive. נסו שוב בעוד רגע.",
    rejected: "Google Drive לא הצליח להציג את הקבצים האלה.",
  },
};

export const googleB5Sections = { en, ar, he };
