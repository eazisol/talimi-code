/**
 * Mentor marketplace strings added in batch 5: the availability editor and the
 * mentor-side cancel action. Arabic and Hebrew need a native review.
 */
const en = {
  mentorB5: {
    availability: {
      title: "Weekly availability",
      save: "Save",
      hint: "Students can only book inside these windows. Slots are generated in your timezone.",
      timezone: "Timezone",
      day: "Day",
      from: "From",
      to: "To",
      slotMinutes: "Slot (min)",
      removeWindow: "Remove window",
      addWindow: "Add window",
      emptyWindows: "No weekly windows yet. Students cannot book until you add one and save.",
      saved: "Availability saved",
      saveFailed: "Could not save availability",
      timezoneUpdated: "Timezone updated",
      timezoneFailed: "Could not update timezone",
      daysOffTitle: "Days off",
      daysOffHint:
        "Block one-off dates (vacation, exams). Students won't see any slot on these days.",
      date: "Date",
      noteOptional: "Note (optional)",
      notePlaceholder: "Vacation",
      block: "Block",
      pickDate: "Pick a date to block",
      blocked: "Date blocked",
      blockFailed: "Could not block that date",
      removeBlocked: "Remove blocked date",
      removeFailed: "Could not remove that date",
      noBlocked: "No blocked dates yet.",
      weekdays: ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"],
    },
    booking: {
      timezone: "Times are shown in the mentor's timezone: {tz}",
    },
    sessions: {
      cancel: "Cancel session",
      confirmCancel: "Cancel this session? The student will be notified.",
      cancelled: "Session cancelled",
      cancelFailed: "Could not cancel the session",
    },
  },
};

const ar: typeof en = {
  mentorB5: {
    availability: {
      title: "الأوقات المتاحة أسبوعيًا",
      save: "حفظ",
      hint: "يمكن للطلاب الحجز داخل هذه الفترات فقط. تُنشأ المواعيد حسب منطقتك الزمنية.",
      timezone: "المنطقة الزمنية",
      day: "اليوم",
      from: "من",
      to: "إلى",
      slotMinutes: "مدة الموعد (دقيقة)",
      removeWindow: "حذف الفترة",
      addWindow: "إضافة فترة",
      emptyWindows: "لا توجد فترات أسبوعية بعد. لن يتمكن الطلاب من الحجز حتى تضيف فترة وتحفظ.",
      saved: "تم حفظ الأوقات المتاحة",
      saveFailed: "تعذّر حفظ الأوقات المتاحة",
      timezoneUpdated: "تم تحديث المنطقة الزمنية",
      timezoneFailed: "تعذّر تحديث المنطقة الزمنية",
      daysOffTitle: "أيام الإجازة",
      daysOffHint: "احجب تواريخ محددة (إجازة، امتحانات). لن يرى الطلاب أي موعد في هذه الأيام.",
      date: "التاريخ",
      noteOptional: "ملاحظة (اختياري)",
      notePlaceholder: "إجازة",
      block: "حجب",
      pickDate: "اختر تاريخًا لحجبه",
      blocked: "تم حجب التاريخ",
      blockFailed: "تعذّر حجب هذا التاريخ",
      removeBlocked: "إزالة التاريخ المحجوب",
      removeFailed: "تعذّرت إزالة هذا التاريخ",
      noBlocked: "لا توجد تواريخ محجوبة بعد.",
      weekdays: ["الأحد", "الاثنين", "الثلاثاء", "الأربعاء", "الخميس", "الجمعة", "السبت"],
    },
    booking: {
      timezone: "الأوقات معروضة حسب المنطقة الزمنية للمرشد: {tz}",
    },
    sessions: {
      cancel: "إلغاء الجلسة",
      confirmCancel: "هل تريد إلغاء هذه الجلسة؟ سيتم إشعار الطالب.",
      cancelled: "تم إلغاء الجلسة",
      cancelFailed: "تعذّر إلغاء الجلسة",
    },
  },
};

const he: typeof en = {
  mentorB5: {
    availability: {
      title: "זמינות שבועית",
      save: "שמירה",
      hint: "סטודנטים יכולים להזמין רק בתוך החלונות האלה. המועדים נוצרים לפי אזור הזמן שלך.",
      timezone: "אזור זמן",
      day: "יום",
      from: "מ־",
      to: "עד",
      slotMinutes: "משך מועד (דק׳)",
      removeWindow: "הסרת חלון",
      addWindow: "הוספת חלון",
      emptyWindows: "עדיין אין חלונות שבועיים. סטודנטים לא יוכלו להזמין עד שתוסיף חלון ותשמור.",
      saved: "הזמינות נשמרה",
      saveFailed: "לא ניתן היה לשמור את הזמינות",
      timezoneUpdated: "אזור הזמן עודכן",
      timezoneFailed: "לא ניתן היה לעדכן את אזור הזמן",
      daysOffTitle: "ימי חופש",
      daysOffHint: "חסום תאריכים בודדים (חופשה, מבחנים). סטודנטים לא יראו מועדים בימים אלה.",
      date: "תאריך",
      noteOptional: "הערה (אופציונלי)",
      notePlaceholder: "חופשה",
      block: "חסימה",
      pickDate: "בחר תאריך לחסימה",
      blocked: "התאריך נחסם",
      blockFailed: "לא ניתן היה לחסום את התאריך",
      removeBlocked: "הסרת תאריך חסום",
      removeFailed: "לא ניתן היה להסיר את התאריך",
      noBlocked: "עדיין אין תאריכים חסומים.",
      weekdays: ["א׳", "ב׳", "ג׳", "ד׳", "ה׳", "ו׳", "ש׳"],
    },
    booking: {
      timezone: "השעות מוצגות לפי אזור הזמן של המנחה: {tz}",
    },
    sessions: {
      cancel: "ביטול המפגש",
      confirmCancel: "לבטל את המפגש? הסטודנט יקבל הודעה.",
      cancelled: "המפגש בוטל",
      cancelFailed: "לא ניתן היה לבטל את המפגש",
    },
  },
};

export const mentorB5Sections = { en, ar, he };
