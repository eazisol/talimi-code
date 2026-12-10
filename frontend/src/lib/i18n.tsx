import { createContext, useCallback, useContext, useEffect, useState, type ReactNode } from "react";

import { marketingCoreSections } from "@/lib/i18n/marketing-core";
import { marketingContentSections } from "@/lib/i18n/marketing-content";
import { authSections } from "@/lib/i18n/auth";
import { englishDateLocale, fetchSiteSettings, firstVisitLang } from "@/lib/site-settings";
import { setEnglishDateLocale } from "@/lib/i18n-lang";

export type Lang = "en" | "ar" | "he";

export const LANGUAGES: { code: Lang; label: string; native: string; dir: "ltr" | "rtl" }[] = [
  { code: "en", label: "English", native: "English", dir: "ltr" },
  { code: "ar", label: "Arabic", native: "العربية", dir: "rtl" },
  { code: "he", label: "Hebrew", native: "עברית", dir: "rtl" },
];

type BaseDict = typeof base;

const base = {
  nav: {
    features: "Features",
    howItWorks: "How it works",
    pricing: "Pricing",
    blog: "Blog",
    about: "About",
    login: "Log in",
    startFree: "Start for free",
    menu: "Menu",
  },
  hero: {
    badge: "AI-powered learning for students",
    titleA: "The smartest way to",
    titleHighlight: "capture, summarize",
    titleB: "and study your lectures",
    subtitle:
      "Record or upload your lectures. Talimi turns them into AI summaries, flashcards and a PDF you can export — so you can study smarter.",
    ctaPrimary: "Start for free",
    ctaSecondary: "Contact sales",
    note: "No credit card required · Free plan available",
    imageAlt: "Talimi app showing an AI lecture summary with key points and flashcards",
  },
  social: { title: "Trusted by students at leading universities" },
  features: {
    tag: "Features",
    title: "Powerful tools for smarter learning",
    subtitle: "Everything you need to go from lecture to mastery — in one clean workspace.",
    items: [
      {
        title: "Live lecture recording",
        desc: "Record classes in real time with one tap — no setup, no missed words.",
      },
      {
        title: "Upload lecture files",
        desc: "Drop in audio or video and let Talimi handle the rest.",
      },
      {
        title: "AI summaries",
        desc: "Clear, structured summaries with key points and highlighted terms.",
      },
      {
        title: "Summary editor",
        desc: "Refine notes in a rich editor with an AI assistant beside you.",
      },
      { title: "Flashcards", desc: "Turn any summary into study-ready flashcards instantly." },
      {
        title: "Questions & quizzes",
        desc: "Generate practice questions to test yourself before exams.",
      },
      { title: "PDF export", desc: "Export polished summaries and study sets to share or print." },
      {
        title: "Community & mentors",
        desc: "Connect with students and book short mentor consultations.",
      },
    ],
  },
  steps: {
    tag: "How it works",
    title: "From lecture to mastery in five steps",
    items: [
      {
        title: "Record or upload",
        desc: "Capture a live lecture or upload a recording from your device.",
      },
      {
        title: "AI summarizes",
        desc: "Talimi transcribes and turns hours of audio into concise notes.",
      },
      { title: "Edit & organize", desc: "Tidy your notes and file them neatly by course." },
      {
        title: "Generate study tools",
        desc: "Create flashcards, quizzes, and a glossary in one click.",
      },
      {
        title: "Review & export",
        desc: "Study anywhere and export a clean PDF whenever you need.",
      },
    ],
  },
  benefits: {
    tag: "Why Talimi",
    title: "Study less, understand more",
    subtitle:
      "Talimi is designed around how students actually learn — clear structure, less clutter, and always a clear next step.",
    imageAlt: "Talimi study workspace",
    items: [
      {
        title: "Save hours every week",
        desc: "Stop re-listening to lectures. Get the essentials in minutes.",
      },
      {
        title: "Built for focus",
        desc: "A calm, ADHD-friendly interface that shows you exactly what's next.",
      },
      {
        title: "Private & secure",
        desc: "Your recordings and notes are encrypted and yours alone.",
      },
    ],
  },
  testimonials: {
    tag: "Loved by students",
    title: "What learners are saying",
    items: [
      {
        role: "Medical student",
        quote:
          "Talimi turned my 2-hour lectures into summaries I actually study from. It's a lifesaver during exam season.",
      },
      {
        role: "Engineering, MIT",
        quote:
          "The flashcards and quizzes are generated instantly. My revision time dropped by half.",
      },
      {
        role: "Law student",
        quote:
          "Clean, fast, and genuinely smart. It feels like a tool built by students who get it.",
      },
    ],
  },
  pricing: {
    tag: "Pricing",
    title: "Flexible plans for your needs",
    subtitle: "Start free. Upgrade only when you need to.",
    mostPopular: "Most popular",
    forever: "forever",
    perMonth: "/mo",
    perSession: "+ $1 per session over 30 min",
    verifiedNote:
      "Verified students pay $20/mo — a $5 discount for the current academic year, renewed yearly with proof of enrollment.",
    verificationFooter:
      "Student verification: Upload proof of enrollment to get the $5/mo discount on the Student plan. Verification is valid for one academic year and renews each year with a fresh certificate. Phone (OTP) verification applies to service providers only.",
    plans: [
      {
        name: "Free",
        desc: "For getting started.",
        features: [
          "3 lectures / week",
          "Up to 120 minutes per lecture",
          "Basic AI summaries",
          "Community access",
        ],
        cta: "Start free",
      },
      {
        name: "Student",
        desc: "For everyday learners.",
        features: [
          "Unlimited recordings",
          "Advanced AI summaries",
          "Flashcards & quizzes",
          "PDF export",
        ],
        cta: "Choose Student",
      },
      {
        name: "Service provider",
        desc: "For mentors & tutors.",
        features: [
          "Public provider profile",
          "Bookings & weekly availability",
          "Earnings & payouts",
          "Student messaging",
        ],
        cta: "Become a provider",
      },
    ],
  },
  faq: {
    tag: "FAQ",
    title: "Frequently asked questions",
    viewAll: "View all questions",
    items: [
      {
        q: "How does live recording work?",
        a: "Tap Start Recording and Talimi captures your lecture in real time. When you stop, it transcribes and summarizes automatically.",
      },
      {
        q: "What file types can I upload?",
        a: "Common audio and video formats including MP3, M4A, WAV, MP4 and MOV.",
      },
      {
        q: "Are my recordings stored securely?",
        a: "Yes. Everything is encrypted and only accessible to you unless you choose to share it.",
      },
      {
        q: "Which languages are supported?",
        a: "Talimi supports summaries in many major languages, with more added regularly.",
      },
    ],
  },
  cta: {
    title: "What are you waiting for?",
    subtitle:
      "Take the first step to learning smarter today. Be among the first students on Talimi.",
    button: "Start for free",
  },
  footer: {
    tagline: "The smartest way to capture, summarize, and study your lectures with AI.",
    product: "Product",
    company: "Company",
    account: "Account",
    features: "Features",
    howItWorks: "How it works",
    pricing: "Pricing",
    community: "Community",
    mentors: "Mentors",
    about: "About",
    blog: "Blog",
    contact: "Contact",
    help: "Help Center",
    login: "Log in",
    signup: "Sign up",
    dashboard: "Dashboard",
    faq: "FAQ",
    rights: "All rights reserved.",
    privacy: "Privacy",
    terms: "Terms",
  },
};

