/**
 * Batch 8 (CM-B8-*) — Complete multilingual support gaps.
 *
 * Covers areas that were Partial or Pending across planner/reminders,
 * study workspace chrome, summary editor chrome, Ask AI panel,
 * profile+subscription combined view, common dialogs/validation, and
 * notification display strings.
 *
 * AR/HE translations are machine-assisted MSA/Modern Hebrew.
 * ⚠ NATIVE REVIEW PENDING — do not publish as final until a fluent
 *   Arabic and Hebrew speaker has signed off on this file.
 *
 * UGC POLICY: user-generated content (reminder titles, assignment titles,
 * course names, summary text, chat messages) is NEVER auto-translated.
 * Only UI chrome strings live here.
 */

// ---------------------------------------------------------------------------
// 1. Reminder dialog extra chrome (CM-B8-01)
//    The assistant-g5.ts covers tab labels + CRUD actions.
//    These are the dialog header strings, type labels, and timezone note.
// ---------------------------------------------------------------------------
const en = {
  reminderDialogB8: {
    addTitle: "Add reminder",
    editTitle: "Edit reminder",
    titlePlaceholder: "e.g. Study for biology exam",
    descriptionLabel: "Description",
    descriptionPlaceholder: "Optional notes about this reminder",
    typeLabel: "Type",
    typeExam: "Exam",
    typeHomework: "Homework / assignment",
    typeMilestone: "Milestone",
    typePersonal: "Personal",
    timezoneNote: "Time is shown in your local timezone ({zone}).",
    deliveredVia: "Delivered via in-app notification",
    rescheduled: "Reminder rescheduled.",
    rescheduleFailed: "Could not reschedule reminder.",
    snoozeMenu: "Snooze options",
  },

  // -------------------------------------------------------------------------
  // 2. Preferences page chrome (CM-B8-02)
  //    profileSettings in account.ts already covers notification toggles.
  //    These are the preference-section headings and inline hints.
  // -------------------------------------------------------------------------
  preferencesB8: {
    sectionReminders: "Reminders",
    sectionLanguage: "Language & region",
    sectionAppearance: "Appearance",
    sectionPrivacy: "Privacy & data",
    languageHint:
      "Talimi displays in this language and sends system emails in it. Your summaries keep their own language.",
    rtlNote: "Arabic and Hebrew switch the layout to right-to-left automatically.",
    timezoneLabel: "Timezone",
    timezoneDetected: "Detected: {zone}",
    timezoneBody:
      "Session times and reminder notifications use this timezone. Change it if Talimi detects the wrong one.",
    savePreferences: "Save preferences",
    preferencesSaved: "Preferences saved.",
    preferencesFailed: "Could not save preferences.",
  },

  // -------------------------------------------------------------------------
  // 3. Study workspace chrome (CM-B8-03)
  //    CM-B2 (unified workspace) is not built yet; these string keys act as
  //    the agreed-upon translation contract so the feature can land i18n-ready.
  // -------------------------------------------------------------------------
  studyWorkspaceB8: {
    pageTitle: "Study workspace",
    tabSummaries: "Summaries",
    tabBooks: "Books",
    tabFlashcards: "Flashcards",
    tabQuizzes: "Quizzes",
    tabGlossary: "Glossary",
    contextLabel: "Context",
    noContext: "No course selected",
    selectCourse: "Select a course",
    allCourses: "All courses",
    clearContext: "Clear context",
    deepLinkRestored: "Restored to {tab}.",
    loading: "Loading workspace…",
    loadFailed: "Could not load the workspace.",
  },

  // -------------------------------------------------------------------------
  // 4. Summary editor chrome — gaps (CM-B8-04)
  //    study.ts summaryEditor already has the core toolbar.
  //    These cover the floating toolbar accessible names and confirmation copy.
  // -------------------------------------------------------------------------
  summaryEditorB8: {
    floatingToolbarAria: "Text format toolbar",
    undo: "Undo",
    redo: "Redo",
    colorPickerAria: "Pick highlight color",
    colorRed: "Red",
    colorYellow: "Yellow",
    colorGreen: "Green",
    colorBlue: "Blue",
    colorPurple: "Purple",
    removeHighlight: "Remove highlight",
    insertImageAria: "Insert image",
    insertGraphAria: "Insert graph",
    discardConfirm: "Discard unsaved changes?",
    discardConfirmBody: "Your edits since the last save will be lost. This cannot be undone.",
    discardConfirmCta: "Discard changes",
    keepEditing: "Keep editing",
    exportPdf: "Export as PDF",
    exportPdfGenerating: "Generating PDF…",
    exportPdfFailed: "PDF export failed.",
  },

  // -------------------------------------------------------------------------
  // 5. Ask AI persistent panel chrome (CM-B8-05)
  //    CM-B3 (persistent panel) is not built yet; keys agreed in advance.
  // -------------------------------------------------------------------------
  askAiPanelB8: {
    panelTitle: "Ask AI",
    openPanel: "Open Ask AI",
    closePanel: "Close Ask AI",
    panelAria: "Ask AI panel",
    contextBadge: "Context: {title}",
    noContextBadge: "No context selected",
    inputPlaceholder: "Ask anything about your study material…",
    inputHint: "Enter to send · Shift+Enter for new line",
    send: "Send",
    thinking: "Thinking…",
    errorRetry: "Could not get an answer. Try again.",
    retry: "Retry",
    clearChat: "Clear chat",
    clearChatConfirm: "Clear this chat? History is kept in AI history.",
    newQuestion: "New question",
    bubbleYou: "You",
    bubbleAi: "AI",
    copyAnswer: "Copy answer",
    copied: "Copied.",
    sourceLabel: "Source: {title}",
    subscriptionLimit: "You have reached your AI question limit for this month.",
    upgradePlan: "Upgrade plan",
    offlineNote: "AI is unavailable right now. Try again when you're back online.",
  },

  // -------------------------------------------------------------------------
  // 6. Profile + subscription combined tab (CM-B8-06)
  //    account.ts has separate profile / pricing pages.
  //    These keys are for the merged single-screen view requested in CM-B6-01.
  // -------------------------------------------------------------------------
  profileSubscriptionB8: {
    pageTitle: "Profile & subscription",
    tabProfile: "Profile",
    tabSubscription: "Subscription",
    tabSettings: "Settings",
    currentPlan: "Current plan",
    planFree: "Free",
    planUsage: "{used} of {limit} uploads used this month",
    planUnlimited: "Unlimited uploads",
    manageSubscription: "Manage subscription",
    upgradePrompt: "Upgrade to get more uploads, AI questions and storage.",
    viewPlans: "View plans",
    noActivePlan: "No active plan.",
    subscriptionLoadFailed: "Could not load subscription details.",
    billingNote:
      "Payment processing is configured by an administrator. No real charges are taken in the current environment.",
    verificationBadge: "Verified student",
    unverifiedBadge: "Unverified",
    verifiedNote: "You qualify for student pricing.",
    unverifiedNote: "Upload proof of enrollment to get student pricing.",
  },

  // -------------------------------------------------------------------------
  // 7. Common dialog / button / validation chrome (CM-B8-07)
  //    Fills gaps the existing dictionaries do not yet cover.
  // -------------------------------------------------------------------------
  commonDialogsB8: {
    // Generic confirm dialog
    confirmTitle: "Are you sure?",
    confirmCta: "Confirm",
    cancelCta: "Cancel",
    // Generic inline validation
    fieldRequired: "This field is required.",
    titleRequired: "Title is required.",
    dateRequired: "A date is required.",
    dateInPast: "The date cannot be in the past.",
    dateInvalid: "Enter a valid date and time.",
    emailInvalid: "Enter a valid email address.",
    minLength: "Must be at least {min} characters.",
    maxLength: "Must be {max} characters or fewer.",
    // Generic async states
    saving: "Saving…",
    deleting: "Deleting…",
    loading: "Loading…",
    tryAgain: "Try again",
    // Generic success / error toasts
    saved: "Saved.",
    deleted: "Deleted.",
    genericError: "Something went wrong. Please try again.",
    networkError: "Could not reach the server. Check your connection.",
    // Form submit button states
    submit: "Submit",
    submitting: "Submitting…",
    // Pagination
    loadMore: "Load more",
    noMoreItems: "No more items.",
    // Empty states
    noResults: "No results found.",
    noResultsFor: "No results for \u201c{query}\u201d.",
  },
};

