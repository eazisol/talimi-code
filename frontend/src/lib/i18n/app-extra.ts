/**
 * Translations that sit outside a single page: accessible names used by the
 * shell, the 404 / crash pages, checkout, the student level cards, and the
 * English phrases the API or background jobs hand back.
 *
 * `known` maps an exact English phrase (as produced by the API or by the upload
 * queue) to its translation. `tx()` in `@/lib/i18n-app` looks a phrase up here
 * and falls back to the original text, so unknown server messages stay as sent.
 */
const en = {
  a11y: {
    primaryNav: "Primary",
    homeLink: "Talimi home",
    unreadBadge: "{count} unread",
    changeLanguage: "Change language",
  },
  errorPages: {
    notFoundTitle: "Page not found",
    notFoundBody: "The page you're looking for doesn't exist or has been moved.",
    goHome: "Go home",
    loadFailedTitle: "This page didn't load",
    loadFailedBody: "Something went wrong on our end. You can try refreshing or head back home.",
    tryAgain: "Try again",
  },
  checkout: {
    pageTitle: "Checkout",
    backToPricing: "Back to pricing",
    activatedTitle: "Plan activated",
    activatedBody: "The phase-one checkout was confirmed. No external payment was charged.",
    returnToDashboard: "Return to dashboard",
    chooseTitle: "Choose your plan",
    chooseBody:
      "Payment provider integration will be added later. This confirms the checkout flow only.",
    selected: "Selected",
    monthly: "monthly",
    phaseOne: "Phase-one checkout",
    noCard: "No card details required.",
    processing: "Processing…",
    confirm: "Confirm plan",
    loadFailed: "Could not load plans.",
    failed: "Checkout could not be completed.",
  },
  levels: [
    {
      name: "Rising Scholar",
      tagline: "You've started your journey",
      perks: ["Record & summarize lectures", "Basic study tools", "Community access"],
    },
    {
      name: "Trailblazer",
      tagline: "You're building real momentum",
      perks: [
        "Everything in Rising Scholar",
        "AI question generation",
        "Priority mentor booking",
        "Reference book library",
      ],
    },
    {
      name: "Advanced Student",
      tagline: "A master of your craft — now teach others",
      perks: [
        "Everything in Trailblazer",
        "Offer tutoring to other students",
        "Advanced editor & folders",
        "Verified profile badge",
      ],
    },
  ],
  known: {
    // Plans (the API sends English names, descriptions and highlights)
    Free: "Free",
    Student: "Student",
    "Service provider": "Service provider",
    "Best for exploring.": "Best for exploring.",
    "For students — $20/m once verified, otherwise $25/m.":
      "For students — $20/m once verified, otherwise $25/m.",
    "For mentors and tutors.": "For mentors and tutors.",
    "3 recordings / month": "3 recordings / month",
    "3 lectures / week": "3 lectures / week",
    "Up to 120 minutes per lecture": "Up to 120 minutes per lecture",
    "Basic AI summaries": "Basic AI summaries",
    "Community access": "Community access",
    "Unlimited lecture uploads": "Unlimited lecture uploads",
    "Advanced AI summaries": "Advanced AI summaries",
    "Flashcards & quizzes": "Flashcards & quizzes",
    "PDF export": "PDF export",
    "Course archive": "Course archive",
    "Provider profile": "Provider profile",
    "Session management": "Session management",
    "Student messaging": "Student messaging",
    "Earnings dashboard": "Earnings dashboard",
    // Subscription status
    active: "active",
    inactive: "inactive",
    pending: "pending",
    canceled: "canceled",
    // Time zone city shown on the calendar
    Jerusalem: "Jerusalem",
    // API messages that carry a stable error code
    "Invalid credentials": "Invalid credentials",
    "Account suspended": "Account suspended",
    "Account deactivated": "Account deactivated",
    "This account has been deactivated.": "This account has been deactivated.",
    "Payments are currently unavailable": "Payments are currently unavailable",
    "Upload limit exceeded": "Upload limit exceeded",
    "Unauthenticated.": "Unauthenticated.",
    "Download failed": "Download failed",
    "Google sign-in is not available yet. Please use email and password, or try again later.":
      "Google sign-in is not available yet. Please use email and password, or try again later.",
    "Unable to reach Talimi. Check your connection and try again.":
      "Unable to reach Talimi. Check your connection and try again.",
    "You do not have permission to perform this action.":
      "You do not have permission to perform this action.",
    "Something went wrong on the server. Please try again.":
      "Something went wrong on the server. Please try again.",
    "Talimi's API returned an unexpected response. Please try again.":
      "Talimi's API returned an unexpected response. Please try again.",
    // Upload queue and processing progress
    "Your summary is ready.": "Your summary is ready.",
    "Processing failed.": "Processing failed.",
    "Talimi could not process this file.": "Talimi could not process this file.",
    "We lost track of this lecture. Check your summaries.":
      "We lost track of this lecture. Check your summaries.",
    "Saved on this device. Talimi will upload it when you're back online.":
      "Saved on this device. Talimi will upload it when you're back online.",
    "Uploading your reference book…": "Uploading your reference book…",
    "Uploading your lecture…": "Uploading your lecture…",
    "Your lecture is queued.": "Your lecture is queued.",
    "Upload cancelled.": "Upload cancelled.",
    "Upload failed. Please try again.": "Upload failed. Please try again.",
    "Upload failed, and Talimi could not save this recording offline.":
      "Upload failed, and Talimi could not save this recording offline.",
    "The reference book could not be uploaded. Please try again.":
      "The reference book could not be uploaded. Please try again.",
    "Could not save the recording offline.": "Could not save the recording offline.",
    "Offline recording storage is not available in this browser.":
      "Offline recording storage is not available in this browser.",
    "Still working — checking again in a moment…": "Still working — checking again in a moment…",
    "File uploaded, waiting in queue": "File uploaded, waiting in queue",
    "In queue for processing": "In queue for processing",
    "Transcribing audio...": "Transcribing audio...",
    "Generating summary...": "Generating summary...",
    Ready: "Ready",
    "AI provider is busy. Retrying shortly.": "AI provider is busy. Retrying shortly.",
    "Could not extract audio from this video.": "Could not extract audio from this video.",
    "The video has no audio track.": "The video has no audio track.",
    // Google pop-up flow
    "The Google window was closed before finishing.":
      "The Google window was closed before finishing.",
    "Popup blocked. Allow popups for Talimi and try again.":
      "Popup blocked. Allow popups for Talimi and try again.",
    "Google sign-in did not complete.": "Google sign-in did not complete.",
    // Notifications store
    "Could not load notifications.": "Could not load notifications.",
    "Could not mark notifications read.": "Could not mark notifications read.",
    "You cannot start a conversation with this user.":
      "You cannot start a conversation with this user.",
  } as Record<string, string>,
  patterns: {
    rateLimited: "The question generator is cooling down. Try again in {seconds} seconds.",
    downloadRateLimited: "Too many requests. Try again in {seconds} seconds.",
    failedPrefix: "Failed: ",
    bookFailedPrefix: "Reference book upload failed: ",
  },
};