const baseAr: BaseDict = {
  nav: {
    features: "المميزات",
    howItWorks: "كيف يعمل",
    pricing: "الأسعار",
    blog: "المدونة",
    about: "من نحن",
    login: "تسجيل الدخول",
    startFree: "ابدأ مجانًا",
    menu: "القائمة",
  },
  hero: {
    badge: "تعلّم مدعوم بالذكاء الاصطناعي للطلاب",
    titleA: "الطريقة الأذكى",
    titleHighlight: "لتسجيل وتلخيص",
    titleB: "ودراسة محاضراتك",
    subtitle:
      "سجّل محاضراتك أو ارفعها. تحوّلها المنصة إلى ملخصات بالذكاء الاصطناعي وبطاقات مراجعة وملف PDF قابل للتصدير — لتدرس بذكاء أكبر.",
    ctaPrimary: "ابدأ مجانًا",
    ctaSecondary: "تواصل معنا",
    note: "بدون بطاقة ائتمان · خطة مجانية متاحة",
    imageAlt:
      "تطبيق تلِلمي يعرض ملخص محاضرة بالذكاء الاصطناعي مع النقاط الرئيسية والبطاقات التعليمية",
  },
  social: { title: "موثوق من طلاب في أفضل الجامعات" },
  features: {
    tag: "المميزات",
    title: "أدوات قوية لتعلّم أذكى",
    subtitle: "كل ما تحتاجه للانتقال من المحاضرة إلى الإتقان — في مساحة عمل واحدة نظيفة.",
    items: [
      {
        title: "تسجيل المحاضرات مباشرة",
        desc: "سجّل المحاضرات فوريًا بضغطة واحدة — بدون إعداد ودون تفويت كلمة.",
      },
      { title: "رفع ملفات المحاضرات", desc: "أضف الصوت أو الفيديو ودع تلِلمي يتولى الباقي." },
      {
        title: "ملخصات بالذكاء الاصطناعي",
        desc: "ملخصات واضحة ومنظمة مع النقاط الرئيسية والمصطلحات المميزة.",
      },
      { title: "محرر الملخصات", desc: "حسّن ملاحظاتك في محرر متقدم مع مساعد ذكي بجانبك." },
      { title: "البطاقات التعليمية", desc: "حوّل أي ملخص إلى بطاقات تعليمية جاهزة للدراسة فورًا." },
      { title: "الأسئلة والاختبارات", desc: "أنشئ أسئلة تدريبية لاختبار نفسك قبل الامتحانات." },
      { title: "تصدير PDF", desc: "صدّر ملخصات ومجموعات دراسية أنيقة للمشاركة أو الطباعة." },
      { title: "المجتمع والموجهون", desc: "تواصل مع الطلاب واحجز استشارات قصيرة مع الموجهين." },
    ],
  },
  steps: {
    tag: "كيف يعمل",
    title: "من المحاضرة إلى الإتقان في خمس خطوات",
    items: [
      { title: "سجّل أو ارفع", desc: "التقط محاضرة مباشرة أو ارفع تسجيلاً من جهازك." },
      {
        title: "الذكاء الاصطناعي يلخّص",
        desc: "يفرّغ تلِلمي الصوت ويحوّل ساعات إلى ملاحظات موجزة.",
      },
      { title: "حرّر ونظّم", desc: "رتّب ملاحظاتك واحفظها بدقة حسب المساق." },
      { title: "أنشئ أدوات الدراسة", desc: "أنشئ بطاقات واختبارات ومسرد مصطلحات بنقرة واحدة." },
      { title: "راجع وصدّر", desc: "ادرس في أي مكان وصدّر ملف PDF نظيف متى احتجت." },
    ],
  },
  benefits: {
    tag: "لماذا تلِلمي",
    title: "ادرس أقل، افهم أكثر",
    subtitle:
      "صُمّم تلِلمي حول كيفية تعلّم الطلاب فعليًا — بنية واضحة، فوضى أقل، وخطوة تالية واضحة دائمًا.",
    imageAlt: "مساحة الدراسة في تلِلمي",
    items: [
      {
        title: "وفّر ساعات كل أسبوع",
        desc: "توقف عن إعادة الاستماع للمحاضرات. احصل على الأساسيات في دقائق.",
      },
      { title: "مصمم للتركيز", desc: "واجهة هادئة وصديقة للتركيز تُظهر لك بالضبط ما التالي." },
      { title: "خاص وآمن", desc: "تسجيلاتك وملاحظاتك مشفّرة وملكك وحدك." },
    ],
  },
  testimonials: {
    tag: "محبوب من الطلاب",
    title: "ماذا يقول المتعلمون",
    items: [
      {
        role: "طالب طب",
        quote:
          "حوّل تلِلمي محاضراتي التي تمتد لساعتين إلى ملخصات أدرس منها فعلاً. إنه منقذ في موسم الامتحانات.",
      },
      {
        role: "هندسة، MIT",
        quote: "تُنشأ البطاقات والاختبارات فورًا. انخفض وقت مراجعتي إلى النصف.",
      },
      { role: "طالب حقوق", quote: "نظيف وسريع وذكي حقًا. يبدو كأداة صنعها طلاب يفهمون الأمر." },
    ],
  },
  pricing: {
    tag: "الأسعار",
    title: "خطط مرنة تناسب احتياجاتك",
    subtitle: "ابدأ مجانًا. رقِّ فقط عند الحاجة.",
    mostPopular: "الأكثر شيوعًا",
    forever: "للأبد",
    perMonth: "/شهر",
    perSession: "+ 1$ لكل جلسة تزيد عن 30 دقيقة",
    verifiedNote:
      "الطلاب الموثّقون يدفعون 20$/شهر — خصم 5$ للعام الدراسي الحالي، يُجدَّد سنويًا بإثبات التسجيل.",
    verificationFooter:
      "التوثيق الطلابي: ارفع إثبات التسجيل للحصول على خصم 5$/شهر على خطة الطالب. التوثيق صالح لعام دراسي واحد ويُجدَّد كل عام بشهادة جديدة. التوثيق عبر الهاتف (OTP) ينطبق على مقدمي الخدمة فقط.",
    plans: [
      {
        name: "مجاني",
        desc: "للبداية.",
        features: ["3 تسجيلات / شهر", "ملخصات ذكية أساسية", "الوصول إلى المجتمع"],
        cta: "ابدأ مجانًا",
      },
      {
        name: "طالب",
        desc: "للمتعلمين اليوميين.",
        features: ["تسجيلات غير محدودة", "ملخصات ذكية متقدمة", "بطاقات واختبارات", "تصدير PDF"],
        cta: "اختر طالب",
      },
      {
        name: "مقدم خدمة",
        desc: "للموجهين والمعلمين الخصوصيين.",
        features: ["ملف شخصي عام", "حجوزات وتوفر أسبوعي", "أرباح ومدفوعات", "مراسلة الطلاب"],
        cta: "كن مقدم خدمة",
      },
    ],
  },
  faq: {
    tag: "الأسئلة الشائعة",
    title: "الأسئلة المتكررة",
    viewAll: "عرض كل الأسئلة",
    items: [
      {
        q: "كيف يعمل التسجيل المباشر؟",
        a: "اضغط بدء التسجيل ويلتقط تلِلمي محاضرتك فوريًا. وعند التوقف، يفرّغها ويلخّصها تلقائيًا.",
      },
      {
        q: "ما أنواع الملفات التي يمكنني رفعها؟",
        a: "صيغ الصوت والفيديو الشائعة مثل MP3 وM4A وWAV وMP4 وMOV.",
      },
      {
        q: "هل تُخزَّن تسجيلاتي بأمان؟",
        a: "نعم. كل شيء مشفّر ولا يمكن الوصول إليه إلا أنت ما لم تختر مشاركته.",
      },
      {
        q: "ما اللغات المدعومة؟",
        a: "يدعم تلِلمي الملخصات بالعديد من اللغات الرئيسية، مع إضافة المزيد بانتظام.",
      },
    ],
  },
  cta: {
    title: "ماذا تنتظر؟",
    subtitle: "اتخذ الخطوة الأولى نحو تعلّم أذكى اليوم. كن من أوائل الطلاب في Talimi.",
    button: "ابدأ مجانًا",
  },
  footer: {
    tagline: "الطريقة الأذكى لتسجيل محاضراتك وتلخيصها ودراستها بالذكاء الاصطناعي.",
    product: "المنتج",
    company: "الشركة",
    account: "الحساب",
    features: "المميزات",
    howItWorks: "كيف يعمل",
    pricing: "الأسعار",
    community: "المجتمع",
    mentors: "الموجهون",
    about: "من نحن",
    blog: "المدونة",
    contact: "اتصل بنا",
    help: "مركز المساعدة",
    login: "تسجيل الدخول",
    signup: "إنشاء حساب",
    dashboard: "لوحة التحكم",
    faq: "الأسئلة الشائعة",
    rights: "جميع الحقوق محفوظة.",
    privacy: "الخصوصية",
    terms: "الشروط",
  },
};