export type MultilingualB8Dict = typeof en;

// ---------------------------------------------------------------------------
// Arabic — MSA, NATIVE REVIEW PENDING
// ---------------------------------------------------------------------------
const ar: MultilingualB8Dict = {
  reminderDialogB8: {
    addTitle: "إضافة تذكير",
    editTitle: "تعديل التذكير",
    titlePlaceholder: "مثال: مراجعة اختبار الأحياء",
    descriptionLabel: "الوصف",
    descriptionPlaceholder: "ملاحظات اختيارية حول هذا التذكير",
    typeLabel: "النوع",
    typeExam: "اختبار",
    typeHomework: "واجب / مهمة",
    typeMilestone: "إنجاز",
    typePersonal: "شخصي",
    timezoneNote: "يُعرض الوقت بتوقيتك المحلي ({zone}).",
    deliveredVia: "يُرسل عبر إشعار داخل التطبيق",
    rescheduled: "تمت إعادة جدولة التذكير.",
    rescheduleFailed: "تعذّرت إعادة جدولة التذكير.",
    snoozeMenu: "خيارات التأجيل",
  },

  preferencesB8: {
    sectionReminders: "التذكيرات",
    sectionLanguage: "اللغة والمنطقة",
    sectionAppearance: "المظهر",
    sectionPrivacy: "الخصوصية والبيانات",
    languageHint: "تُعرض Talimi بهذه اللغة وتُرسل رسائل النظام بها. تحتفظ ملخصاتك بلغتها الخاصة.",
    rtlNote: "يُحوَّل تخطيط العربية والعبرية تلقائيًا إلى اليمين-لليسار.",
    timezoneLabel: "المنطقة الزمنية",
    timezoneDetected: "تم الكشف: {zone}",
    timezoneBody:
      "تستخدم أوقات الجلسات وإشعارات التذكير هذه المنطقة الزمنية. غيّرها إذا اكتشفت Talimi منطقة خاطئة.",
    savePreferences: "حفظ التفضيلات",
    preferencesSaved: "تم حفظ التفضيلات.",
    preferencesFailed: "تعذّر حفظ التفضيلات.",
  },

  studyWorkspaceB8: {
    pageTitle: "مساحة الدراسة",
    tabSummaries: "الملخصات",
    tabBooks: "الكتب",
    tabFlashcards: "البطاقات",
    tabQuizzes: "الاختبارات",
    tabGlossary: "المصطلحات",
    contextLabel: "السياق",
    noContext: "لم يُختر مساق",
    selectCourse: "اختر مساقًا",
    allCourses: "جميع المساقات",
    clearContext: "مسح السياق",
    deepLinkRestored: "تمت العودة إلى {tab}.",
    loading: "جارٍ تحميل مساحة الدراسة…",
    loadFailed: "تعذّر تحميل مساحة الدراسة.",
  },

  summaryEditorB8: {
    floatingToolbarAria: "شريط أدوات تنسيق النص",
    undo: "تراجع",
    redo: "إعادة",
    colorPickerAria: "اختر لون التظليل",
    colorRed: "أحمر",
    colorYellow: "أصفر",
    colorGreen: "أخضر",
    colorBlue: "أزرق",
    colorPurple: "بنفسجي",
    removeHighlight: "إزالة التظليل",
    insertImageAria: "إدراج صورة",
    insertGraphAria: "إدراج رسم بياني",
    discardConfirm: "تجاهل التغييرات غير المحفوظة؟",
    discardConfirmBody: "ستُفقد تعديلاتك منذ آخر حفظ. لا يمكن التراجع عن هذا.",
    discardConfirmCta: "تجاهل التغييرات",
    keepEditing: "متابعة التحرير",
    exportPdf: "تصدير بصيغة PDF",
    exportPdfGenerating: "جارٍ إنشاء PDF…",
    exportPdfFailed: "فشل تصدير PDF.",
  },

  askAiPanelB8: {
    panelTitle: "اسأل الذكاء الاصطناعي",
    openPanel: "فتح اسأل الذكاء الاصطناعي",
    closePanel: "إغلاق اسأل الذكاء الاصطناعي",
    panelAria: "لوحة اسأل الذكاء الاصطناعي",
    contextBadge: "السياق: {title}",
    noContextBadge: "لم يُختر سياق",
    inputPlaceholder: "اسأل أي شيء حول مواد دراستك…",
    inputHint: "Enter للإرسال · Shift+Enter لسطر جديد",
    send: "إرسال",
    thinking: "جارٍ التفكير…",
    errorRetry: "تعذّر الحصول على إجابة. حاول مرة أخرى.",
    retry: "إعادة المحاولة",
    clearChat: "مسح المحادثة",
    clearChatConfirm: "مسح هذه المحادثة؟ السجل محفوظ في سجل الذكاء الاصطناعي.",
    newQuestion: "سؤال جديد",
    bubbleYou: "أنت",
    bubbleAi: "الذكاء الاصطناعي",
    copyAnswer: "نسخ الإجابة",
    copied: "تم النسخ.",
    sourceLabel: "المصدر: {title}",
    subscriptionLimit: "لقد وصلت إلى حد أسئلة الذكاء الاصطناعي لهذا الشهر.",
    upgradePlan: "ترقية الخطة",
    offlineNote: "الذكاء الاصطناعي غير متاح الآن. أعد المحاولة عند العودة للإنترنت.",
  },

  profileSubscriptionB8: {
    pageTitle: "الملف الشخصي والاشتراك",
    tabProfile: "الملف الشخصي",
    tabSubscription: "الاشتراك",
    tabSettings: "الإعدادات",
    currentPlan: "الخطة الحالية",
    planFree: "مجاني",
    planUsage: "استُخدم {used} من {limit} رفعًا هذا الشهر",
    planUnlimited: "رفعات غير محدودة",
    manageSubscription: "إدارة الاشتراك",
    upgradePrompt: "قم بالترقية للحصول على المزيد من الرفعات وأسئلة الذكاء الاصطناعي والتخزين.",
    viewPlans: "عرض الخطط",
    noActivePlan: "لا توجد خطة نشطة.",
    subscriptionLoadFailed: "تعذّر تحميل تفاصيل الاشتراك.",
    billingNote: "معالجة الدفع تُهيَّأ من قِبل المشرف. لا تُخصم أموال حقيقية في البيئة الحالية.",
    verificationBadge: "طالب موثّق",
    unverifiedBadge: "غير موثّق",
    verifiedNote: "أنت مؤهل للحصول على أسعار الطلاب.",
    unverifiedNote: "ارفع إثبات التسجيل للحصول على أسعار الطلاب.",
  },

  commonDialogsB8: {
    confirmTitle: "هل أنت متأكد؟",
    confirmCta: "تأكيد",
    cancelCta: "إلغاء",
    fieldRequired: "هذا الحقل مطلوب.",
    titleRequired: "العنوان مطلوب.",
    dateRequired: "التاريخ مطلوب.",
    dateInPast: "لا يمكن أن يكون التاريخ في الماضي.",
    dateInvalid: "أدخل تاريخًا ووقتًا صحيحَين.",
    emailInvalid: "أدخل عنوان بريد إلكتروني صحيحًا.",
    minLength: "يجب ألا يقل عن {min} حروف.",
    maxLength: "يجب ألا يتجاوز {max} حرفًا.",
    saving: "جارٍ الحفظ…",
    deleting: "جارٍ الحذف…",
    loading: "جارٍ التحميل…",
    tryAgain: "حاول مرة أخرى",
    saved: "تم الحفظ.",
    deleted: "تم الحذف.",
    genericError: "حدث خطأ ما. يرجى المحاولة مرة أخرى.",
    networkError: "تعذّر الوصول إلى الخادم. تحقق من اتصالك.",
    submit: "إرسال",
    submitting: "جارٍ الإرسال…",
    loadMore: "تحميل المزيد",
    noMoreItems: "لا توجد عناصر إضافية.",
    noResults: "لم يُعثر على نتائج.",
    noResultsFor: "\u0644\u0627 \u0646\u062a\u0627\u0626\u062c \u0644\u0640 \u201c{query}\u201d.",
  },
};

