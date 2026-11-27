/**
 * Upload allowance text (Free plan: 3 lectures a week, 120 minutes per lecture; other plans: monthly).
 * English, Arabic and Hebrew. Arabic/Hebrew wording needs a native-speaker review before launch.
 */
const en = {
  uploadQuota: {
    weeklyHeading: "Lectures this week",
    monthlyHeading: "Uploads this month",
    weeklyUsed: "{used} of {limit} lectures used this week",
    monthlyUsed: "{used} of {limit} uploads used this month",
    unlimited: "{used} uploads used (unlimited)",
    remaining: "{count} left",
    remainingOne: "1 left",
    noneLeft: "No lectures left",
    renewsOn: "Renews on {date}",
    maxLength: "Up to {minutes} minutes per lecture",
    exhausted: "You have used all {limit} lectures this week. Your allowance renews on {date}.",
    unavailable: "Usage unavailable",
  },
};

const ar: typeof en = {
  uploadQuota: {
    weeklyHeading: "المحاضرات هذا الأسبوع",
    monthlyHeading: "عمليات الرفع هذا الشهر",
    weeklyUsed: "استُخدمت {used} من {limit} محاضرات هذا الأسبوع",
    monthlyUsed: "استُخدمت {used} من {limit} عمليات رفع هذا الشهر",
    unlimited: "استُخدمت {used} عمليات رفع (غير محدود)",
    remaining: "متبقٍ {count}",
    remainingOne: "متبقية محاضرة واحدة",
    noneLeft: "لا توجد محاضرات متبقية",
    renewsOn: "يتجدد في {date}",
    maxLength: "حتى {minutes} دقيقة لكل محاضرة",
    exhausted: "لقد استخدمت جميع محاضراتك الـ {limit} هذا الأسبوع. يتجدد رصيدك في {date}.",
    unavailable: "بيانات الاستخدام غير متاحة",
  },
};

const he: typeof en = {
  uploadQuota: {
    weeklyHeading: "הרצאות השבוע",
    monthlyHeading: "העלאות החודש",
    weeklyUsed: "נוצלו {used} מתוך {limit} הרצאות השבוע",
    monthlyUsed: "נוצלו {used} מתוך {limit} העלאות החודש",
    unlimited: "נוצלו {used} העלאות (ללא הגבלה)",
    remaining: "נותרו {count}",
    remainingOne: "נותרה הרצאה אחת",
    noneLeft: "לא נותרו הרצאות",
    renewsOn: "מתחדש ב-{date}",
    maxLength: "עד {minutes} דקות להרצאה",
    exhausted: "ניצלתם את כל {limit} ההרצאות השבוע. המכסה מתחדשת ב-{date}.",
    unavailable: "נתוני שימוש אינם זמינים",
  },
};

export const uploadQuotaSections = { en, ar, he };