const baseHe: BaseDict = {
  nav: {
    features: "תכונות",
    howItWorks: "איך זה עובד",
    pricing: "תמחור",
    blog: "בלוג",
    about: "אודות",
    login: "התחברות",
    startFree: "התחילו בחינם",
    menu: "תפריט",
  },
  hero: {
    badge: "למידה מבוססת בינה מלאכותית לסטודנטים",
    titleA: "הדרך החכמה ביותר",
    titleHighlight: "להקליט, לסכם",
    titleB: "וללמוד את ההרצאות שלכם",
    subtitle:
      "הקליטו או העלו את ההרצאות שלכם. המערכת הופכת אותן לסיכומי בינה מלאכותית, כרטיסיות וקובץ PDF לייצוא — כדי ללמוד חכם יותר.",
    ctaPrimary: "התחילו בחינם",
    ctaSecondary: "דברו עם מכירות",
    note: "ללא כרטיס אשראי · תוכנית חינמית זמינה",
    imageAlt: "אפליקציית Talimi מציגה סיכום הרצאה בבינה מלאכותית עם נקודות מפתח וכרטיסיות",
  },
  social: { title: "בשימוש סטודנטים באוניברסיטאות מובילות" },
  features: {
    tag: "תכונות",
    title: "כלים עוצמתיים ללמידה חכמה יותר",
    subtitle: "כל מה שצריך כדי לעבור מהרצאה לשליטה — במרחב עבודה נקי אחד.",
    items: [
      {
        title: "הקלטת הרצאות חיה",
        desc: "הקליטו שיעורים בזמן אמת בלחיצה אחת — בלי הגדרות ובלי לפספס מילה.",
      },
      { title: "העלאת קבצי הרצאות", desc: "העלו אודיו או וידאו ותנו ל-Talimi לטפל בשאר." },
      {
        title: "סיכומי בינה מלאכותית",
        desc: "סיכומים ברורים ומובנים עם נקודות מפתח ומונחים מודגשים.",
      },
      { title: "עורך סיכומים", desc: "שכללו הערות בעורך עשיר עם עוזר בינה מלאכותית לצידכם." },
      { title: "כרטיסיות", desc: "הפכו כל סיכום לכרטיסיות מוכנות ללמידה באופן מיידי." },
      { title: "שאלות ומבחנים", desc: "צרו שאלות תרגול כדי לבחון את עצמכם לפני מבחנים." },
      { title: "ייצוא PDF", desc: "ייצאו סיכומים וערכות לימוד מלוטשים לשיתוף או הדפסה." },
      { title: "קהילה ומנטורים", desc: "התחברו לסטודנטים והזמינו ייעוצי מנטור קצרים." },
    ],
  },
  steps: {
    tag: "איך זה עובד",
    title: "מהרצאה לשליטה בחמישה צעדים",
    items: [
      { title: "הקליטו או העלו", desc: "הקליטו הרצאה חיה או העלו הקלטה מהמכשיר שלכם." },
      { title: "הבינה מסכמת", desc: "Talimi מתמלל והופך שעות של אודיו להערות תמציתיות." },
      { title: "ערכו וארגנו", desc: "סדרו את ההערות ותייקו אותן לפי קורס." },
      { title: "צרו כלי לימוד", desc: "צרו כרטיסיות, מבחנים ומילון מונחים בלחיצה אחת." },
      { title: "חזרו וייצאו", desc: "למדו בכל מקום וייצאו PDF נקי בכל עת." },
    ],
  },
  benefits: {
    tag: "למה Talimi",
    title: "ללמוד פחות, להבין יותר",
    subtitle:
      "Talimi תוכננה סביב איך שסטודנטים באמת לומדים — מבנה ברור, פחות עומס, ותמיד צעד הבא ברור.",
    imageAlt: "מרחב הלמידה של Talimi",
    items: [
      { title: "חסכו שעות בכל שבוע", desc: "הפסיקו להאזין שוב להרצאות. קבלו את העיקר בדקות." },
      { title: "בנוי לריכוז", desc: "ממשק רגוע וידידותי שמראה לכם בדיוק מה הבא." },
      { title: "פרטי ומאובטח", desc: "ההקלטות וההערות שלכם מוצפנות ושייכות רק לכם." },
    ],
  },
  testimonials: {
    tag: "אהוב על סטודנטים",
    title: "מה הלומדים אומרים",
    items: [
      {
        role: "סטודנט לרפואה",
        quote: "Talimi הפכה הרצאות של שעתיים לסיכומים שאני באמת לומד מהם. מציל חיים בעונת המבחנים.",
      },
      { role: "הנדסה, MIT", quote: "הכרטיסיות והמבחנים נוצרים מיידית. זמן החזרה שלי ירד בחצי." },
      {
        role: "סטודנט למשפטים",
        quote: "נקי, מהיר ובאמת חכם. מרגיש ככלי שנבנה על ידי סטודנטים שמבינים.",
      },
    ],
  },
  pricing: {
    tag: "תמחור",
    title: "תוכניות גמישות לצרכים שלכם",
    subtitle: "התחילו בחינם. שדרגו רק כשצריך.",
    mostPopular: "הכי פופולרי",
    forever: "לתמיד",
    perMonth: "/חודש",
    perSession: "+ 1$ לכל שיחה מעל 30 דקות",
    verifiedNote:
      "סטודנטים מאומתים משלמים 20$/חודש — הנחה של 5$ לשנת הלימודים הנוכחית, מתחדשת מדי שנה עם אישור לימודים.",
    verificationFooter:
      "אימות סטודנט: העלו אישור לימודים כדי לקבל הנחה של 5$/חודש בתוכנית Student. האימות תקף לשנה אקדמית אחת ומתחדש מדי שנה באישור חדש. אימות טלפוני (OTP) חל על נותני שירות בלבד.",
    plans: [
      {
        name: "חינם",
        desc: "להתחלה.",
        features: ["3 הקלטות / חודש", "סיכומי בינה בסיסיים", "גישה לקהילה"],
        cta: "התחילו בחינם",
      },
      {
        name: "סטודנט",
        desc: "ללומדים יומיומיים.",
        features: ["הקלטות ללא הגבלה", "סיכומי בינה מתקדמים", "כרטיסיות ומבחנים", "ייצוא PDF"],
        cta: "בחרו סטודנט",
      },
      {
        name: "נותן שירות",
        desc: "למנטורים ומורים פרטיים.",
        features: [
          "פרופיל ציבורי",
          "הזמנות וזמינות שבועית",
          "הכנסות ותשלומים",
          "התכתבות עם סטודנטים",
        ],
        cta: "הפוך לנותן שירות",
      },
    ],
  },
  faq: {
    tag: "שאלות נפוצות",
    title: "שאלות נפוצות",
    viewAll: "צפו בכל השאלות",
    items: [
      {
        q: "איך עובדת ההקלטה החיה?",
        a: "לחצו על התחל הקלטה ו-Talimi תלכוד את ההרצאה בזמן אמת. כשתעצרו, היא תתמלל ותסכם אוטומטית.",
      },
      {
        q: "אילו סוגי קבצים אפשר להעלות?",
        a: "פורמטי אודיו ווידאו נפוצים כולל MP3, M4A, WAV, MP4 ו-MOV.",
      },
      { q: "האם ההקלטות שלי נשמרות בבטחה?", a: "כן. הכל מוצפן ונגיש רק לכם אלא אם תבחרו לשתף." },
      {
        q: "אילו שפות נתמכות?",
        a: "Talimi תומכת בסיכומים בשפות מרכזיות רבות, ועוד נוספות באופן קבוע.",
      },
    ],
  },
  cta: {
    title: "למה אתם מחכים?",
    subtitle: "עשו את הצעד הראשון ללמידה חכמה יותר היום. היו מהסטודנטים הראשונים ב-Talimi.",
    button: "התחילו בחינם",
  },
  footer: {
    tagline: "הדרך החכמה ביותר להקליט, לסכם וללמוד את ההרצאות שלכם עם בינה מלאכותית.",
    product: "מוצר",
    company: "החברה",
    account: "חשבון",
    features: "תכונות",
    howItWorks: "איך זה עובד",
    pricing: "תמחור",
    community: "קהילה",
    mentors: "מנטורים",
    about: "אודות",
    blog: "בלוג",
    contact: "צרו קשר",
    help: "מרכז עזרה",
    login: "התחברות",
    signup: "הרשמה",
    dashboard: "לוח בקרה",
    faq: "שאלות נפוצות",
    rights: "כל הזכויות שמורות.",
    privacy: "פרטיות",
    terms: "תנאים",
  },
};

