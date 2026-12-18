/**
 * Planner workflow strings (complete/reopen, due states, reminder snooze, retry).
 * Stored under `plannerG5` so it never collides with the shallow-merged `planner` section.
 * AR/HE are simple, UNREVIEWED translations pending native review.
 */
const en = {
  plannerG5: {
    markDone: "Mark done",
    reopen: "Reopen",
    overdue: "Overdue",
    dueToday: "Due today",
    dueSoon: "Due soon",
    noDueDate: "No due date",
    retry: "Try again",
    loading: "Loading your planner…",
    updateFailed: "Could not update.",
    goalAddProgress: "Add 1 progress",
    goalComplete: "Goal reached",
    snooze: "Snooze",
    snoozeHour: "In 1 hour",
    snoozeDay: "Tomorrow, same time",
    snoozed: "Reminder snoozed.",
    dismiss: "Dismiss",
    dismissed: "Reminder dismissed.",
    reminderDue: "Due now",
    reminderOverdue: "Missed",
    reminderUpcoming: "Upcoming",
    showDone: "Show completed",
    hideDone: "Hide completed",
    remindAtRequired: "Choose a date and time for the reminder.",
  },
};

const ar: typeof en = {
  plannerG5: {
    markDone: "تحديد كمكتمل",
    reopen: "إعادة فتح",
    overdue: "متأخر",
    dueToday: "مستحق اليوم",
    dueSoon: "مستحق قريباً",
    noDueDate: "بلا موعد",
    retry: "حاول مرة أخرى",
    loading: "جارٍ تحميل المخطط…",
    updateFailed: "تعذّر التحديث.",
    goalAddProgress: "إضافة تقدم 1",
    goalComplete: "تم بلوغ الهدف",
    snooze: "تأجيل",
    snoozeHour: "بعد ساعة",
    snoozeDay: "غداً في نفس الوقت",
    snoozed: "تم تأجيل التذكير.",
    dismiss: "إخفاء",
    dismissed: "تم إخفاء التذكير.",
    reminderDue: "الآن",
    reminderOverdue: "فائت",
    reminderUpcoming: "قادم",
    showDone: "إظهار المكتمل",
    hideDone: "إخفاء المكتمل",
    remindAtRequired: "اختر تاريخاً ووقتاً للتذكير.",
  },
};

const he: typeof en = {
  plannerG5: {
    markDone: "סמנו כהושלם",
    reopen: "פתחו מחדש",
    overdue: "באיחור",
    dueToday: "להיום",
    dueSoon: "בקרוב",
    noDueDate: "ללא תאריך יעד",
    retry: "נסו שוב",
    loading: "טוען את המתכנן…",
    updateFailed: "העדכון נכשל.",
    goalAddProgress: "הוסיפו התקדמות 1",
    goalComplete: "היעד הושג",
    snooze: "דחה",
    snoozeHour: "בעוד שעה",
    snoozeDay: "מחר באותה שעה",
    snoozed: "התזכורת נדחתה.",
    dismiss: "סגור",
    dismissed: "התזכורת נסגרה.",
    reminderDue: "עכשיו",
    reminderOverdue: "הוחמצה",
    reminderUpcoming: "קרובה",
    showDone: "הציגו שהושלמו",
    hideDone: "הסתר שהושלמו",
    remindAtRequired: "בחרו תאריך ושעה לתזכורת.",
  },
};

export const plannerG5Sections = { en, ar, he };
