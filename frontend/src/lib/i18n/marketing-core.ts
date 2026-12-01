/**
 * Marketing-site translations for the "marketing-core" group of pages. One section per
 * page, English first, with Arabic and Hebrew typed against it so a missing key
 * is a compile error rather than an English string leaking into another locale.
 */
const en = {
  siteHeader: {
    close: "Close",
  },
  featuresPage: {
    title: "Everything you need to study smarter",
    subtitle:
      "A complete AI study workspace — from recording your first lecture to acing your exams.",
    items: [
      { title: "Lecture recording", desc: "Record live classes in real time with a single tap." },
      { title: "File upload", desc: "Upload audio or video recordings from any device." },
      { title: "AI summaries", desc: "Structured summaries with key points and highlights." },
      { title: "Summary editor", desc: "A rich editor to refine and organize your notes." },
      {
        title: "Highlight & ask AI",
        desc: "Select any text and ask the AI to explain or simplify.",
      },
      { title: "Flashcards", desc: "Auto-generate flashcards from any summary." },
      { title: "Quiz generation", desc: "Practice questions and knowledge checks in one click." },
      { title: "Glossary & tables", desc: "Key terms and study tables extracted automatically." },
      { title: "Course archive", desc: "Save and organize summaries neatly by course." },
      { title: "PDF export", desc: "Export polished summaries and study sets to PDF." },
      { title: "Community", desc: "Share materials and learn together with students." },
      { title: "Mentors & consultations", desc: "Find mentors and book short sessions." },
    ],
  },
  howItWorksPage: {
    subtitle: "A simple, repeatable flow that fits into any student's routine.",
    cta: "Try it free",
    items: [
      {
        title: "Record or upload lecture",
        desc: "Capture a live class or upload an existing recording. Talimi handles any length.",
      },
      {
        title: "AI transcribes & summarizes",
        desc: "In minutes, your lecture becomes a clean, structured summary with key points.",
      },
      {
        title: "Edit & organize notes",
        desc: "Refine your notes in the editor and file them by course.",
      },
      {
        title: "Generate study tools",
        desc: "Create flashcards, quizzes and a glossary automatically.",
      },
      {
        title: "Save, review & export",
        desc: "Study anytime and export a polished PDF whenever you need it.",
      },
    ],
  },
};

export type Sections = typeof en;

const ar: Sections = {
  siteHeader: {
    close: "إغلاق",
  },
  featuresPage: {
    title: "كل ما تحتاجه لتدرس بذكاء أكبر",
    subtitle:
      "مساحة دراسة متكاملة بالذكاء الاصطناعي — من تسجيل محاضرتك الأولى إلى التفوق في امتحاناتك.",
    items: [
      { title: "تسجيل المحاضرات", desc: "سجّل المحاضرات المباشرة فوريًا بضغطة واحدة." },
      { title: "رفع الملفات", desc: "ارفع تسجيلات صوتية أو مرئية من أي جهاز." },
      { title: "ملخصات بالذكاء الاصطناعي", desc: "ملخصات منظمة مع النقاط الرئيسية وأبرز المحتوى." },
      { title: "محرر الملخصات", desc: "محرر متقدم لتحسين ملاحظاتك وتنظيمها." },
      {
        title: "التظليل وسؤال الذكاء الاصطناعي",
        desc: "حدّد أي نص واطلب من الذكاء الاصطناعي شرحه أو تبسيطه.",
      },
      { title: "البطاقات التعليمية", desc: "أنشئ بطاقات تعليمية تلقائيًا من أي ملخص." },
      { title: "إنشاء الاختبارات", desc: "أسئلة تدريبية واختبارات معرفة بنقرة واحدة." },
      { title: "المسرد والجداول", desc: "المصطلحات الرئيسية وجداول الدراسة تُستخرج تلقائيًا." },
      { title: "أرشيف المساقات", desc: "احفظ الملخصات ونظّمها بدقة حسب المساق." },
      { title: "تصدير PDF", desc: "صدّر ملخصات ومجموعات دراسية أنيقة إلى PDF." },
      { title: "المجتمع", desc: "شارك المواد وتعلّم مع الطلاب معًا." },
      { title: "الموجهون والاستشارات", desc: "اعثر على موجهين واحجز جلسات قصيرة." },
    ],
  },
  howItWorksPage: {
    subtitle: "مسار بسيط ومتكرر يناسب روتين أي طالب.",
    cta: "جرّبه مجانًا",
    items: [
      {
        title: "سجّل المحاضرة أو ارفعها",
        desc: "التقط محاضرة مباشرة أو ارفع تسجيلاً موجودًا. يتعامل تلِلمي مع أي مدة.",
      },
      {
        title: "الذكاء الاصطناعي يفرّغ ويلخّص",
        desc: "خلال دقائق تتحول محاضرتك إلى ملخص نظيف ومنظم مع النقاط الرئيسية.",
      },
      { title: "حرّر ونظّم الملاحظات", desc: "حسّن ملاحظاتك في المحرر واحفظها حسب المساق." },
      {
        title: "أنشئ أدوات الدراسة",
        desc: "أنشئ بطاقات تعليمية واختبارات ومسرد مصطلحات تلقائيًا.",
      },
      { title: "احفظ وراجع وصدّر", desc: "ادرس في أي وقت وصدّر ملف PDF أنيق متى احتجت." },
    ],
  },
};