/** Page groups live in src/lib/i18n/*.ts so areas can grow independently. */
type Dict = typeof en;

const en = {
  ...base,
  ...marketingCoreSections.en,
  ...marketingContentSections.en,
  ...authSections.en,
};

const ar: Dict = {
  ...baseAr,
  ...marketingCoreSections.ar,
  ...marketingContentSections.ar,
  ...authSections.ar,
};

const he: Dict = {
  ...baseHe,
  ...marketingCoreSections.he,
  ...marketingContentSections.he,
  ...authSections.he,
};

const dictionaries: Record<Lang, Dict> = { en, ar, he };

/** Exposed so tooling and tests can check that every language has every string translated. */
export const marketingDictionaries = dictionaries;

type I18nContextValue = {
  lang: Lang;
  dir: "ltr" | "rtl";
  setLang: (lang: Lang) => void;
  t: Dict;
};

const I18nContext = createContext<I18nContextValue | null>(null);

const STORAGE_KEY = "talimi-lang";

export function I18nProvider({ children }: { children: ReactNode }) {
  const [lang, setLangState] = useState<Lang>("en");

  useEffect(() => {
    const stored = (typeof window !== "undefined" &&
      window.localStorage.getItem(STORAGE_KEY)) as Lang | null;
    if (stored && dictionaries[stored]) setLangState(stored);
    // Administrator settings: numeric date order, and the language of a first-time visitor (never overrides a saved choice).
    fetchSiteSettings()
      .then((site) => {
        setEnglishDateLocale(englishDateLocale(site.localization?.date_format));
        // Only a genuine first visit: nothing saved, no signed-in account (its own language wins), and nobody changed the
        // language while the settings were loading.
        const savedNow = window.localStorage.getItem(STORAGE_KEY);
        const signedIn = !!window.localStorage.getItem("talimi.auth.token");
        if (!stored && !savedNow && !signedIn) {
          setLangState((current) =>
            current === "en" ? firstVisitLang(site.localization) : current,
          );
        }
      })
      .catch(() => {
        /* settings unavailable: built-in defaults stay */
      });
  }, []);

  const dir = LANGUAGES.find((l) => l.code === lang)?.dir ?? "ltr";

  useEffect(() => {
    if (typeof document !== "undefined") {
      document.documentElement.lang = lang;
      document.documentElement.dir = dir;
    }
  }, [lang, dir]);

  // Logging out forgets the language so the next visitor on this browser starts from the default.
  useEffect(() => {
    const reset = () => {
      try {
        window.localStorage.removeItem(STORAGE_KEY);
      } catch {
        /* storage unavailable */
      }
      setLangState("en");
    };
    window.addEventListener("talimi:logout", reset);
    return () => window.removeEventListener("talimi:logout", reset);
  }, []);

  const setLang = useCallback((next: Lang) => {
    setLangState(next);
    if (typeof window !== "undefined") window.localStorage.setItem(STORAGE_KEY, next);
  }, []);

  return (
    <I18nContext.Provider value={{ lang, dir, setLang, t: dictionaries[lang] }}>
      {children}
    </I18nContext.Provider>
  );
}

export function useI18n() {
  const ctx = useContext(I18nContext);
  if (!ctx) throw new Error("useI18n must be used within I18nProvider");
  return ctx;
}
