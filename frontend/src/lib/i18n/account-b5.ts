/**
 * Batch 5 (E) strings: throttle messages on the credential forms, the student verification card,
 * avatar validation and a few server phrases. Arabic (MSA) and Hebrew still need a native review.
 */
import type { Lang } from "@/lib/i18n";

const en = {
  tooManyAttempts: "Too many attempts. Please wait {seconds} seconds and try again.",
  avatar: {
    badType: "Choose a PNG, JPG or WebP image.",
    tooLarge: "The image is larger than 2MB.",
    hint: "PNG, JPG or WebP, up to 2MB.",
    photoAlt: "Profile photo",
  },
  verification: {
    title: "Student verification",
    body: "Upload proof of enrollment (PDF or image, up to 10MB) to get student pricing.",
    statusLabel: "Status",
    none: "Not submitted",
    pending: "Pending review",
    approved: "Verified student",
    rejected: "Rejected",
    reason: "Reason: {reason}",
    choose: "Choose file",
    upload: "Submit proof",
    resubmit: "Submit new proof",
    uploading: "Uploading…",
    submitted: "Proof submitted. We will review it soon.",
    badType: "Upload a PDF, JPG, PNG or WebP file.",
    tooLarge: "The file is larger than 10MB.",
    failed: "Could not submit your proof. Please try again.",
    loadFailed: "Could not load your verification status.",
    alreadyVerified: "Your student status is already verified.",
  },
};

const ar: typeof en = {
  tooManyAttempts: "محاولات كثيرة جدًا. يرجى الانتظار {seconds} ثانية ثم المحاولة مرة أخرى.",
  avatar: {
    badType: "اختر صورة بصيغة PNG أو JPG أو WebP.",
    tooLarge: "حجم الصورة أكبر من 2 ميغابايت.",
    hint: "PNG أو JPG أو WebP، بحد أقصى 2 ميغابايت.",
    photoAlt: "صورة الملف الشخصي",
  },
  verification: {
    title: "التحقق من صفة الطالب",
    body: "ارفع إثبات التسجيل الجامعي (PDF أو صورة، حتى 10 ميغابايت) للحصول على أسعار الطلاب.",
    statusLabel: "الحالة",
    none: "لم يتم الإرسال",
    pending: "قيد المراجعة",
    approved: "طالب موثّق",
    rejected: "مرفوض",
    reason: "السبب: {reason}",
    choose: "اختيار ملف",
    upload: "إرسال الإثبات",
    resubmit: "إرسال إثبات جديد",
    uploading: "جارٍ الرفع…",
    submitted: "تم إرسال الإثبات. سنراجعه قريبًا.",
    badType: "ارفع ملف PDF أو JPG أو PNG أو WebP.",
    tooLarge: "حجم الملف أكبر من 10 ميغابايت.",
    failed: "تعذّر إرسال الإثبات. يرجى المحاولة مرة أخرى.",
    loadFailed: "تعذّر تحميل حالة التحقق.",
    alreadyVerified: "تم التحقق من صفتك كطالب بالفعل.",
  },
};

const he: typeof en = {
  tooManyAttempts: "יותר מדי ניסיונות. המתינו {seconds} שניות ונסו שוב.",
  avatar: {
    badType: "בחרו תמונה בפורמט PNG, JPG או WebP.",
    tooLarge: "התמונה גדולה מ-2MB.",
    hint: "PNG, JPG או WebP, עד 2MB.",
    photoAlt: "תמונת פרופיל",
  },
  verification: {
    title: "אימות סטודנט",
    body: "העלו אישור לימודים (PDF או תמונה, עד 10MB) כדי לקבל מחירי סטודנטים.",
    statusLabel: "סטטוס",
    none: "לא נשלח",
    pending: "ממתין לבדיקה",
    approved: "סטודנט מאומת",
    rejected: "נדחה",
    reason: "סיבה: {reason}",
    choose: "בחירת קובץ",
    upload: "שליחת האישור",
    resubmit: "שליחת אישור חדש",
    uploading: "מעלה…",
    submitted: "האישור נשלח. נבדוק אותו בקרוב.",
    badType: "העלו קובץ PDF, JPG, PNG או WebP.",
    tooLarge: "הקובץ גדול מ-10MB.",
    failed: "לא ניתן היה לשלוח את האישור. נסו שוב.",
    loadFailed: "לא ניתן היה לטעון את סטטוס האימות.",
    alreadyVerified: "מעמד הסטודנט שלכם כבר אומת.",
  },
};

export type AccountB5Dict = typeof en;
export const accountB5: Record<Lang, AccountB5Dict> = { en, ar, he };

/** Server phrases (stable messages) -> [ar, he]; merged into `tx()`'s lookup. */
const knownPhrases: Array<[string, string, string]> = [
  [
    "Your student status is already verified.",
    ar.verification.alreadyVerified,
    he.verification.alreadyVerified,
  ],
  ["Current password is incorrect", "كلمة المرور الحالية غير صحيحة", "הסיסמה הנוכחית שגויה"],
  [
    "Thanks, your report was sent to the Talimi team.",
    "شكرًا لك، تم إرسال بلاغك إلى فريق تعلّمي.",
    "תודה, הדיווח שלכם נשלח לצוות Talimi.",
  ],
];

export function mergeAccountB5Known(dictionaries: Record<Lang, { known: Record<string, string> }>) {
  for (const [english, arabic, hebrew] of knownPhrases) {
    dictionaries.en.known[english] ??= english;
    dictionaries.ar.known[english] ??= arabic;
    dictionaries.he.known[english] ??= hebrew;
  }
}