// ---------------------------------------------------------------------------
// Hebrew — Modern Hebrew, NATIVE REVIEW PENDING
// ---------------------------------------------------------------------------
const he: MultilingualB8Dict = {
  reminderDialogB8: {
    addTitle: "הוספת תזכורת",
    editTitle: "עריכת תזכורת",
    titlePlaceholder: "לדוגמה: חזרה לבחינת ביולוגיה",
    descriptionLabel: "תיאור",
    descriptionPlaceholder: "הערות אופציונליות על תזכורת זו",
    typeLabel: "סוג",
    typeExam: "בחינה",
    typeHomework: "שיעורי בית / מטלה",
    typeMilestone: "אבן דרך",
    typePersonal: "אישי",
    timezoneNote: "השעה מוצגת בזמן המקומי שלכם ({zone}).",
    deliveredVia: "נשלח כהתראה בתוך האפליקציה",
    rescheduled: "התזכורת נקבעה מחדש.",
    rescheduleFailed: "לא ניתן לקבוע מחדש את התזכורת.",
    snoozeMenu: "אפשרויות דחייה",
  },

  preferencesB8: {
    sectionReminders: "תזכורות",
    sectionLanguage: "שפה ואזור",
    sectionAppearance: "מראה",
    sectionPrivacy: "פרטיות ונתונים",
    languageHint: "Talimi מוצגת בשפה זו ושולחת הודעות מערכת בה. הסיכומים שלכם שומרים על שפתם.",
    rtlNote: "ערבית ועברית עוברות לפריסה מימין לשמאל אוטומטית.",
    timezoneLabel: "אזור זמן",
    timezoneDetected: "זוהה: {zone}",
    timezoneBody: "זמני מפגשים והתראות תזכורת משתמשים באזור זמן זה. שנו אם Talimi זיהתה אזור שגוי.",
    savePreferences: "שמרו העדפות",
    preferencesSaved: "ההעדפות נשמרו.",
    preferencesFailed: "לא ניתן לשמור את ההעדפות.",
  },

  studyWorkspaceB8: {
    pageTitle: "סביבת לימוד",
    tabSummaries: "סיכומים",
    tabBooks: "ספרים",
    tabFlashcards: "כרטיסיות",
    tabQuizzes: "בחנים",
    tabGlossary: "מילון מונחים",
    contextLabel: "הקשר",
    noContext: "לא נבחר קורס",
    selectCourse: "בחרו קורס",
    allCourses: "כל הקורסים",
    clearContext: "נקה הקשר",
    deepLinkRestored: "שוחזר לכרטיסייה {tab}.",
    loading: "טוען סביבת לימוד…",
    loadFailed: "לא ניתן לטעון את סביבת הלימוד.",
  },

  summaryEditorB8: {
    floatingToolbarAria: "סרגל כלי עיצוב טקסט",
    undo: "בטל",
    redo: "בצע שוב",
    colorPickerAria: "בחרו צבע הדגשה",
    colorRed: "אדום",
    colorYellow: "צהוב",
    colorGreen: "ירוק",
    colorBlue: "כחול",
    colorPurple: "סגול",
    removeHighlight: "הסירו הדגשה",
    insertImageAria: "הוסיפו תמונה",
    insertGraphAria: "הוסיפו גרף",
    discardConfirm: "לבטל שינויים שלא נשמרו?",
    discardConfirmBody: "העריכות שלכם מאז השמירה האחרונה יאבדו. לא ניתן לבטל פעולה זו.",
    discardConfirmCta: "בטל שינויים",
    keepEditing: "המשך עריכה",
    exportPdf: "ייצוא כ-PDF",
    exportPdfGenerating: "יוצר PDF…",
    exportPdfFailed: "ייצוא PDF נכשל.",
  },

  askAiPanelB8: {
    panelTitle: "שאל את ה-AI",
    openPanel: "פתחו שאל AI",
    closePanel: "סגור שאל AI",
    panelAria: "פאנל שאל AI",
    contextBadge: "הקשר: {title}",
    noContextBadge: "לא נבחר הקשר",
    inputPlaceholder: "שאל כל שאלה על חומר הלימוד שלכם…",
    inputHint: "Enter לשליחה · Shift+Enter לשורה חדשה",
    send: "שלח",
    thinking: "חושב…",
    errorRetry: "לא ניתן לקבל תשובה. נסו שוב.",
    retry: "נסו שוב",
    clearChat: "נקה שיחה",
    clearChatConfirm: "לנקות שיחה זו? ההיסטוריה שמורה בהיסטוריית AI.",
    newQuestion: "שאלה חדשה",
    bubbleYou: "אתה",
    bubbleAi: "AI",
    copyAnswer: "העתק תשובה",
    copied: "הועתק.",
    sourceLabel: "מקור: {title}",
    subscriptionLimit: "הגעת למגבלת שאלות ה-AI החודשית.",
    upgradePlan: "שדרג מנוי",
    offlineNote: "ה-AI אינו זמין כרגע. נסו שוב כשתחזור לאינטרנט.",
  },

  profileSubscriptionB8: {
    pageTitle: "פרופיל ומנוי",
    tabProfile: "פרופיל",
    tabSubscription: "מנוי",
    tabSettings: "הגדרות",
    currentPlan: "תוכנית נוכחית",
    planFree: "חינם",
    planUsage: "נוצלו {used} מתוך {limit} העלאות החודש",
    planUnlimited: "העלאות ללא הגבלה",
    manageSubscription: "ניהול מנוי",
    upgradePrompt: "שדרגו לקבלת העלאות נוספות, שאלות AI ואחסון.",
    viewPlans: "הציגו תוכניות",
    noActivePlan: "אין תוכנית פעילה.",
    subscriptionLoadFailed: "לא ניתן לטעון פרטי מנוי.",
    billingNote: "עיבוד התשלומים מוגדר על ידי מנהל. לא מחויבים כספים אמיתיים בסביבה הנוכחית.",
    verificationBadge: "סטודנט מאומת",
    unverifiedBadge: "לא מאומת",
    verifiedNote: "אתה זכאי למחירי סטודנטים.",
    unverifiedNote: "העלה אישור לימודים לקבלת מחירי סטודנטים.",
  },

  commonDialogsB8: {
    confirmTitle: "האם אתה בטוח?",
    confirmCta: "אשר",
    cancelCta: "ביטול",
    fieldRequired: "שדה זה נדרש.",
    titleRequired: "כותרת נדרשת.",
    dateRequired: "תאריך נדרש.",
    dateInPast: "התאריך לא יכול להיות בעבר.",
    dateInvalid: "הכניסו תאריך ושעה תקינים.",
    emailInvalid: "הכניסו כתובת דוא״ל תקינה.",
    minLength: "חייב להיות לפחות {min} תווים.",
    maxLength: "חייב להיות {max} תווים או פחות.",
    saving: "שומר…",
    deleting: "מוחק…",
    loading: "טוען…",
    tryAgain: "נסו שוב",
    saved: "נשמר.",
    deleted: "נמחק.",
    genericError: "משהו השתבש. נסו שוב.",
    networkError: "לא ניתן להגיע לשרת. בדקו את החיבור שלכם.",
    submit: "שלח",
    submitting: "שולח…",
    loadMore: "טען עוד",
    noMoreItems: "אין עוד פריטים.",
    noResults: "לא נמצאו תוצאות.",
    noResultsFor:
      "\u05d0\u05d9\u05df \u05ea\u05d5\u05e6\u05d0\u05d5\u05ea \u05e2\u05d1\u05d5\u05e8 \u201c{query}\u201d.",
  },
};

export const multilingualB8Sections = { en, ar, he };