const he: Sections = {
  siteHeader: {
    close: "סגירה",
  },
  featuresPage: {
    title: "כל מה שצריך כדי ללמוד חכם יותר",
    subtitle: "מרחב למידה שלם מבוסס בינה מלאכותית — מהקלטת ההרצאה הראשונה ועד הצטיינות במבחנים.",
    items: [
      { title: "הקלטת הרצאות", desc: "הקליטו שיעורים חיים בזמן אמת בלחיצה אחת." },
      { title: "העלאת קבצים", desc: "העלו הקלטות אודיו או וידאו מכל מכשיר." },
      { title: "סיכומי בינה מלאכותית", desc: "סיכומים מובנים עם נקודות מפתח והדגשות." },
      { title: "עורך סיכומים", desc: "עורך עשיר לשכלול וארגון ההערות שלכם." },
      { title: "סימון ושאלה לבינה", desc: "סמנו כל טקסט ובקשו מהבינה להסביר או לפשט." },
      { title: "כרטיסיות", desc: "צרו כרטיסיות אוטומטית מכל סיכום." },
      { title: "יצירת מבחנים", desc: "שאלות תרגול ובדיקות ידע בלחיצה אחת." },
      { title: "מילון מונחים וטבלאות", desc: "מונחי מפתח וטבלאות לימוד מחולצים אוטומטית." },
      { title: "ארכיון קורסים", desc: "שמרו וארגנו סיכומים בצורה מסודרת לפי קורס." },
      { title: "ייצוא PDF", desc: "ייצאו סיכומים וערכות לימוד מלוטשים ל-PDF." },
      { title: "קהילה", desc: "שתפו חומרים ולמדו יחד עם סטודנטים." },
      { title: "מנטורים וייעוצים", desc: "מצאו מנטורים והזמינו מפגשים קצרים." },
    ],
  },
  howItWorksPage: {
    subtitle: "תהליך פשוט וחוזר שמשתלב בשגרה של כל סטודנט.",
    cta: "נסו בחינם",
    items: [
      {
        title: "הקליטו או העלו הרצאה",
        desc: "הקליטו שיעור חי או העלו הקלטה קיימת. Talimi מתמודדת עם כל אורך.",
      },
      {
        title: "הבינה מתמללת ומסכמת",
        desc: "תוך דקות ההרצאה שלכם הופכת לסיכום נקי ומובנה עם נקודות מפתח.",
      },
      { title: "ערכו וארגנו הערות", desc: "שכללו את ההערות בעורך ותייקו אותן לפי קורס." },
      { title: "צרו כלי לימוד", desc: "צרו כרטיסיות, מבחנים ומילון מונחים אוטומטית." },
      { title: "שמרו, חזרו וייצאו", desc: "למדו בכל עת וייצאו PDF מלוטש בכל פעם שתצטרכו." },
    ],
  },
};

export const marketingCoreSections = { en, ar, he };
