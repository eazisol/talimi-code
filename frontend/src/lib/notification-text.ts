import { currentLang } from "@/lib/i18n-lang";
import { tx } from "@/lib/i18n-app";

type Lang = "en" | "ar" | "he";
type Loc = { ar: string; he: string };

/**
 * Notifications are written by the server in English at the moment the event happens, so the
 * bell and the notifications page would show English to Arabic and Hebrew users. This rebuilds
 * the title and body in the viewer's language from the notification type and the names inside
 * the English body. Anything it does not recognise (for example a reminder's own title, or a
 * future type) is shown exactly as the server sent it.
 */
const TITLES: Record<string, Loc> = {
  "New message": { ar: "رسالة جديدة", he: "הודעה חדשה" },
  "New booking request": { ar: "طلب حجز جديد", he: "בקשת הזמנה חדשה" },
  "Booking accepted": { ar: "تم قبول الحجز", he: "ההזמנה אושרה" },
  "Booking declined": { ar: "تم رفض الحجز", he: "ההזמנה נדחתה" },
  "Session completed": { ar: "اكتملت الجلسة", he: "המפגש הושלם" },
  "Session cancelled": { ar: "أُلغيت الجلسة", he: "המפגש בוטל" },
  "New booking offer": { ar: "عرض حجز جديد", he: "הצעת הזמנה חדשה" },
  "New payment request": { ar: "طلب دفع جديد", he: "בקשת תשלום חדשה" },
  "Offer accepted": { ar: "تم قبول العرض", he: "ההצעה אושרה" },
  "Offer declined": { ar: "تم رفض العرض", he: "ההצעה נדחתה" },
  "Offer cancelled": { ar: "تم إلغاء العرض", he: "ההצעה בוטלה" },
  "Recording uploaded": { ar: "تم رفع التسجيل", he: "ההקלטה הועלתה" },
  "Summary ready": { ar: "الملخص جاهز", he: "הסיכום מוכן" },
  "Recording failed": { ar: "فشل التسجيل", he: "ההקלטה נכשלה" },
  "New reply on your discussion": { ar: "رد جديد على نقاشك", he: "תגובה חדשה לדיון שלך" },
  "You are verified": { ar: "تم التحقق من حسابك", he: "החשבון שלך אומת" },
  "Verification needs changes": { ar: "التحقق يحتاج إلى تعديلات", he: "האימות דורש שינויים" },
  "Your account was suspended": { ar: "تم تعليق حسابك", he: "החשבון שלך הושעה" },
  "Your discussion was removed": { ar: "تمت إزالة نقاشك", he: "הדיון שלך הוסר" },
  "Your reply was removed": { ar: "تمت إزالة ردك", he: "התגובה שלך הוסרה" },
  "Your discussion was hidden": { ar: "تم إخفاء نقاشك", he: "הדיון שלך הוסתר" },
  "Your reply was hidden": { ar: "تم إخفاء ردك", he: "התגובה שלך הוסתרה" },
  "Your provider plan is active": {
    ar: "خطة مقدّم الخدمة الخاصة بك مفعّلة",
    he: "תוכנית ספק השירות שלך פעילה",
  },
  // Batch 8 additions — CM-B8-08 — NATIVE REVIEW PENDING
  "Reminder snoozed": { ar: "تم تأجيل التذكير", he: "התזכורת נדחתה" },
  "Reminder dismissed": { ar: "تم إخفاء التذكير", he: "התזכורת נסגרה" },
  "Assignment due soon": { ar: "موعد تسليم الواجب قريبًا", he: "מועד הגשת המטלה מתקרב" },
  "Assignment overdue": { ar: "الواجب متأخر", he: "המטלה באיחור" },
  "Goal completed": { ar: "تم بلوغ الهدف", he: "היעד הושג" },
  "New review": { ar: "تقييم جديد", he: "ביקורת חדשה" },
  "Session reminder": { ar: "تذكير بالجلسة", he: "תזכורת למפגש" },
  "Welcome to Talimi": { ar: "مرحبًا بك في تعليمي", he: "ברוכים הבאים לתלימי" },
  "New subject request": { ar: "طلب مادة جديد", he: "בקשת נושא חדשה" },
  "Your subject request was approved": { ar: "تمت الموافقة على طلب المادة", he: "בקשת הנושא אושרה" },
  "Your subject request was not approved": { ar: "لم تتم الموافقة على طلب المادة", he: "בקשת הנושא לא אושרה" },
  "Google account disconnected": { ar: "تم فصل حساب Google", he: "חשבון Google נותק" },
};

