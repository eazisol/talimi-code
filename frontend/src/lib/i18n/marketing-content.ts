/**
 * Marketing-site translations for the "marketing-content" group of pages. One section per
 * page, English first, with Arabic and Hebrew typed against it so a missing key
 * is a compile error rather than an English string leaking into another locale.
 */
const en = {
  aboutPage: {
    eyebrow: "Our story",
    title: "Built by students, for students",
    subtitle:
      "Talimi started with a simple frustration: lectures are long, notes are messy, and studying takes forever. So we built the tool we wished we had.",
    mission:
      "Our mission is to make high-quality studying accessible to every student. By combining AI summaries, study tools, community and mentorship in one place, we help learners spend less time organizing and more time understanding.",
    values: [
      {
        title: "Clarity first",
        desc: "We remove clutter so students always know what to do next.",
      },
      {
        title: "Student-friendly",
        desc: "Designed to reduce stress and support every kind of learner.",
      },
      { title: "Learn together", desc: "Knowledge grows when shared — community is at our core." },
      { title: "Always improving", desc: "We ship fast and listen closely to our learners." },
    ],
    stats: {
      students: "Students",
      minutes: "Minutes summarized",
      universities: "Universities",
    },
  },
  contactPage: {
    sending: "Sending…",
    sent: "Thank you. Your message reached the Talimi team and we will reply by e-mail.",
    failed: "Your message could not be sent. Please try again in a moment.",
    title: "We'd love to hear from you",
    subtitle: "Have questions or need help getting started? Reach out and we'll respond quickly.",
    emailTitle: "Email us",
    supportTitle: "Support",
    supportDesc: "Visit our Help Center for quick answers.",
    demoTitle: "Book a demo",
    demoDesc: "See Talimi in action with our team.",
    nameLabel: "Name",
    namePlaceholder: "Your name",
    emailLabel: "Email",
    subjectLabel: "Subject",
    subjectPlaceholder: "How can we help?",
    messageLabel: "Message",
    messagePlaceholder: "Tell us more...",
    send: "Send message",
  },
  faqPage: {
    subtitle: "Can't find what you're looking for? Reach out and we'll help.",
    groups: [
      {
        title: "Recording & summaries",
        items: [
          {
            q: "How does recording work?",
            a: "Tap Start Recording and Talimi captures your lecture live. When you stop, it transcribes and summarizes automatically.",
          },
          {
            q: "What file types are supported?",
            a: "Common audio and video formats including MP3, M4A, WAV, MP4 and MOV.",
          },
          {
            q: "How do AI summaries work?",
            a: "Talimi transcribes your recording, then generates a structured summary with key points, highlighted terms and study tools.",
          },
        ],
      },
      {
        title: "Privacy & storage",
        items: [
          {
            q: "Are recordings stored?",
            a: "Recordings and summaries are stored securely in your account, encrypted, and accessible only to you unless you share them.",
          },
          {
            q: "Is my data private and secure?",
            a: "Yes. We use industry-standard encryption and never sell your data.",
          },
          {
            q: "Which languages are supported?",
            a: "Talimi supports many major languages for summaries, with more added regularly.",
          },
        ],
      },
      {
        title: "Pricing & mentors",
        items: [
          {
            q: "How does pricing work?",
            a: "You can start on the free plan. Any paid plans, their prices and billing options are listed on the Pricing page. Cancelling a subscription stops future renewals.",
          },
          {
            q: "How do mentors work?",
            a: "Browse mentors by field and university, view their profiles and book short consultations directly in the app.",
          },
        ],
      },
    ],
  },
  supportPage: {
    title: "How can we help?",
    searchPlaceholder: "Search help articles...",
    browseByCategory: "Browse by category",
    articleCount: "{count} articles",
    popularTitle: "Popular questions",
    categories: [
      "Recording & uploads",
      "AI summaries",
      "Billing & plans",
      "Community & mentors",
      "Privacy & security",
      "Account & settings",
    ],
    popular: [
      "How do I start my first recording?",
      "What file formats can I upload?",
      "How do I export a summary as PDF?",
      "How do I cancel or change my plan?",
      "How do I book a mentor session?",
    ],
  },
  blogPage: {
    title: "Learn how to study smarter",
    subtitle: "Tips, guides and product updates for the modern student.",
    allCategories: "All",
    loading: "Loading articles…",
    empty: "No articles published yet.",
    minRead: "{count} min read",
    minReadMore: "{count} min read →",
  },
  termsPage: {
    eyebrow: "Legal",
    title: "Terms of Service",
    subtitle: "Please read these terms carefully before using Talimi.",
    lastUpdated: "Last updated: {year}",
    sections: [
      {
        title: "1. Acceptance of terms",
        body: "By creating an account or using Talimi, you agree to be bound by these terms.",
      },
      {
        title: "2. Your account",
        body: "You are responsible for keeping your credentials safe and for all activity on your account.",
      },
      {
        title: "3. Content & recordings",
        body: "You retain ownership of the lectures, notes and materials you upload. You grant Talimi a limited license to process them so we can generate summaries, transcripts and study tools for you.",
      },
      {
        title: "4. Service providers",
        body: "Mentors, tutors and other service providers on Talimi are independent professionals. Talimi facilitates bookings and payments but is not a party to any consultation.",
      },
      {
        title: "5. Payments & refunds",
        body: "Subscription fees and session prices are shown before checkout. Refunds are handled on a case-by-case basis via support@talimi.app.",
      },
      {
        title: "6. Prohibited use",
        body: "You agree not to upload copyrighted material you don't own, harass other users, or use Talimi for anything unlawful.",
      },
      {
        title: "7. Changes to these terms",
        body: "We may update these terms from time to time. Continued use of Talimi after an update means you accept the new terms.",
      },
      { title: "8. Contact", body: "Questions about these terms? Email support@talimi.app." },
    ],
  },
  privacyPage: {
    eyebrow: "Legal",
    title: "Privacy Policy",
    subtitle: "This page is maintained by Talimi to explain how we handle your information.",
    lastUpdated: "Last updated: {year}",
    sections: [
      {
        title: "Information we collect",
        body: "Account details you provide (name, email, institution), lecture recordings and files you upload, and basic usage analytics.",
      },
      {
        title: "How we use your information",
        body: "To generate summaries, flashcards and quizzes for you; to connect you with service providers you choose to book; and to improve the product.",
      },
      {
        title: "Sharing",
        body: "We don't sell your data. We share it only with the AI processing and payment providers we need to deliver Talimi, and when the law requires it.",
      },
      {
        title: "Retention",
        body: "Recordings, transcripts and summaries live in your account until you delete them or close your account.",
      },
      {
        title: "Your rights",
        body: "You can access, export or delete your data at any time from Settings, or by writing to privacy@talimi.app.",
      },
      {
        title: "Security",
        body: "Data is encrypted in transit and at rest. Access is limited to Talimi staff who need it to operate the service.",
      },
      { title: "Contact", body: "Questions about your privacy? Email privacy@talimi.app." },
    ],
  },
};