export type Sections = typeof en;

const ar: Sections = {
  a11y: {
    primaryNav: "التنقل الرئيسي",
    homeLink: "الصفحة الرئيسية لـ Talimi",
    unreadBadge: "{count} غير مقروءة",
    changeLanguage: "تغيير اللغة",
  },
  errorPages: {
    notFoundTitle: "الصفحة غير موجودة",
    notFoundBody: "الصفحة التي تبحث عنها غير موجودة أو تم نقلها.",
    goHome: "العودة إلى الرئيسية",
    loadFailedTitle: "تعذّر تحميل هذه الصفحة",
    loadFailedBody: "حدث خطأ من جانبنا. يمكنك تحديث الصفحة أو العودة إلى الرئيسية.",
    tryAgain: "حاول مرة أخرى",
  },
  checkout: {
    pageTitle: "الدفع",
    backToPricing: "العودة إلى الأسعار",
    activatedTitle: "تم تفعيل الخطة",
    activatedBody: "تم تأكيد عملية الدفع في المرحلة الأولى. لم يتم تحصيل أي مبلغ خارجي.",
    returnToDashboard: "العودة إلى لوحة التحكم",
    chooseTitle: "اختر خطتك",
    chooseBody: "سيتم إضافة الربط مع مزوّد الدفع لاحقًا. هذه الصفحة تؤكد مسار الدفع فقط.",
    selected: "محدّدة",
    monthly: "شهريًا",
    phaseOne: "الدفع في المرحلة الأولى",
    noCard: "لا حاجة لإدخال بيانات البطاقة.",
    processing: "جارٍ المعالجة…",
    confirm: "تأكيد الخطة",
    loadFailed: "تعذّر تحميل الخطط.",
    failed: "تعذّر إتمام عملية الدفع.",
  },
  levels: [
    {
      name: "باحث صاعد",
      tagline: "لقد بدأت رحلتك",
      perks: ["تسجيل المحاضرات وتلخيصها", "أدوات دراسة أساسية", "الوصول إلى المجتمع"],
    },
    {
      name: "رائد",
      tagline: "تبني زخمًا حقيقيًا",
      perks: [
        "كل ما في مستوى باحث صاعد",
        "توليد الأسئلة بالذكاء الاصطناعي",
        "أولوية في حجز الموجّهين",
        "مكتبة الكتب المرجعية",
      ],
    },
    {
      name: "طالب متقدّم",
      tagline: "أتقنت مجالك — حان وقت تعليم الآخرين",
      perks: [
        "كل ما في مستوى رائد",
        "تقديم دروس خصوصية لطلاب آخرين",
        "محرر متقدّم ومجلدات",
        "شارة الملف الشخصي الموثّق",
      ],
    },
  ],
  known: {
    Free: "مجاني",
    Student: "طالب",
    "Service provider": "مقدّم خدمة",
    "Best for exploring.": "الأنسب للاستكشاف.",
    "For students — $20/m once verified, otherwise $25/m.":
      "للطلاب — 20$ شهريًا بعد التوثيق، وإلا 25$ شهريًا.",
    "For mentors and tutors.": "للموجّهين والمدرّسين.",
    "3 recordings / month": "3 تسجيلات شهريًا",
    "3 lectures / week": "3 محاضرات أسبوعيًا",
    "Up to 120 minutes per lecture": "حتى 120 دقيقة لكل محاضرة",
    "Basic AI summaries": "ملخصات أساسية بالذكاء الاصطناعي",
    "Community access": "الوصول إلى المجتمع",
    "Unlimited lecture uploads": "رفع محاضرات غير محدود",
    "Advanced AI summaries": "ملخصات متقدمة بالذكاء الاصطناعي",
    "Flashcards & quizzes": "بطاقات تعليمية واختبارات",
    "PDF export": "التصدير بصيغة PDF",
    "Course archive": "أرشيف المساقات",
    "Provider profile": "ملف مقدّم الخدمة",
    "Session management": "إدارة الجلسات",
    "Student messaging": "مراسلة الطلاب",
    "Earnings dashboard": "لوحة الأرباح",
    active: "نشط",
    inactive: "غير نشط",
    pending: "قيد الانتظار",
    canceled: "ملغى",
    Jerusalem: "القدس",
    "Invalid credentials": "بيانات الدخول غير صحيحة",
    "Account suspended": "الحساب موقوف",
    "Account deactivated": "الحساب معطّل",
    "This account has been deactivated.": "تم تعطيل هذا الحساب.",
    "Payments are currently unavailable": "المدفوعات غير متاحة حاليًا",
    "Upload limit exceeded": "تم تجاوز حد الرفع",
    "Unauthenticated.": "انتهت الجلسة. يرجى تسجيل الدخول.",
    "Unable to reach Talimi. Check your connection and try again.":
      "تعذّر الاتصال بـ Talimi. تحقق من اتصالك وحاول مرة أخرى.",
    "You do not have permission to perform this action.": "ليس لديك صلاحية لتنفيذ هذا الإجراء.",
    "Something went wrong on the server. Please try again.":
      "حدث خطأ في الخادم. يرجى المحاولة مرة أخرى.",
    "Talimi's API returned an unexpected response. Please try again.":
      "أعادت واجهة Talimi استجابة غير متوقعة. يرجى المحاولة مرة أخرى.",
    "Your summary is ready.": "ملخصك جاهز.",
    "Processing failed.": "فشلت المعالجة.",
    "Talimi could not process this file.": "تعذّر على Talimi معالجة هذا الملف.",
    "We lost track of this lecture. Check your summaries.":
      "فقدنا تتبّع هذه المحاضرة. تحقق من ملخصاتك.",
    "Saved on this device. Talimi will upload it when you're back online.":
      "تم الحفظ على هذا الجهاز. سيرفعه Talimi عند عودة الاتصال بالإنترنت.",
    "Uploading your reference book…": "جارٍ رفع كتابك المرجعي…",
    "Uploading your lecture…": "جارٍ رفع محاضرتك…",
    "Your lecture is queued.": "محاضرتك في قائمة الانتظار.",
    "Upload cancelled.": "تم إلغاء الرفع.",
    "Upload failed. Please try again.": "فشل الرفع. يرجى المحاولة مرة أخرى.",
    "Upload failed, and Talimi could not save this recording offline.":
      "فشل الرفع، وتعذّر على Talimi حفظ هذا التسجيل دون اتصال.",
    "The reference book could not be uploaded. Please try again.":
      "تعذّر رفع الكتاب المرجعي. يرجى المحاولة مرة أخرى.",
    "Could not save the recording offline.": "تعذّر حفظ التسجيل دون اتصال.",
    "Offline recording storage is not available in this browser.":
      "التخزين دون اتصال للتسجيلات غير متاح في هذا المتصفح.",
    "Still working — checking again in a moment…": "لا نزال نعمل — سنتحقق مرة أخرى بعد قليل…",
    "File uploaded, waiting in queue": "تم رفع الملف وهو في قائمة الانتظار",
    "In queue for processing": "في قائمة انتظار المعالجة",
    "Transcribing audio...": "جارٍ تفريغ الصوت...",
    "Generating summary...": "جارٍ إنشاء الملخص...",
    Ready: "جاهز",
    "AI provider is busy. Retrying shortly.":
      "مزوّد الذكاء الاصطناعي مشغول. ستتم إعادة المحاولة قريبًا.",
    "Could not extract audio from this video.": "تعذّر استخراج الصوت من هذا الفيديو.",
    "The video has no audio track.": "لا يحتوي الفيديو على مسار صوتي.",
    "The Google window was closed before finishing.": "أُغلقت نافذة Google قبل اكتمال العملية.",
    "Popup blocked. Allow popups for Talimi and try again.":
      "تم حظر النافذة المنبثقة. اسمح بالنوافذ المنبثقة لموقع Talimi وحاول مرة أخرى.",
    "Google sign-in did not complete.": "لم يكتمل تسجيل الدخول عبر Google.",
    "Download failed": "فشل التنزيل",
    "Google sign-in is not available yet. Please use email and password, or try again later.":
      "تسجيل الدخول عبر Google غير متاح بعد. يرجى استخدام البريد الإلكتروني وكلمة المرور، أو المحاولة لاحقًا.",
    "Could not load notifications.": "تعذّر تحميل الإشعارات.",
    "Could not mark notifications read.": "تعذّر تعليم الإشعارات كمقروءة.",
    "You cannot start a conversation with this user.": "لا يمكنك بدء محادثة مع هذا المستخدم.",
  },
  patterns: {
    rateLimited: "مولّد الأسئلة يحتاج إلى استراحة. حاول مرة أخرى بعد {seconds} ثانية.",
    downloadRateLimited: "طلبات كثيرة جدًا. حاول مجددًا بعد {seconds} ثانية.",
    failedPrefix: "فشل: ",
    bookFailedPrefix: "فشل رفع الكتاب المرجعي: ",
  },
};