const STATIC_BODIES: Record<string, Loc> = {
  "Your recording was uploaded and queued for processing.": {
    ar: "تم رفع تسجيلك وإضافته إلى قائمة المعالجة.",
    he: "ההקלטה שלך הועלתה והועברה לתור העיבוד.",
  },
  "Talimi lost access to your Google account, so Google Calendar and Drive have stopped working. Reconnect from your calendar or Drive page.": {
    ar: "فقدت تعليمي الوصول إلى حسابك في Google، لذا توقف Google Calendar وDrive عن العمل. أعد الاتصال من صفحة التقويم أو Drive.",
    he: "תלימי איבדה גישה לחשבון Google שלך, ולכן Google Calendar ו-Drive הפסיקו לעבוד. התחברו מחדש מדף היומן או מ-Drive.",
  },
  "Talimi lost access to your Google account, so Google Calendar has stopped working. Reconnect from Sessions > Connect Google Calendar.": {
    ar: "فقدت تعليمي الوصول إلى حسابك في Google، لذا توقف Google Calendar عن العمل. أعد الاتصال من الجلسات ← ربط Google Calendar.",
    he: "תלימי איבדה גישה לחשבון Google שלך, ולכן Google Calendar הפסיק לעבוד. התחברו מחדש דרך מפגשים ← חיבור Google Calendar.",
  },
  "Your recording has been summarized.": {
    ar: "تم تلخيص تسجيلك.",
    he: "ההקלטה שלך סוכמה.",
  },
  "Talimi could not process this recording.": {
    ar: "تعذّرت معالجة هذا التسجيل على Talimi.",
    he: "Talimi לא הצליחה לעבד את ההקלטה הזו.",
  },
  "Your provider profile was approved — students can now find and book you.": {
    ar: "تمت الموافقة على ملفك كمزوّد — يمكن للطلاب الآن العثور عليك وحجز جلسات معك.",
    he: "פרופיל נותן השירות שלך אושר — סטודנטים יכולים עכשיו למצוא אותך ולהזמין מפגשים.",
  },
  "Your provider profile was not approved.": {
    ar: "لم تتم الموافقة على ملفك كمزوّد.",
    he: "פרופיל נותן השירות שלך לא אושר.",
  },
  "Your provider plan has been activated. Set your availability and students can start booking you.":
    {
      ar: "تم تفعيل خطة المزوّد الخاصة بك. حدّد أوقات توفرك ليتمكن الطلاب من الحجز.",
      he: "תוכנית נותן השירות שלך הופעלה. הגדירו את הזמינות שלכם וסטודנטים יוכלו להזמין.",
    },
  "Reminder from your Talimi planner.": {
    ar: "تذكير من مخطط Talimi الخاص بك.",
    he: "תזכורת מהמתכנן שלך ב-Talimi.",
  },
  // Batch 8 additions — CM-B8-08 — NATIVE REVIEW PENDING
  "Your session starts in 30 minutes.": {
    ar: "تبدأ جلستك بعد 30 دقيقة.",
    he: "המפגש שלך מתחיל בעוד 30 דקות.",
  },
  "Your session starts in 1 hour.": {
    ar: "تبدأ جلستك بعد ساعة.",
    he: "המפגש שלך מתחיל בעוד שעה.",
  },
  "Your assignment is due today.": {
    ar: "موعد تسليم واجبك اليوم.",
    he: "מועד הגשת המטלה שלך הוא היום.",
  },
  "Your assignment is overdue.": {
    ar: "انتهى موعد تسليم واجبك.",
    he: "המטלה שלך באיחור.",
  },
  "You have a new review on your session.": {
    ar: "لديك تقييم جديد على جلستك.",
    he: "יש לך ביקורת חדשה על המפגש שלך.",
  },
};

const SESSION_KIND: Record<string, Loc> = {
  video: { ar: "مكالمة فيديو", he: "שיחת וידאו" },
  chat: { ar: "محادثة", he: "צ'אט" },
};

type Pattern = {
  re: RegExp;
  ar: (m: RegExpExecArray) => string;
  he: (m: RegExpExecArray) => string;
};