export type Sections = typeof en;

const ar: Sections = {
  aboutPage: {
    eyebrow: "قصتنا",
    title: "صُنع بأيدي الطلاب، من أجل الطلاب",
    subtitle:
      "بدأ تلِلمي من إحباط بسيط: المحاضرات طويلة، والملاحظات مبعثرة، والدراسة تستغرق وقتًا لا ينتهي. فبنينا الأداة التي تمنّينا لو كانت بين أيدينا.",
    mission:
      "مهمتنا هي جعل الدراسة عالية الجودة في متناول كل طالب. وبجمع الملخصات الذكية وأدوات الدراسة والمجتمع والإرشاد في مكان واحد، نساعد المتعلمين على قضاء وقت أقل في التنظيم ووقت أكثر في الفهم.",
    values: [
      { title: "الوضوح أولًا", desc: "نزيل الفوضى ليعرف الطلاب دائمًا ما الخطوة التالية." },
      { title: "صديق للطلاب", desc: "مصمم لتقليل التوتر ودعم كل نمط من المتعلمين." },
      { title: "نتعلم معًا", desc: "المعرفة تنمو حين تُشارَك — والمجتمع في صميم عملنا." },
      { title: "تحسين مستمر", desc: "نطوّر بسرعة ونصغي جيدًا لمتعلمينا." },
    ],
    stats: {
      students: "طالب",
      minutes: "دقيقة ملخَّصة",
      universities: "جامعة",
    },
  },
  contactPage: {
    sending: "جارٍ الإرسال…",
    sent: "شكرًا لك. وصلت رسالتك إلى فريق Talimi وسنردّ عليك عبر البريد الإلكتروني.",
    failed: "تعذّر إرسال رسالتك. يرجى المحاولة مرة أخرى بعد قليل.",
    title: "يسعدنا أن نسمع منك",
    subtitle: "لديك أسئلة أو تحتاج مساعدة في البداية؟ تواصل معنا وسنرد بسرعة.",
    emailTitle: "راسلنا بالبريد",
    supportTitle: "الدعم",
    supportDesc: "زر مركز المساعدة للحصول على إجابات سريعة.",
    demoTitle: "احجز عرضًا توضيحيًا",
    demoDesc: "شاهد تلِلمي أثناء العمل مع فريقنا.",
    nameLabel: "الاسم",
    namePlaceholder: "اسمك",
    emailLabel: "البريد الإلكتروني",
    subjectLabel: "الموضوع",
    subjectPlaceholder: "كيف يمكننا المساعدة؟",
    messageLabel: "الرسالة",
    messagePlaceholder: "أخبرنا المزيد...",
    send: "إرسال الرسالة",
  },
  faqPage: {
    subtitle: "لم تجد ما تبحث عنه؟ تواصل معنا وسنساعدك.",
    groups: [
      {
        title: "التسجيل والملخصات",
        items: [
          {
            q: "كيف يعمل التسجيل؟",
            a: "اضغط بدء التسجيل ويلتقط تلِلمي محاضرتك مباشرة. وعند التوقف، يفرّغها ويلخّصها تلقائيًا.",
          },
          {
            q: "ما أنواع الملفات المدعومة؟",
            a: "صيغ الصوت والفيديو الشائعة مثل MP3 وM4A وWAV وMP4 وMOV.",
          },
          {
            q: "كيف تعمل الملخصات الذكية؟",
            a: "يفرّغ تلِلمي تسجيلك، ثم يُنشئ ملخصًا منظمًا يتضمن النقاط الرئيسية والمصطلحات المميزة وأدوات الدراسة.",
          },
        ],
      },
      {
        title: "الخصوصية والتخزين",
        items: [
          {
            q: "هل تُحفظ التسجيلات؟",
            a: "تُحفظ التسجيلات والملخصات بأمان في حسابك، مشفّرة، ولا يمكن الوصول إليها إلا أنت ما لم تشاركها.",
          },
          {
            q: "هل بياناتي خاصة وآمنة؟",
            a: "نعم. نستخدم تشفيرًا وفق معايير الصناعة ولا نبيع بياناتك أبدًا.",
          },
          {
            q: "ما اللغات المدعومة؟",
            a: "يدعم تلِلمي العديد من اللغات الرئيسية للملخصات، مع إضافة المزيد بانتظام.",
          },
        ],
      },
      {
        title: "الأسعار والموجهون",
        items: [
          {
            q: "كيف تعمل الأسعار؟",
            a: "يمكنك البدء بالخطة المجانية. تُعرض الخطط المدفوعة وأسعارها وخيارات الفوترة في صفحة الأسعار. يوقف إلغاء الاشتراك التجديد مستقبلًا.",
          },
          {
            q: "كيف يعمل الموجهون؟",
            a: "تصفّح الموجهين حسب التخصص والجامعة، واطّلع على ملفاتهم، واحجز استشارات قصيرة مباشرة داخل التطبيق.",
          },
        ],
      },
    ],
  },
  supportPage: {
    title: "كيف يمكننا مساعدتك؟",
    searchPlaceholder: "ابحث في مقالات المساعدة...",
    browseByCategory: "تصفّح حسب الفئة",
    articleCount: "{count} مقالة",
    popularTitle: "الأسئلة الأكثر شيوعًا",
    categories: [
      "التسجيل ورفع الملفات",
      "الملخصات الذكية",
      "الفوترة والخطط",
      "المجتمع والموجهون",
      "الخصوصية والأمان",
      "الحساب والإعدادات",
    ],
    popular: [
      "كيف أبدأ أول تسجيل لي؟",
      "ما صيغ الملفات التي يمكنني رفعها؟",
      "كيف أصدّر ملخصًا بصيغة PDF؟",
      "كيف ألغي خطتي أو أغيّرها؟",
      "كيف أحجز جلسة مع موجّه؟",
    ],
  },
  blogPage: {
    title: "تعلّم كيف تدرس بذكاء",
    subtitle: "نصائح وأدلة وتحديثات المنتج للطالب العصري.",
    allCategories: "الكل",
    loading: "جارٍ تحميل المقالات…",
    empty: "لا توجد مقالات منشورة بعد.",
    minRead: "{count} دقيقة قراءة",
    minReadMore: "{count} دقيقة قراءة ←",
  },
  termsPage: {
    eyebrow: "قانوني",
    title: "شروط الخدمة",
    subtitle: "يرجى قراءة هذه الشروط بعناية قبل استخدام تلِلمي.",
    lastUpdated: "آخر تحديث: {year}",
    sections: [
      {
        title: "1. قبول الشروط",
        body: "بإنشاء حساب أو باستخدام تلِلمي، فإنك توافق على الالتزام بهذه الشروط.",
      },
      {
        title: "2. حسابك",
        body: "أنت مسؤول عن الحفاظ على أمان بيانات دخولك وعن جميع الأنشطة التي تجري على حسابك.",
      },
      {
        title: "3. المحتوى والتسجيلات",
        body: "تحتفظ بملكية المحاضرات والملاحظات والمواد التي ترفعها. وتمنح تلِلمي ترخيصًا محدودًا لمعالجتها حتى نتمكن من إنشاء الملخصات والنصوص المفرّغة وأدوات الدراسة لك.",
      },
      {
        title: "4. مقدمو الخدمة",
        body: "الموجهون والمعلمون الخصوصيون وغيرهم من مقدمي الخدمة على تلِلمي هم مهنيون مستقلون. ويتولى تلِلمي تسهيل الحجوزات والمدفوعات لكنه ليس طرفًا في أي استشارة.",
      },
      {
        title: "5. المدفوعات والاستردادات",
        body: "تُعرض رسوم الاشتراك وأسعار الجلسات قبل إتمام الدفع. وتُعالَج طلبات الاسترداد حالةً بحالة عبر support@talimi.app.",
      },
      {
        title: "6. الاستخدام المحظور",
        body: "توافق على عدم رفع مواد محمية بحقوق نشر لا تملكها، أو مضايقة المستخدمين الآخرين، أو استخدام تلِلمي في أي غرض غير قانوني.",
      },
      {
        title: "7. تعديلات على هذه الشروط",
        body: "قد نحدّث هذه الشروط من وقت لآخر. واستمرارك في استخدام تلِلمي بعد أي تحديث يعني قبولك للشروط الجديدة.",
      },
      { title: "8. التواصل", body: "لديك أسئلة حول هذه الشروط؟ راسلنا على support@talimi.app." },
    ],
  },
  privacyPage: {
    eyebrow: "قانوني",
    title: "سياسة الخصوصية",
    subtitle: "تحتفظ تلِلمي بهذه الصفحة لتوضيح كيفية تعاملنا مع معلوماتك.",
    lastUpdated: "آخر تحديث: {year}",
    sections: [
      {
        title: "المعلومات التي نجمعها",
        body: "تفاصيل الحساب التي تقدّمها (الاسم والبريد الإلكتروني والمؤسسة التعليمية)، وتسجيلات المحاضرات والملفات التي ترفعها، وتحليلات الاستخدام الأساسية.",
      },
      {
        title: "كيف نستخدم معلوماتك",
        body: "لإنشاء الملخصات والبطاقات التعليمية والاختبارات لك؛ ولربطك بمقدمي الخدمة الذين تختار الحجز معهم؛ ولتحسين المنتج.",
      },
      {
        title: "المشاركة",
        body: "لا نبيع بياناتك. ولا نشاركها إلا مع مزوّدي معالجة الذكاء الاصطناعي ومزوّدي الدفع الذين نحتاجهم لتقديم تلِلمي، وعندما يقتضي القانون ذلك.",
      },
      {
        title: "الاحتفاظ بالبيانات",
        body: "تبقى التسجيلات والنصوص المفرّغة والملخصات في حسابك إلى أن تحذفها أو تغلق حسابك.",
      },
      {
        title: "حقوقك",
        body: "يمكنك الوصول إلى بياناتك أو تصديرها أو حذفها في أي وقت من الإعدادات، أو بمراسلتنا على privacy@talimi.app.",
      },
      {
        title: "الأمان",
        body: "تُشفَّر البيانات أثناء النقل وأثناء التخزين. والوصول إليها مقصور على موظفي تلِلمي الذين يحتاجون إليها لتشغيل الخدمة.",
      },
      { title: "التواصل", body: "لديك أسئلة حول خصوصيتك؟ راسلنا على privacy@talimi.app." },
    ],
  },
};