const he: Sections = {
  a11y: {
    primaryNav: "ניווט ראשי",
    homeLink: "דף הבית של Talimi",
    unreadBadge: "{count} שלא נקראו",
    changeLanguage: "החלפת שפה",
  },
  errorPages: {
    notFoundTitle: "הדף לא נמצא",
    notFoundBody: "הדף שחיפשתם לא קיים או הועבר.",
    goHome: "חזרה לדף הבית",
    loadFailedTitle: "הדף לא נטען",
    loadFailedBody: "משהו השתבש בצד שלנו. אפשר לרענן את הדף או לחזור לדף הבית.",
    tryAgain: "נסו שוב",
  },
  checkout: {
    pageTitle: "תשלום",
    backToPricing: "חזרה למחירים",
    activatedTitle: "המנוי הופעל",
    activatedBody: "התשלום בשלב הראשון אושר. לא בוצע חיוב חיצוני.",
    returnToDashboard: "חזרה ללוח הבקרה",
    chooseTitle: "בחרו את המנוי שלכם",
    chooseBody: "החיבור לספק התשלומים יתווסף בהמשך. עמוד זה מאשר את תהליך התשלום בלבד.",
    selected: "נבחר",
    monthly: "חודשי",
    phaseOne: "תשלום בשלב הראשון",
    noCard: "אין צורך בפרטי כרטיס.",
    processing: "מעבד…",
    confirm: "אישור המנוי",
    loadFailed: "לא ניתן לטעון את המנויים.",
    failed: "לא ניתן להשלים את התשלום.",
  },
  levels: [
    {
      name: "חוקר מתחיל",
      tagline: "התחלתם את המסע",
      perks: ["הקלטה וסיכום של הרצאות", "כלי לימוד בסיסיים", "גישה לקהילה"],
    },
    {
      name: "חלוץ",
      tagline: "אתם בונים תנופה אמיתית",
      perks: [
        "כל מה שיש ברמת חוקר מתחיל",
        "יצירת שאלות באמצעות בינה מלאכותית",
        "עדיפות בהזמנת מנחים",
        "ספריית ספרי עיון",
      ],
    },
    {
      name: "סטודנט מתקדם",
      tagline: "שולטים בתחום — הגיע הזמן ללמד אחרים",
      perks: [
        "כל מה שיש ברמת חלוץ",
        "מתן שיעורים פרטיים לסטודנטים אחרים",
        "עורך מתקדם ותיקיות",
        "תג פרופיל מאומת",
      ],
    },
  ],
  known: {
    Free: "חינם",
    Student: "סטודנט",
    "Service provider": "נותן שירות",
    "Best for exploring.": "מתאים להתנסות ראשונית.",
    "For students — $20/m once verified, otherwise $25/m.":
      "לסטודנטים — ‎$20 לחודש לאחר אימות, אחרת ‎$25 לחודש.",
    "For mentors and tutors.": "למנחים ולמורים פרטיים.",
    "3 recordings / month": "3 הקלטות בחודש",
    "3 lectures / week": "3 הרצאות בשבוע",
    "Up to 120 minutes per lecture": "עד 120 דקות להרצאה",
    "Basic AI summaries": "סיכומי בינה מלאכותית בסיסיים",
    "Community access": "גישה לקהילה",
    "Unlimited lecture uploads": "העלאת הרצאות ללא הגבלה",
    "Advanced AI summaries": "סיכומי בינה מלאכותית מתקדמים",
    "Flashcards & quizzes": "כרטיסיות ומבחנים",
    "PDF export": "ייצוא ל-PDF",
    "Course archive": "ארכיון קורסים",
    "Provider profile": "פרופיל נותן שירות",
    "Session management": "ניהול מפגשים",
    "Student messaging": "הודעות לסטודנטים",
    "Earnings dashboard": "לוח הכנסות",
    active: "פעיל",
    inactive: "לא פעיל",
    pending: "ממתין",
    canceled: "בוטל",
    Jerusalem: "ירושלים",
    "Invalid credentials": "פרטי ההתחברות שגויים",
    "Account suspended": "החשבון מושעה",
    "Account deactivated": "החשבון הושבת",
    "This account has been deactivated.": "החשבון הזה הושבת.",
    "Payments are currently unavailable": "התשלומים אינם זמינים כרגע",
    "Upload limit exceeded": "חרגתם ממגבלת ההעלאה",
    "Unauthenticated.": "ההתחברות פגה. יש להתחבר מחדש.",
    "Unable to reach Talimi. Check your connection and try again.":
      "לא ניתן להתחבר ל-Talimi. בדקו את החיבור ונסו שוב.",
    "You do not have permission to perform this action.": "אין לכם הרשאה לבצע פעולה זו.",
    "Something went wrong on the server. Please try again.": "אירעה שגיאה בשרת. נסו שוב.",
    "Talimi's API returned an unexpected response. Please try again.":
      "ה-API של Talimi החזיר תשובה לא צפויה. נסו שוב.",
    "Your summary is ready.": "הסיכום שלכם מוכן.",
    "Processing failed.": "העיבוד נכשל.",
    "Talimi could not process this file.": "Talimi לא הצליח לעבד את הקובץ הזה.",
    "We lost track of this lecture. Check your summaries.":
      "איבדנו את המעקב אחר ההרצאה הזו. בדקו בסיכומים שלכם.",
    "Saved on this device. Talimi will upload it when you're back online.":
      "נשמר במכשיר הזה. Talimi יעלה אותו כשתחזרו להיות מחוברים.",
    "Uploading your reference book…": "מעלה את ספר העיון שלכם…",
    "Uploading your lecture…": "מעלה את ההרצאה שלכם…",
    "Your lecture is queued.": "ההרצאה שלכם בתור.",
    "Upload cancelled.": "ההעלאה בוטלה.",
    "Upload failed. Please try again.": "ההעלאה נכשלה. נסו שוב.",
    "Upload failed, and Talimi could not save this recording offline.":
      "ההעלאה נכשלה, ו-Talimi לא הצליח לשמור את ההקלטה במצב לא מקוון.",
    "The reference book could not be uploaded. Please try again.":
      "לא ניתן היה להעלות את ספר העיון. נסו שוב.",
    "Could not save the recording offline.": "לא ניתן לשמור את ההקלטה במצב לא מקוון.",
    "Offline recording storage is not available in this browser.":
      "אחסון הקלטות לא מקוון אינו זמין בדפדפן הזה.",
    "Still working — checking again in a moment…": "עדיין עובדים — נבדוק שוב בעוד רגע…",
    "File uploaded, waiting in queue": "הקובץ הועלה וממתין בתור",
    "In queue for processing": "בתור לעיבוד",
    "Transcribing audio...": "מתמלל את השמע...",
    "Generating summary...": "יוצר סיכום...",
    Ready: "מוכן",
    "AI provider is busy. Retrying shortly.": "ספק הבינה המלאכותית עמוס. ננסה שוב בקרוב.",
    "Could not extract audio from this video.": "לא ניתן לחלץ שמע מהסרטון הזה.",
    "The video has no audio track.": "אין בסרטון רצועת שמע.",
    "The Google window was closed before finishing.": "חלון Google נסגר לפני שהתהליך הסתיים.",
    "Popup blocked. Allow popups for Talimi and try again.":
      "החלון הקופץ נחסם. אפשרו חלונות קופצים עבור Talimi ונסו שוב.",
    "Google sign-in did not complete.": "ההתחברות באמצעות Google לא הושלמה.",
    "Download failed": "ההורדה נכשלה",
    "Google sign-in is not available yet. Please use email and password, or try again later.":
      "ההתחברות באמצעות Google עדיין אינה זמינה. אנא השתמשו באימייל ובסיסמה, או נסו שוב מאוחר יותר.",
    "Could not load notifications.": "לא ניתן לטעון את ההתראות.",
    "Could not mark notifications read.": "לא ניתן לסמן את ההתראות כנקראו.",
    "You cannot start a conversation with this user.": "לא ניתן להתחיל שיחה עם המשתמש הזה.",
  },
  patterns: {
    rateLimited: "מחולל השאלות לוקח הפסקה. נסו שוב בעוד {seconds} שניות.",
    downloadRateLimited: "יותר מדי בקשות. נסו שוב בעוד {seconds} שניות.",
    failedPrefix: "נכשל: ",
    bookFailedPrefix: "העלאת ספר העיון נכשלה: ",
  },
};

export const appExtraSections = { en, ar, he };