const PATTERNS: Pattern[] = [
  {
    re: /^(.+) sent you a message\.$/,
    ar: (m) => `${m[1]} أرسل لك رسالة.`,
    he: (m) => `${m[1]} שלח/ה לך הודעה.`,
  },
  {
    re: /^(.+) requested a (video|chat) session\.$/,
    ar: (m) => `${m[1]} طلب جلسة ${SESSION_KIND[m[2]].ar}.`,
    he: (m) => `${m[1]} ביקש/ה מפגש ${SESSION_KIND[m[2]].he}.`,
  },
  {
    re: /^(.+) accepted your session request\.$/,
    ar: (m) => `${m[1]} قبل طلب جلستك.`,
    he: (m) => `${m[1]} אישר/ה את בקשת המפגש שלך.`,
  },
  {
    re: /^(.+) declined your session request\.$/,
    ar: (m) => `${m[1]} رفض طلب جلستك.`,
    he: (m) => `${m[1]} דחה/תה את בקשת המפגש שלך.`,
  },
  {
    re: /^(.+) marked your session as complete\.$/,
    ar: (m) => `${m[1]} حدّد جلستك كمكتملة.`,
    he: (m) => `${m[1]} סימן/ה את המפגש שלך כהושלם.`,
  },
  {
    re: /^(.+) cancelled a session\.$/,
    ar: (m) => `${m[1]} ألغى جلسة.`,
    he: (m) => `${m[1]} ביטל/ה מפגש.`,
  },
  {
    re: /^(.+) replied to "(.+)"\.$/,
    ar: (m) => `${m[1]} ردّ على "${m[2]}".`,
    he: (m) => `${m[1]} הגיב/ה על "${m[2]}".`,
  },
  {
    re: /^Your provider profile was not approved: (.+)$/,
    ar: (m) => `لم تتم الموافقة على ملفك كمزوّد: ${m[1]}`,
    he: (m) => `פרופיל נותן השירות שלך לא אושר: ${m[1]}`,
  },
  {
    re: /^A moderator removed your (discussion|reply)( ".*")? for breaking the community guidelines, and your account has been suspended\.$/,
    ar: (m) =>
      `أزال أحد المشرفين ${m[1] === "reply" ? "ردك" : "نقاشك"}${m[2] ?? ""} لمخالفة إرشادات المجتمع، وتم تعليق حسابك.`,
    he: (m) =>
      `מנהל הסיר את ${m[1] === "reply" ? "התגובה שלך" : "הדיון שלך"}${m[2] ?? ""} בשל הפרת כללי הקהילה, והחשבון שלך הושעה.`,
  },
  {
    re: /^A moderator removed your (discussion|reply)( ".*")? for breaking the community guidelines\.$/,
    ar: (m) =>
      `أزال أحد المشرفين ${m[1] === "reply" ? "ردك" : "نقاشك"}${m[2] ?? ""} لمخالفة إرشادات المجتمع.`,
    he: (m) =>
      `מנהל הסיר את ${m[1] === "reply" ? "התגובה שלך" : "הדיון שלך"}${m[2] ?? ""} בשל הפרת כללי הקהילה.`,
  },
  {
    re: /^A moderator hid your (discussion|reply)( ".*")? from the community\.$/,
    ar: (m) => `أخفى أحد المشرفين ${m[1] === "reply" ? "ردك" : "نقاشك"}${m[2] ?? ""} عن المجتمع.`,
    he: (m) =>
      `מנהל הסתיר את ${m[1] === "reply" ? "התגובה שלך" : "הדיון שלך"}${m[2] ?? ""} מהקהילה.`,
  },
  // Chat offers (booking offer / payment request) - NATIVE REVIEW PENDING
  {
    re: /^(.+) sent you a booking offer\.$/,
    ar: (m) => `${m[1]} أرسل لك عرض حجز.`,
    he: (m) => `${m[1]} שלח/ה לך הצעת הזמנה.`,
  },
  {
    re: /^(.+) sent you a payment request\.$/,
    ar: (m) => `${m[1]} أرسل لك طلب دفع.`,
    he: (m) => `${m[1]} שלח/ה לך בקשת תשלום.`,
  },
  {
    re: /^(.+) (accepted|declined|cancelled) your (booking offer|payment request)\.$/,
    ar: (m) =>
      `${m[1]} ${m[2] === "accepted" ? "قبل" : m[2] === "declined" ? "رفض" : "ألغى"} ${m[3] === "booking offer" ? "عرض الحجز" : "طلب الدفع"} الخاص بك.`,
    he: (m) =>
      `${m[1]} ${m[2] === "accepted" ? "אישר/ה" : m[2] === "declined" ? "דחה/תה" : "ביטל/ה"} את ${m[3] === "booking offer" ? "הצעת ההזמנה" : "בקשת התשלום"} שלך.`,
  },
  // Batch 8 additions — CM-B8-08 — NATIVE REVIEW PENDING
  {
    re: /^(.+) left a ([\d.]+)-star review on your session\.$/,
    ar: (m) => `${m[1]} ترك تقييم ${m[2]} نجوم على جلستك.`,
    he: (m) => `${m[1]} השאיר/ה ביקורת ${m[2]} כוכבים על המפגש שלך.`,
  },
  {
    re: /^Your reminder "(.+)" is due now\.$/,
    ar: (m) => `تذكيرك "${m[1]}" حان موعده الآن.`,
    he: (m) => `התזכורת שלך "${m[1]}" הגיעה עכשיו.`,
  },
  {
    re: /^Your assignment "(.+)" is due (today|tomorrow)\.$/,
    ar: (m) => `واجبك "${m[1]}" موعده ${m[2] === "today" ? "اليوم" : "غدًا"}.`,
    he: (m) => `המטלה שלך "${m[1]}" מועד הגשתה ${m[2] === "today" ? "היום" : "מחר"}.`,
  },
];

function pick(loc: Loc, lang: Lang) {
  return lang === "ar" ? loc.ar : loc.he;
}

export function localizeNotificationTitle(title: string, lang: Lang = currentLang()): string {
  if (lang === "en") return title;
  const direct = TITLES[title];
  return direct ? pick(direct, lang) : title;
}

export function localizeNotificationBody(
  body: string | null | undefined,
  lang: Lang = currentLang(),
): string {
  if (!body) return body ?? "";
  if (lang === "en") return body;
  const fixed = STATIC_BODIES[body];
  if (fixed) return pick(fixed, lang);
  for (const pattern of PATTERNS) {
    const match = pattern.re.exec(body);
    if (match) return lang === "ar" ? pattern.ar(match) : pattern.he(match);
  }
  // Recording failure reasons are the safe, stable messages the dictionary already knows.
  return tx(body, lang);
}
