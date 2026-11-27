/**
 * Batch 6 (B6) — Profile + Subscription unified screen string additions and
 * sidebar-collapse button labels.
 * Arabic (MSA) and Hebrew: machine-translated; pending native review.
 */

const en = {
  profileSubscriptionB6: {
    tabProfile: "Profile",
    tabSubscription: "Subscription",
    subscriptionPageTitle: "My Subscription",
    currentPlan: "Current plan",
    statusLabel: "Status",
    statusActive: "Active",
    statusInactive: "Inactive",
    statusTrialing: "Trialing",
    statusCanceled: "Canceled",
    usageHeading: "Usage this month",
    uploadsUsed: "{used} of {limit} uploads used",
    uploadsUnlimited: "{used} uploads used (unlimited)",
    noUsageData: "Usage data unavailable",
    managePlan: "View plans & upgrade",
    managePlanHint: "Opens the pricing page — no payment is charged",
    freePlan: "Free",
    noSubscription: "No active subscription",
    renewsOn: "Renews on {date}",
    noRenewalDate: "No renewal date on file",
  },
};

const ar: typeof en = {
  profileSubscriptionB6: {
    tabProfile: "الملف الشخصي",
    tabSubscription: "الاشتراك",
    subscriptionPageTitle: "اشتراكي",
    currentPlan: "الخطة الحالية",
    statusLabel: "الحالة",
    statusActive: "نشط",
    statusInactive: "غير نشط",
    statusTrialing: "تجريبي",
    statusCanceled: "ملغى",
    usageHeading: "الاستخدام هذا الشهر",
    uploadsUsed: "استُخدم {used} من {limit} رفع",
    uploadsUnlimited: "استُخدم {used} رفع (غير محدود)",
    noUsageData: "بيانات الاستخدام غير متاحة",
    managePlan: "عرض الخطط والترقية",
    managePlanHint: "يفتح صفحة الأسعار — لا يتطلب دفعًا",
    freePlan: "مجاني",
    noSubscription: "لا يوجد اشتراك نشط",
    renewsOn: "يتجدد في {date}",
    noRenewalDate: "لا يوجد تاريخ تجديد مسجّل",
  },
};

const he: typeof en = {
  profileSubscriptionB6: {
    tabProfile: "פרופיל",
    tabSubscription: "מנוי",
    subscriptionPageTitle: "המנוי שלי",
    currentPlan: "מנוי נוכחי",
    statusLabel: "סטטוס",
    statusActive: "פעיל",
    statusInactive: "לא פעיל",
    statusTrialing: "ניסיון",
    statusCanceled: "בוטל",
    usageHeading: "שימוש החודש",
    uploadsUsed: "נוצלו {used} מתוך {limit} העלאות",
    uploadsUnlimited: "נוצלו {used} העלאות (ללא הגבלה)",
    noUsageData: "נתוני שימוש אינם זמינים",
    managePlan: "צפה במנויים ושדרג",
    managePlanHint: "פותח את דף התמחור — ללא חיוב",
    freePlan: "חינם",
    noSubscription: "אין מנוי פעיל",
    renewsOn: "מתחדש ב-{date}",
    noRenewalDate: "אין תאריך חידוש במערכת",
  },
};

export const profileSubscriptionB6Sections = { en, ar, he };
