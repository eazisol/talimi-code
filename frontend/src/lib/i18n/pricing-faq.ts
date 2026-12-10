/** Pricing FAQ answers that depend on the real plan settings (trial days, discounts). EN/AR/HE; native review is tracked separately. */
import { useI18n } from "@/lib/i18n";

const en = {
  trialYes: "Yes. Paid plans include a {days}-day free trial, and you can cancel before it ends.",
  trialNo:
    "There is no free trial at the moment. You can start on the free plan and upgrade when you are ready.",
  discountVerified: "Verified students get {pct}% off the Student plan.",
  discountAnnual: "Paying yearly saves {pct}% compared with paying monthly.",
  discountNone: "There are no discounts at the moment. Check this page for updates.",
  noPaid: "Paid plans are not available yet. The free plan is open to everyone.",
};

const ar: typeof en = {
  trialYes:
    "نعم. تتضمن الخطط المدفوعة تجربة مجانية لمدة {days} يومًا، ويمكنك الإلغاء قبل انتهائها.",
  trialNo: "لا توجد تجربة مجانية حاليًا. يمكنك البدء بالخطة المجانية والترقية عندما تكون جاهزًا.",
  discountVerified: "يحصل الطلاب الموثّقون على خصم {pct}% على خطة الطالب.",
  discountAnnual: "الدفع السنوي يوفّر {pct}% مقارنة بالدفع الشهري.",
  discountNone: "لا توجد خصومات حاليًا. تابعوا هذه الصفحة للاطلاع على المستجدات.",
  noPaid: "الخطط المدفوعة غير متاحة بعد. الخطة المجانية متاحة للجميع.",
};

const he: typeof en = {
  trialYes:
    "כן. התוכניות בתשלום כוללות תקופת ניסיון חינם של {days} ימים, ואפשר לבטל לפני שהיא מסתיימת.",
  trialNo: "כרגע אין תקופת ניסיון חינם. אפשר להתחיל בתוכנית החינמית ולשדרג כשמוכנים.",
  discountVerified: "סטודנטים מאומתים מקבלים {pct}% הנחה על תוכנית הסטודנט.",
  discountAnnual: "תשלום שנתי חוסך {pct}% לעומת תשלום חודשי.",
  discountNone: "כרגע אין הנחות. כדאי לבדוק את העמוד לעדכונים.",
  noPaid: "תוכניות בתשלום עדיין אינן זמינות. התוכנית החינמית פתוחה לכולם.",
};

const dicts = { en, ar, he } as const;

export function usePricingFaqText() {
  const { lang } = useI18n();
  return dicts[lang] ?? en;
}