const he: Sections = {
  aboutPage: {
    eyebrow: "הסיפור שלנו",
    title: "נבנה בידי סטודנטים, עבור סטודנטים",
    subtitle:
      "Talimi התחילה מתסכול פשוט: ההרצאות ארוכות, הסיכומים מבולגנים והלמידה לוקחת נצח. אז בנינו את הכלי שהיינו רוצים שיהיה לנו.",
    mission:
      "המשימה שלנו היא להנגיש למידה איכותית לכל סטודנט. בשילוב של סיכומי בינה מלאכותית, כלי לימוד, קהילה וליווי מנטורים במקום אחד, אנחנו עוזרים ללומדים להשקיע פחות זמן בארגון ויותר זמן בהבנה.",
    values: [
      { title: "בהירות קודם כול", desc: "אנחנו מסירים עומס כדי שסטודנטים תמיד ידעו מה הצעד הבא." },
      { title: "ידידותי לסטודנטים", desc: "מעוצב כדי להפחית לחצו ולתמוך בכל סוג של לומד." },
      { title: "לומדים יחד", desc: "ידע גדל כשחולקים אותו — הקהילה היא הליבה שלנו." },
      { title: "משתפרים תמיד", desc: "אנחנו מפתחים מהר ומקשיבים היטב ללומדים שלנו." },
    ],
    stats: {
      students: "סטודנטים",
      minutes: "דקות שסוכמו",
      universities: "אוניברסיטאות",
    },
  },
  contactPage: {
    sending: "שולח…",
    sent: "תודה. ההודעה שלכם הגיעה לצוות Talimi ונשיב בדוא״ל.",
    failed: "לא ניתן היה לשלוח את ההודעה. נסו שוב בעוד רגע.",
    title: "נשמח לשמוע מכם",
    subtitle: "יש לכם שאלות או צריכים עזרה בהתחלה? פנו אלינו ונחזור אליכם במהירות.",
    emailTitle: "כתבו לנו במייל",
    supportTitle: "תמיכה",
    supportDesc: "בקרו במרכז העזרה לתשובות מהירות.",
    demoTitle: "קבעו הדגמה",
    demoDesc: "ראו את Talimi בפעולה עם הצוות שלנו.",
    nameLabel: "שם",
    namePlaceholder: "השם שלכם",
    emailLabel: "אימייל",
    subjectLabel: "נושא",
    subjectPlaceholder: "איך נוכל לעזור?",
    messageLabel: "הודעה",
    messagePlaceholder: "ספרו לנו עוד...",
    send: "שליחת הודעה",
  },
  faqPage: {
    subtitle: "לא מצאתם את מה שחיפשתם? פנו אלינו ונעזור.",
    groups: [
      {
        title: "הקלטה וסיכומים",
        items: [
          {
            q: "איך עובדת ההקלטה?",
            a: "לחצו על התחל הקלטה ו-Talimi תלכוד את ההרצאה שלכם בשידור חי. כשתעצרו, היא תתמלל ותסכם אוטומטית.",
          },
          {
            q: "אילו סוגי קבצים נתמכים?",
            a: "פורמטי אודיו ווידאו נפוצים כולל MP3, M4A, WAV, MP4 ו-MOV.",
          },
          {
            q: "איך עובדים סיכומי הבינה המלאכותית?",
            a: "Talimi מתמללת את ההקלטה שלכם, ואז יוצרת סיכום מובנה עם נקודות מפתח, מונחים מודגשים וכלי לימוד.",
          },
        ],
      },
      {
        title: "פרטיות ואחסון",
        items: [
          {
            q: "האם ההקלטות נשמרות?",
            a: "הקלטות וסיכומים נשמרים באופן מאובטח בחשבון שלכם, מוצפנים ונגישים רק לכם אלא אם תשתפו אותם.",
          },
          {
            q: "האם המידע שלי פרטי ומאובטח?",
            a: "כן. אנחנו משתמשים בהצפנה בתקן התעשייה ולעולם לא מוכרים את המידע שלכם.",
          },
          {
            q: "אילו שפות נתמכות?",
            a: "Talimi תומכת בשפות מרכזיות רבות לסיכומים, ועוד נוספות באופן קבוע.",
          },
        ],
      },
      {
        title: "תמחור ומנטורים",
        items: [
          {
            q: "איך עובד התמחור?",
            a: "אפשר להתחיל בתוכנית החינמית. תוכניות בתשלום, מחיריהן ואפשרויות החיוב מופיעים בעמוד התמחור. ביטול מנוי עוצר חידושים עתידיים.",
          },
          {
            q: "איך עובדים המנטורים?",
            a: "עיינו במנטורים לפי תחום ואוניברסיטה, צפו בפרופילים שלהם והזמינו ייעוצים קצרים ישירות באפליקציה.",
          },
        ],
      },
    ],
  },
  supportPage: {
    title: "איך נוכל לעזור?",
    searchPlaceholder: "חיפוש במאמרי עזרה...",
    browseByCategory: "עיון לפי קטגוריה",
    articleCount: "{count} מאמרים",
    popularTitle: "השאלות הנפוצות ביותר",
    categories: [
      "הקלטה והעלאות",
      "סיכומי בינה מלאכותית",
      "חיוב ותוכניות",
      "קהילה ומנטורים",
      "פרטיות ואבטחה",
      "חשבון והגדרות",
    ],
    popular: [
      "איך מתחילים את ההקלטה הראשונה?",
      "אילו פורמטי קבצים אפשר להעלות?",
      "איך מייצאים סיכום כ-PDF?",
      "איך מבטלים או משנים תוכנית?",
      "איך מזמינים מפגש עם מנטור?",
    ],
  },
  blogPage: {
    title: "למדו איך ללמוד חכם יותר",
    subtitle: "טיפים, מדריכים ועדכוני מוצר לסטודנט המודרני.",
    allCategories: "הכול",
    loading: "טוען מאמרים…",
    empty: "עדיין לא פורסמו מאמרים.",
    minRead: "{count} דקות קריאה",
    minReadMore: "{count} דקות קריאה ←",
  },
  termsPage: {
    eyebrow: "משפטי",
    title: "תנאי השימוש",
    subtitle: "אנא קראו את התנאים האלה בעיון לפני השימוש ב-Talimi.",
    lastUpdated: "עודכן לאחרונה: {year}",
    sections: [
      {
        title: "1. קבלת התנאים",
        body: "ביצירת חשבון או בשימוש ב-Talimi, אתם מסכימים להיות כפופים לתנאים אלה.",
      },
      {
        title: "2. החשבון שלכם",
        body: "אתם אחראים לשמירה על אבטחת פרטי הכניסה שלכם ועל כל פעילות בחשבונכם.",
      },
      {
        title: "3. תוכן והקלטות",
        body: "אתם שומרים על הבעלות בהרצאות, בהערות ובחומרים שאתם מעלים. אתם מעניקים ל-Talimi רישיון מוגבל לעבד אותם כדי שנוכל להפיק עבורכם סיכומים, תמלולים וכלי לימוד.",
      },
      {
        title: "4. נותני שירות",
        body: "מנטורים, מורים פרטיים ונותני שירות אחרים ב-Talimi הם אנשי מקצוע עצמאיים. Talimi מסייעת בהזמנות ובתשלומים אך אינה צד לאף ייעוץ.",
      },
      {
        title: "5. תשלומים והחזרים",
        body: "דמי המנוי ומחירי המפגשים מוצגים לפני התשלום. החזרים מטופלים לגופו של כל מקרה דרך support@talimi.app.",
      },
      {
        title: "6. שימוש אסור",
        body: "אתם מסכימים שלא להעלות חומרים המוגנים בזכויות יוצרים שאינם בבעלותכם, שלא להטריד משתמשים אחרים ושלא להשתמש ב-Talimi לכל מטרה בלתי חוקית.",
      },
      {
        title: "7. שינויים בתנאים אלה",
        body: "אנו עשויים לעדכן תנאים אלה מעת לעת. המשך השימוש ב-Talimi לאחר עדכון מהווה הסכמה לתנאים החדשים.",
      },
      { title: "8. יצירת קשר", body: "שאלות בנוגע לתנאים אלה? כתבו ל-support@talimi.app." },
    ],
  },
  privacyPage: {
    eyebrow: "משפטי",
    title: "מדיניות פרטיות",
    subtitle: "עמוד זה מתוחזק על ידי Talimi כדי להסביר כיצד אנו מטפלים במידע שלכם.",
    lastUpdated: "עודכן לאחרונה: {year}",
    sections: [
      {
        title: "המידע שאנו אוספים",
        body: "פרטי החשבון שאתם מספקים (שם, אימייל, מוסד לימודים), הקלטות הרצאות וקבצים שאתם מעלים, ונתוני שימוש בסיסיים.",
      },
      {
        title: "כיצד אנו משתמשים במידע שלכם",
        body: "כדי להפיק עבורכם סיכומים, כרטיסיות ומבחנים; כדי לחבר אתכם למספקי השירות שתבחרו להזמין; וכדי לשפר את המוצר.",
      },
      {
        title: "שיתוף",
        body: "אנחנו לא מוכרים את המידע שלכם. אנו משתפים אותו רק עם ספקי עיבוד הבינה המלאכותית וספקי התשלומים הדרושים לנו כדי לספק את Talimi, וכאשר החוק מחייב זאת.",
      },
      {
        title: "שמירת מידע",
        body: "הקלטות, תמלולים וסיכומים נשמרים בחשבונכם עד שתמחקו אותם או תסגרו את החשבון.",
      },
      {
        title: "הזכויות שלכם",
        body: "תוכלו לגשת למידע שלכם, לייצא אותו או למחוק אותו בכל עת מתוך ההגדרות, או בפנייה לכתובת privacy@talimi.app.",
      },
      {
        title: "אבטחה",
        body: "המידע מוצפן במעבר ובמנוחה. הגישה מוגבלת לעובדי Talimi הזקוקים לה לצורך הפעלת השירות.",
      },
      { title: "יצירת קשר", body: "שאלות בנוגע לפרטיות שלכם? כתבו ל-privacy@talimi.app." },
    ],
  },
};

export const marketingContentSections = { en, ar, he };
