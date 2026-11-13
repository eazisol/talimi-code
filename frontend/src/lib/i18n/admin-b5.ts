/**
 * Batch 5 (admin and marketing content): live system-health card on the admin dashboard,
 * blog slug and delete confirmation, and the public blog article page.
 */
const en = {
  adminB5: {
    healthApi: "API",
    healthQueue: "Queue worker",
    healthGemini: "Gemini AI key",
    healthOpenai: "OpenAI key",
    configured: "Configured",
    notConfigured: "Not configured",
    unknown: "Unknown",
    recordingsStored: "Recordings stored",
    recordingsBody: "Total size of uploaded lecture audio",
    slug: "URL slug",
    slugHelp: "Optional. Leave empty to generate one from the title.",
    confirmDelete: "Delete this article permanently?",
    viewOnSite: "View on site",
  },
  blogArticle: {
    back: "Back to the blog",
    notFoundTitle: "Article not found",
    notFoundBody: "This article does not exist or is no longer published.",
    loading: "Loading article…",
    minRead: "{count} min read",
    by: "By {author}",
  },
};

const ar: typeof en = {
  adminB5: {
    healthApi: "واجهة API",
    healthQueue: "معالج الطوابير",
    healthGemini: "مفتاح Gemini للذكاء الاصطناعي",
    healthOpenai: "مفتاح OpenAI",
    configured: "مُعدّ",
    notConfigured: "غير مُعدّ",
    unknown: "غير معروف",
    recordingsStored: "التسجيلات المخزّنة",
    recordingsBody: "الحجم الإجمالي لملفات المحاضرات الصوتية المرفوعة",
    slug: "معرّف الرابط",
    slugHelp: "اختياري. اتركه فارغًا لإنشائه تلقائيًا من العنوان.",
    confirmDelete: "هل تريد حذف هذه المقالة نهائيًا؟",
    viewOnSite: "عرض في الموقع",
  },
  blogArticle: {
    back: "العودة إلى المدونة",
    notFoundTitle: "المقالة غير موجودة",
    notFoundBody: "هذه المقالة غير موجودة أو لم تعد منشورة.",
    loading: "جارٍ تحميل المقالة…",
    minRead: "{count} دقائق للقراءة",
    by: "بقلم {author}",
  },
};

const he: typeof en = {
  adminB5: {
    healthApi: "ממשק API",
    healthQueue: "עובד התורים",
    healthGemini: "מפתח Gemini",
    healthOpenai: "מפתח OpenAI",
    configured: "מוגדר",
    notConfigured: "לא מוגדר",
    unknown: "לא ידוע",
    recordingsStored: "הקלטות מאוחסנות",
    recordingsBody: "הגודל הכולל של קובצי אודיו של הרצאות שהועלו",
    slug: "מזהה כתובת (slug)",
    slugHelp: "אופציונלי. השאירו ריק כדי ליצור אוטומטית מהכותרת.",
    confirmDelete: "למחוק את המאמר הזה לצמיתות?",
    viewOnSite: "צפייה באתר",
  },
  blogArticle: {
    back: "חזרה לבלוג",
    notFoundTitle: "המאמר לא נמצא",
    notFoundBody: "המאמר הזה לא קיים או שאינו מפורסם עוד.",
    loading: "טוען מאמר…",
    minRead: "{count} דקות קריאה",
    by: "מאת {author}",
  },
};

export const adminB5Sections = { en, ar, he };
