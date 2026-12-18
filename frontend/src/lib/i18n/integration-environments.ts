/** Text of the shared "Environments" panel of Admin > Integrations (test / live) and of the environment field labels, EN/AR/HE. */
import { useI18n } from "@/lib/i18n";

const en = {
  title: "Environments",
  intro:
    "Test and live use separate credentials, customers, subscriptions and payments. They are never mixed.",
  tabs: { test: "Test mode", live: "Live mode" } as Record<string, string>,
  usedForNew: "Used for new payments",
  notUsed: "Not used for new payments",
  ready: "Ready",
  notReady: "Not ready",
  rows: {
    credentials: "Credentials saved and active",
    approval: "Owner approval for live payments",
    connection: "Connection verified",
    webhook: "Signed webhook received",
  } as Record<string, string>,
  states: { ok: "Done", warn: "Not done yet", off: "Not configured" } as Record<string, string>,
  blockers: {
    live_not_approved: "The owner has not approved live payments (Platform Settings).",
    live_credentials_missing: "The live credentials are not saved and active.",
    live_connection_unverified: "The live connection check has not passed for the current key.",
    live_webhook_unverified:
      "No signed live webhook has been received for the current signing secret.",
  } as Record<string, string>,
  liveNote:
    "Live mode stays disabled until the owner explicitly authorizes it. Nothing here switches it on.",
  webhookUrl: "Webhook endpoint",
  copy: "Copy",
  copied: "Copied",
  testConnection: "Test connection",
  verifyWebhook: "Verify webhook",
  working: "Checking…",
  passed: "Passed",
  failed: "Did not pass",
  saveHint:
    "Save the credentials in the form below, then activate the saved version to apply them.",
  groups: {
    environment: "Environment",
    test: "Test mode credentials",
    live: "Live mode credentials",
  } as Record<string, string>,
  fields: {} as Record<string, string>,
};

const ar: typeof en = {
  title: "البيئات",
  intro: "للاختبار والوضع الحي بيانات اعتماد وعملاء واشتراكات ومدفوعات منفصلة. لا تُخلط أبدًا.",
  tabs: { test: "وضع الاختبار", live: "الوضع الحي" },
  usedForNew: "مستخدمة للمدفوعات الجديدة",
  notUsed: "غير مستخدمة للمدفوعات الجديدة",
  ready: "جاهزة",
  notReady: "غير جاهزة",
  rows: {
    credentials: "بيانات الاعتماد محفوظة ومفعّلة",
    approval: "موافقة المالك على الدفع الحقيقي",
    connection: "تم التحقق من الاتصال",
    webhook: "تم استلام webhook موقّع",
  },
  states: { ok: "تم", warn: "لم يتم بعد", off: "غير مُهيّأ" },
  blockers: {
    live_not_approved: "لم يوافق المالك على الدفع الحقيقي (إعدادات المنصة).",
    live_credentials_missing: "بيانات الاعتماد الحية غير محفوظة أو غير مفعّلة.",
    live_connection_unverified: "لم ينجح فحص الاتصال الحي للمفتاح الحالي.",
    live_webhook_unverified: "لم يُستلم webhook حي موقّع لسر التوقيع الحالي.",
  },
  liveNote: "يبقى الوضع الحي معطّلًا حتى يأذن به المالك صراحةً. لا شيء هنا يفعّله.",
  webhookUrl: "عنوان webhook",
  copy: "نسخ",
  copied: "تم النسخ",
  testConnection: "اختبار الاتصال",
  verifyWebhook: "التحقق من webhook",
  working: "جارٍ الفحص…",
  passed: "نجح",
  failed: "لم ينجح",
  saveHint: "احفظ بيانات الاعتماد في النموذج أدناه ثم فعّل النسخة المحفوظة لتطبيقها.",
  groups: {
    environment: "البيئة",
    test: "بيانات اعتماد وضع الاختبار",
    live: "بيانات اعتماد الوضع الحي",
  },
  fields: {
    active_mode: "البيئة المستخدمة للمدفوعات الجديدة",
    test_publishable_key: "المفتاح القابل للنشر (اختبار)",
    test_secret_key: "المفتاح السري (اختبار)",
    test_webhook_secret: "سر توقيع webhook (اختبار)",
    live_publishable_key: "المفتاح القابل للنشر (حي)",
    live_secret_key: "المفتاح السري (حي)",
    live_webhook_secret: "سر توقيع webhook (حي)",
  },
};

const he: typeof en = {
  title: "סביבות",
  intro: "לבדיקה ולמצב חי יש פרטי גישה, לקוחות, מנויים ותשלומים נפרדים. הם לעולם לא מתערבבים.",
  tabs: { test: "מצב בדיקה", live: "מצב חי" },
  usedForNew: "בשימוש לתשלומים חדשים",
  notUsed: "לא בשימוש לתשלומים חדשים",
  ready: "מוכן",
  notReady: "לא מוכן",
  rows: {
    credentials: "פרטי הגישה שמורים ופעילים",
    approval: "אישור הבעלים לתשלומים חיים",
    connection: "החיבור אומת",
    webhook: "התקבל webhook חתום",
  },
  states: { ok: "בוצע", warn: "טרם בוצע", off: "לא מוגדר" },
  blockers: {
    live_not_approved: "הבעלים לא אישר תשלומים חיים (הגדרות הפלטפורמה).",
    live_credentials_missing: "פרטי הגישה החיים אינם שמורים ופעילים.",
    live_connection_unverified: "בדיקת החיבור החי לא עברה עבור המפתח הנוכחי.",
    live_webhook_unverified: "לא התקבל webhook חי חתום עבור סוד החתימה הנוכחי.",
  },
  liveNote: "המצב החי נשאר מושבת עד שהבעלים מאשר אותו במפורש. דבר כאן לא מפעיל אותו.",
  webhookUrl: "כתובת ה-webhook",
  copy: "העתק",
  copied: "הועתק",
  testConnection: "בדיקת חיבור",
  verifyWebhook: "אימות webhook",
  working: "בודק…",
  passed: "עבר",
  failed: "לא עבר",
  saveHint: "שמור את פרטי הגישה בטופס שלמטה ואז הפעל את הגרסה השמורה כדי להחיל אותם.",
  groups: { environment: "סביבה", test: "פרטי גישה למצב בדיקה", live: "פרטי גישה למצב חי" },
  fields: {
    active_mode: "הסביבה לתשלומים חדשים",
    test_publishable_key: "מפתח לפרסום (בדיקה)",
    test_secret_key: "מפתח סודי (בדיקה)",
    test_webhook_secret: "סוד חתימת webhook (בדיקה)",
    live_publishable_key: "מפתח לפרסום (חי)",
    live_secret_key: "מפתח סודי (חי)",
    live_webhook_secret: "סוד חתימת webhook (חי)",
  },
};

const dicts = { en, ar, he } as const;

export function useEnvText() {
  const { lang } = useI18n();
  return dicts[lang] ?? en;
}
