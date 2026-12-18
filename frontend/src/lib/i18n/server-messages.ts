import type { Lang } from "@/lib/i18n";

/**
 * Stable English messages the API sends (denials, validation of a flow, upload problems, Google/Drive
 * errors, booking conflicts). `tx()` looks a message up here so Arabic and Hebrew users never see
 * a raw English error. Order: [English as sent by the API, Arabic, Hebrew].
 */
const phrases: Array<[string, string, string]> = [
  // role guards
  ["Admin access required.", "الدخول متاح للمشرفين فقط.", "הגישה מותרת למנהלים בלבד."],
  [
    "This feature is available to student accounts only.",
    "هذه الميزة متاحة لحسابات الطلاب فقط.",
    "תכונה זו זמינה לחשבונות סטודנטים בלבד.",
  ],
  [
    "This feature is available to service provider accounts only.",
    "هذه الميزة متاحة لحسابات مقدّمي الخدمة فقط.",
    "תכונה זו זמינה לחשבונות נותני שירות בלבד.",
  ],
  [
    "This action is not available while impersonating a user.",
    "هذا الإجراء غير متاح أثناء انتحال هوية مستخدم.",
    "פעולה זו אינה זמינה בזמן התחזות למשתמש.",
  ],
  // booking and sessions
  [
    "This provider is not accepting bookings right now.",
    "هذا المقدّم لا يقبل الحجوزات حاليًا.",
    "נותן השירות אינו מקבל הזמנות כרגע.",
  ],
  ["You cannot book yourself.", "لا يمكنك حجز جلسة مع نفسك.", "לא ניתן להזמין מפגש עם עצמכם."],
  ["That slot is in the past.", "هذا الموعد في الماضي.", "המועד הזה כבר עבר."],
  [
    "That time overlaps an existing booking for this mentor.",
    "هذا الوقت يتداخل مع حجز قائم لهذا المقدّم.",
    "הזמן הזה חופף להזמנה קיימת אצל נותן השירות.",
  ],
  ["That slot is no longer available.", "هذا الموعد لم يعد متاحًا.", "המועד הזה כבר אינו זמין."],
  [
    "This session has not started yet. You can mark it complete once it begins.",
    "لم تبدأ هذه الجلسة بعد. يمكنك تحديدها كمكتملة بعد أن تبدأ.",
    "המפגש טרם התחיל. אפשר לסמן אותו כהושלם לאחר שיתחיל.",
  ],
  [
    "A meeting link can be shared for an accepted upcoming session only.",
    "يمكن مشاركة رابط الاجتماع لجلسة قادمة مقبولة فقط.",
    "ניתן לשתף קישור לפגישה רק עבור מפגש קרוב שאושר.",
  ],
  ["Add a meeting link first.", "أضف رابط الاجتماع أولًا.", "הוסיפו קישור לפגישה תחילה."],
  [
    "Your certificate must be approved before your profile can be listed.",
    "يجب الموافقة على شهادتك قبل إدراج ملفك.",
    "יש לאשר את התעודה שלכם לפני שהפרופיל יוצג ברשימה.",
  ],
  // recordings and uploads
  ["Invalid audio file", "ملف صوتي غير صالح", "קובץ שמע לא תקין"],
  [
    "This lecture was just restarted. Give it a moment.",
    "أُعيد تشغيل هذه المحاضرة للتو. امنحها لحظة.",
    "ההרצאה הופעלה מחדש זה עתה. תנו לה רגע.",
  ],
  ["Could not assemble the upload.", "تعذّر تجميع الملف المرفوع.", "לא ניתן היה להרכיב את ההעלאה."],
  [
    "A part of this upload could not be read.",
    "تعذّرت قراءة جزء من هذا الرفع.",
    "לא ניתן היה לקרוא חלק מההעלאה.",
  ],
  [
    "Chunk index is outside this upload.",
    "رقم الجزء خارج نطاق هذا الرفع.",
    "מספר החלק חורג מהעלאה זו.",
  ],
  [
    "This part is not the expected size. Please re-send it.",
    "حجم هذا الجزء غير المتوقع. يرجى إعادة إرساله.",
    "גודל החלק אינו כמצופה. נא לשלוח אותו שוב.",
  ],
  [
    "Could not read the uploaded chunk.",
    "تعذّرت قراءة الجزء المرفوع.",
    "לא ניתן היה לקרוא את החלק שהועלה.",
  ],
  [
    "Some parts of this upload never arrived.",
    "لم تصل بعض أجزاء هذا الرفع.",
    "חלק מהחלקים של ההעלאה לא הגיעו.",
  ],
  [
    "This upload is already being finalized.",
    "يجري إنهاء هذا الرفع بالفعل.",
    "ההעלאה כבר בתהליך סיום.",
  ],
  [
    "The assembled upload does not match the size it was opened with. Please upload it again.",
    "حجم الملف المُجمَّع لا يطابق الحجم المعلن عند البدء. يرجى رفعه مرة أخرى.",
    "גודל הקובץ שהורכב אינו תואם לגודל שהוצהר בתחילה. נא להעלות שוב.",
  ],
  ["Upload discarded", "تم تجاهل الرفع", "ההעלאה בוטלה"],
  ["Recording removed", "تمت إزالة التسجيل", "ההקלטה הוסרה"],
  ["Processing restarted", "أُعيد بدء المعالجة", "העיבוד התחיל מחדש"],
  [
    "Lecture uploaded and queued for processing",
    "تم رفع المحاضرة وإضافتها إلى قائمة المعالجة",
    "ההרצאה הועלתה והועברה לתור העיבוד",
  ],
  // Google
  [
    "This Google sign-in has expired. Please start again.",
    "انتهت صلاحية تسجيل الدخول عبر Google. يرجى البدء من جديد.",
    "ההתחברות דרך Google פגה. נא להתחיל מחדש.",
  ],
  [
    "An account with this email already exists. Please log in with Google instead.",
    "يوجد حساب بهذا البريد الإلكتروني. يرجى تسجيل الدخول عبر Google.",
    "כבר קיים חשבון עם כתובת הדוא״ל הזו. נא להתחבר דרך Google.",
  ],
  ["Invalid or expired code", "الرمز غير صالح أو منتهي الصلاحية", "הקוד אינו תקף או שפג תוקפו"],
  [
    "This Google link belongs to a different account. Please start again while signed in.",
    "رابط Google هذا يخص حسابًا آخر. يرجى البدء من جديد أثناء تسجيل الدخول.",
    "קישור Google זה שייך לחשבון אחר. נא להתחיל מחדש כשאתם מחוברים.",
  ],
  ["Google account linked", "تم ربط حساب Google", "חשבון Google חובר"],
  ["Google Calendar disconnected", "تم فصل Google Calendar", "Google Calendar נותק"],
  ["Google Drive disconnected", "تم فصل Google Drive", "Google Drive נותק"],
  ["Google Drive is not connected", "Google Drive غير متصل", "Google Drive אינו מחובר"],
  [
    "Calendar sync failed unexpectedly. Please try again.",
    "فشلت مزامنة التقويم بشكل غير متوقع. يرجى المحاولة مرة أخرى.",
    "סנכרון היומן נכשל באופן בלתי צפוי. נא לנסות שוב.",
  ],
  [
    "Google Drive import is not enabled yet. An administrator can turn it on later.",
    "استيراد Google Drive غير مفعّل بعد. يمكن للمشرف تفعيله لاحقًا.",
    "ייבוא מ-Google Drive עדיין אינו מופעל. מנהל יוכל להפעיל אותו בהמשך.",
  ],
  [
    "That Drive file type cannot be imported. Only lecture audio/video files are allowed.",
    "لا يمكن استيراد هذا النوع من ملفات Drive. مسموح فقط بملفات صوت/فيديو المحاضرات.",
    "לא ניתן לייבא סוג קובץ זה מ-Drive. מותרים רק קובצי שמע/וידאו של הרצאות.",
  ],
  [
    "That Drive file is larger than the import size limit.",
    "ملف Drive هذا أكبر من الحد المسموح للاستيراد.",
    "קובץ Drive זה גדול ממגבלת הגודל לייבוא.",
  ],
  // account and content
  ["Registration successful", "تم التسجيل بنجاح", "ההרשמה הושלמה"],
  ["Login successful", "تم تسجيل الدخول بنجاح", "ההתחברות הצליחה"],
  ["Logged out successfully", "تم تسجيل الخروج بنجاح", "ההתנתקות הצליחה"],
  ["Reset link sent", "تم إرسال رابط إعادة التعيين", "קישור האיפוס נשלח"],
  ["Password reset successful", "تمت إعادة تعيين كلمة المرور بنجاح", "איפוס הסיסמה הצליח"],
  ["Password reset failed", "فشلت إعادة تعيين كلمة المرور", "איפוס הסיסמה נכשל"],
  ["Profile updated", "تم تحديث الملف الشخصي", "הפרופיל עודכן"],
  ["Password updated", "تم تحديث كلمة المرور", "הסיסמה עודכנה"],
  ["Account deleted", "تم حذف الحساب", "החשבון נמחק"],
  ["Onboarding completed", "اكتمل الإعداد", "ההגדרה הושלמה"],
  ["Discussion posted", "تم نشر النقاش", "הדיון פורסם"],
  ["Discussion updated", "تم تحديث النقاش", "הדיון עודכן"],
  ["Discussion deleted", "تم حذف النقاش", "הדיון נמחק"],
  ["Reply posted", "تم نشر الرد", "התגובה פורסמה"],
  ["Reply deleted", "تم حذف الرد", "התגובה נמחקה"],
  ["Report submitted", "تم إرسال البلاغ", "הדיווח נשלח"],
  ["Course created", "تم إنشاء المساق", "הקורס נוצר"],
  ["Course updated", "تم تحديث المساق", "הקורס עודכן"],
  ["Course deleted", "تم حذف المساق", "הקורס נמחק"],
  ["Book created", "تمت إضافة الكتاب", "הספר נוסף"],
  ["Book updated", "تم تحديث الكتاب", "הספר עודכן"],
  ["Book deleted", "تم حذف الكتاب", "הספר נמחק"],
  ["File not found", "الملف غير موجود", "הקובץ לא נמצא"],
  ["Deck created", "تم إنشاء المجموعة", "החבילה נוצרה"],
  ["Deck updated", "تم تحديث المجموعة", "החבילה עודכנה"],
  ["Deck deleted", "تم حذف المجموعة", "החבילה נמחקה"],
  ["Folder created", "تم إنشاء المجلد", "התיקייה נוצרה"],
  ["Folder updated", "تم تحديث المجلد", "התיקייה עודכנה"],
  ["Folder deleted", "تم حذف المجلد", "התיקייה נמחקה"],
  ["Item deleted", "تم حذف العنصر", "הפריט נמחק"],
  ["Event added", "تمت إضافة الحدث", "האירוע נוסף"],
  ["Event updated", "تم تحديث الحدث", "האירוע עודכן"],
  ["Event removed", "تمت إزالة الحدث", "האירוע הוסר"],
  ["Quiz created", "تم إنشاء الاختبار", "החידון נוצר"],
  ["Quiz completed", "اكتمل الاختبار", "החידון הושלם"],
  [
    "Removed from AI history",
    "تمت الإزالة من سجل الذكاء الاصطناعي",
    "הוסר מהיסטוריית הבינה המלאכותית",
  ],
  ["Conversation deleted", "تم حذف المحادثة", "השיחה נמחקה"],
  ["Order already processed", "تمت معالجة الطلب بالفعل", "ההזמנה כבר עובדה"],
  ["Payment confirmed", "تم تأكيد الدفع", "התשלום אושר"],
  ["Payment confirmation failed", "فشل تأكيد الدفع", "אישור התשלום נכשל"],
  ["Checkout session created", "تم إنشاء جلسة الدفع", "מפגש התשלום נוצר"],
  ["User not found", "المستخدم غير موجود", "המשתמש לא נמצא"],
  // Batch 8 additions — CM-B8-07 — validation and planner server messages
  ["Reminder created", "تم إنشاء التذكير", "התזכורת נוצרה"],
  ["Reminder updated", "تم تحديث التذكير", "התזכורת עודכנה"],
  ["Reminder deleted", "تم حذف التذكير", "התזכורת נמחקה"],
  ["Reminder snoozed", "تم تأجيل التذكير", "התזכורת נדחתה"],
  ["Assignment created", "تم إنشاء الواجب", "המטלה נוצרה"],
  ["Assignment updated", "تم تحديث الواجب", "המטלה עודכנה"],
  ["Assignment deleted", "تم حذف الواجب", "המטלה נמחקה"],
  ["Goal created", "تم إنشاء الهدف", "היעד נוצר"],
  ["Goal updated", "تم تحديث الهدف", "היעד עודכן"],
  ["Goal deleted", "تم حذف الهدف", "היעד נמחק"],
  ["Preferences updated", "تم تحديث التفضيلات", "ההעדפות עודכנו"],
  ["The title is required.", "العنوان مطلوب.", "הכותרת נדרשת."],
  [
    "The remind at field must be a valid date.",
    "يجب أن يكون حقل 'التذكير في' تاريخًا صحيحًا.",
    "שדה 'להזכיר ב' חייב להיות תאריך תקין.",
  ],
  [
    "The remind at must be a date after now.",
    "يجب أن يكون وقت التذكير بعد الآن.",
    "זמן התזכורת חייב להיות אחרי עכשיו.",
  ],
  ["Subscription plan not found", "خطة الاشتراك غير موجودة", "תוכנית המנוי לא נמצאה"],
  [
    "You have already subscribed to this plan.",
    "أنت مشترك بالفعل في هذه الخطة.",
    "כבר נרשמת לתוכנית זו.",
  ],
  ["Conversation not found", "المحادثة غير موجودة", "השיחה לא נמצאה"],
  ["Message too long", "الرسالة طويلة جدًا", "ההודעה ארוכה מדי"],
  ["Rate limit exceeded", "تم تجاوز حد المعدل", "חריגה ממגבלת הקצב"],
];

export function mergeServerMessages(dictionaries: Record<Lang, { known: Record<string, string> }>) {
  for (const [english, arabic, hebrew] of phrases) {
    dictionaries.en.known[english] ??= english;
    dictionaries.ar.known[english] ??= arabic;
    dictionaries.he.known[english] ??= hebrew;
  }
}
