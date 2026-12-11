/**
 * Arabic and Hebrew labels, help texts and option names for Admin > Platform Settings. The server registry holds the English
 * wording (and is the fallback), so a newly added setting is never blank. Native Arabic/Hebrew review is tracked separately.
 */
import type { Lang } from "@/lib/i18n";

type Text = { label: string; help: string };
type Pack = {
  settings: Record<string, Text>;
  options: Record<string, string>;
  langName: string[]; // [English, Arabic, Hebrew] spelled in this language
};

const ar: Pack = {
  langName: ["الإنجليزية", "العربية", "العبرية"],
  settings: {
    "plans.week_starts_on": {
      label: "بداية الأسبوع",
      help: "تتجدد حصة المحاضرات الأسبوعية عند الساعة 00:00 في هذا اليوم (بتوقيت المنصة). لا تُرحَّل المحاضرات غير المستخدمة.",
    },
    "plans.count_documents_in_quota": {
      label: "احتساب رفع ملفات PDF والنصوص ضمن الحصة الأسبوعية",
      help: "متوقف (موصى به): التسجيلات فقط تستهلك المحاضرات الأسبوعية. وتخضع المستندات لحد الاستخدام العادل المنفصل أدناه.",
    },
    "plans.access_after_cancel": {
      label: "الوصول بعد إلغاء الاشتراك",
      help: "يوقف الإلغاء التجديد المستقبلي دائمًا. هنا تحدّدون هل يستمر الوصول حتى نهاية الفترة المدفوعة أم يتوقف فورًا.",
    },
    "payments.offer_max_open": {
      label: "عدد العروض المفتوحة التي يمكن للمزوّد إرسالها في محادثة واحدة",
      help: "يمنع إغراق الطالب بالعروض. الموصى به: 3.",
    },
    "payments.offer_max_slots": {
      label: "عدد المواعيد في عرض حجز واحد",
      help: "أكبر عدد من الأوقات البديلة في عرض حجز واحد. الموصى به: 5.",
    },
    "payments.offer_max_amount": {
      label: "أكبر طلب دفع واحد (بوحدات الدولار/الشيكل)",
      help: "لا يمكن للمزوّد طلب أكثر من هذا المبلغ في طلب دفع واحد. الموصى به: 10000. لا تتغير الطلبات القائمة.",
    },
    "ai.dismissed_suppress_days": {
      label: "أيام إخفاء اقتراح المساعد بعد رفضه",
      help: "بعد أن يرفض الطالب اقتراحًا لا يكرره المساعد خلال هذه المدة. الموصى به: 14.",
    },
    "ai.assistant_horizon_days": {
      label: "كم يومًا للأمام ينظر المساعد",
      help: "ينظر المساعد في المواعيد النهائية والجلسات خلال هذا العدد من الأيام. الموصى به: 14.",
    },
    "payments.vat_rate_percent": {
      label: "نسبة ضريبة القيمة المضافة (%)",
      help: "أكّدها العميل: 18%.",
    },
    "payments.vat_mode": {
      label: "هل تشمل الأسعار المعروضة الضريبة؟",
      help: "شاملة: السعر الذي يراه المشتري يتضمن الضريبة. مضافة: تُضاف الضريبة فوق السعر عند الدفع.",
    },
    "payments.vat_on_processing_fee": {
      label: "احتساب الضريبة على رسوم معالجة الدفع",
      help: "استشيروا المحاسب. متوقف حتى التحقق.",
    },
    "payments.processing_fee_percent": {
      label: "رسوم معالجة الدفع (%)",
      help: "رسوم بوابة الدفع التي يتحملها المشتري. اتركوها 0 حتى اعتماد بوابة وجدول رسومها.",
    },
    "payments.processing_fee_fixed_minor": {
      label: "رسوم معالجة ثابتة لكل دفعة (أصغر وحدة، مثل السنت)",
      help: "اتركوها 0 حتى اعتماد جدول رسوم البوابة.",
    },
    "payments.currencies": {
      label: "العملات التي يمكن للمشتري الدفع بها",
      help: "أكّدها العميل: الدولار الأمريكي والشيكل.",
    },
    "payments.chat_package_max_messages": {
      label: "أكبر باقة رسائل يمكن للمزوّد عرضها",
      help: "الحد الأعلى لعدد الرسائل في عرض باقة واحد.",
    },
    "payments.default_currency": {
      label: "العملة الافتراضية",
      help: "تظهر أولًا عندما لا يختار المشتري عملة. يجب أن تكون إحدى العملات المدعومة.",
    },
    "payments.commission_base": {
      label: "الأساس الذي تُحسب عليه عمولة المنصة",
      help: "دون الضريبة: تُؤخذ النسبة من السعر قبل الضريبة (موصى به). السعر المعروض: تُؤخذ من السعر الكامل الذي يراه المشتري.",
    },
    "payments.vat_on_commission": {
      label: "إضافة الضريبة على عمولة تعليمي",
      help: "تُظهر الضريبة على مبلغ العمولة في كشف المزوّد. لا تغيّر أبدًا ما يدفعه المشتري. متوقف حتى يتحقق المحاسب.",
    },
    "payments.stripe_live_allowed": {
      label: "السماح بمدفوعات Stripe الحقيقية",
      help: "متوقف (مطلوب حتى يوافق المالك). وهو متوقف يُرفض مفتاح Stripe الحقيقي ولا تعمل إلا مدفوعات وضع الاختبار. فعّله فقط بعد التحقق التجاري من Stripe وقرار من المالك.",
    },
    "payments.stripe_intervals": {
      label: "فترات الفوترة التي يمكن للمشتري اختيارها",
      help: "شهري و/أو سنوي. يستخدم السعر السنوي خصم كل خطة السنوي. تحتفظ الاشتراكات القائمة بفترتها وسعرها المتفق عليهما.",
    },
    "payments.stripe_upgrade_proration": {
      label: "ترقية الاشتراك في منتصف الفترة",
      help: "احتساب تناسبي: يدفع المشتري الفرق فقط عن بقية الفترة. بدون: يبدأ السعر الجديد عند التجديد القادم.",
    },
    "payments.stripe_downgrade_timing": {
      label: "تخفيض الاشتراك",
      help: "في نهاية الفترة المدفوعة (موصى به، لا يُسترد شيء) أو فورًا دون استرداد.",
    },
    "payments.stripe_session_payments": {
      label: "يمكن للطلاب الدفع بالبطاقة مقابل جلسات المزوّدين",
      help: "عند الإيقاف تبقى حجوزات الجلسات غير مدفوعة داخل المنصة. الجلسات المجانية لا تحتاج دفعًا.",
    },
    "payments.stripe_chat_packages": {
      label: "يمكن للطلاب دفع عروض الدفع المقبولة في المحادثة بالبطاقة",
      help: "عند الإيقاف لا يمكن دفع العرض المقبول عبر الإنترنت. تُسجَّل الحزمة المدفوعة كمدفوعة فقط: لا تُحتسب الرسائل ولا تُقيَّد تلقائيًا إلى أن يؤكد العميل قاعدة الاحتساب.",
    },
    "payments.stripe_provider_plans": {
      label: "يمكن للمزوّدين دفع خطة المزوّد بالبطاقة",
      help: "يمكن للمزوّدين فقط شراء الخطط المخصصة للمزوّدين (ولا يشتريها الطلاب). تأتي الأسعار من الخطة ولا تُختلق أي أسعار. الدفع يفعّل خطة المزوّد وتنتهي بانتهاء الاشتراك.",
    },
    "payments.stripe_session_currency": {
      label: "عملة أسعار جلسات المزوّدين",
      help: "تُحفظ أسعار الجلسات كمبالغ دون عملة. تستخدم المدفوعات بالبطاقة هذه العملة. الموصى به: الدولار، كما تُعرض الأسعار اليوم. يُرجى التأكيد مع العميل.",
    },
    "payments.stripe_checkout_expiry": {
      label: "دقائق بقاء صفحة الدفع مفتوحة",
      help: "بعد هذه المدة ينتهي الدفع غير المكتمل ويمكن للمشتري المحاولة مجددًا. تسمح Stripe من 30 إلى 1440 دقيقة. الموصى به: 60.",
    },
    "payments.payout_hold_days": {
      label: "أيام احتجاز أرباح المزوّد قبل أن تصبح متاحة",
      help: "تغطي مدة الاسترداد. الموصى به: 7، مثل مدة استرداد المشتري. تنطبق على الأرباح الجديدة فقط.",
    },
    "payments.payouts_enabled": {
      label: "دفع المزوّدين تلقائيًا",
      help: "متوقف. تُسجَّل أرباح المزوّدين في دفتر حسابات فقط. الدفعات الحقيقية تحتاج Stripe Connect وأهلية البلد وقرار المالك.",
    },
    "payments.invoice_prefix": {
      label: "بادئة رقم الفاتورة",
      help: "أحرف وأرقام فقط حتى 8. لا تتغير أرقام الفواتير القائمة. اسأل المحاسب قبل تغييرها في منتصف السنة.",
    },
    "payments.rounding": {
      label: "تقريب كل مبلغ",
      help: "كيف يُقرَّب كسر أصغر وحدة نقدية. يُقرَّب كل مكوّن مرة واحدة ليكون المجموع صحيحًا دائمًا.",
    },
    "payments.fx_source": {
      label: "مصدر سعر الصرف",
      help: "من أين يأتي سعر الدولار/الشيكل. يُحفظ السعر المستخدم مع كل معاملة. لا يحدث تحويل حتى يوفّر مزوّد الدفع سعرًا.",
    },
    "payments.fx_lock": {
      label: "متى يُثبَّت سعر الصرف",
      help: "اللحظة التي لا يتغير بعدها سعر الصرف للعملية.",
    },
    "payments.fx_fixed_rate": {
      label: "سعر ثابت: شيكل لكل 1 دولار",
      help: "يُستخدم فقط عندما يكون المصدر «سعر ثابت». القيمة 0 تعني غير محدد.",
    },
    "refunds.provider_cancel_full_refund": {
      label: "إلغاء المزوّد للجلسة: استرداد كامل للمشتري",
      help: "موصى به: مفعّل. إذا أُوقف، يذهب إلغاء المزوّد إلى المراجعة اليدوية.",
    },
    "refunds.completed_session": {
      label: "جلسة عُقدت بالفعل",
      help: "لا استرداد اعتيادي افتراضيًا. تبقى حقوق المستهلك القانونية وقواعد النزاعات سارية ويتولاها المسؤول.",
    },
    "refunds.window_days": {
      label: "عدد الأيام التي يمكن للمشتري فيها طلب الاسترداد",
      help: "تُحسب من تاريخ الدفع. لا تنطبق عند إلغاء المزوّد.",
    },
    "refunds.commission_reversal": {
      label: "العمولة عند الاسترداد",
      help: "نسبيًا: تعيد تعليمي من عمولتها النسبة نفسها التي يُستردّ بها من السعر.",
    },
    "refunds.processing_fee": {
      label: "رسوم معالجة الدفع عند الاسترداد",
      help: "هل يستعيد المشتري رسوم المعالجة أيضًا. عادةً تحتفظ بها بوابات الدفع.",
    },
    "refunds.chat_package": {
      label: "باقات رسائل المحادثة",
      help: "لأن الرسائل لا تُحتسب تلقائيًا، فالقاعدة الموصى بها هي مراجعة يدوية من المسؤول.",
    },
    "students.minimum_age": {
      label: "الحد الأدنى للعمر للتسجيل",
      help: "على الحسابات الجديدة تأكيد أن عمرها لا يقل عن هذا الحد. الموصى به: 18. راجعوا واجبات الحماية والقانون قبل خفضه.",
    },
    "providers.rate_chat_meetings": {
      label: "السماح بالتقييم بعد اجتماعات Zoom التي تبدأ من المحادثة (دون حجز)",
      help: "متوقف (موصى به): تُقيَّم الجلسات المحجوزة والمكتملة فقط. عند التفعيل يمكن للطالب تقييم اجتماع محادثة فقط إذا انضم الطرفان وكان الاجتماع مكتملًا ولم يُقيَّم من قبل.",
    },
    "ai.sensitive_filters_enabled": {
      label: "السماح بالتفضيلات الحساسة للمزوّد (مثل الجنس) فقط عندما يطلبها الطالب",
      help: "عند التفعيل قد يطبّق المساعد طلب الطالب الصريح، مستخدمًا فقط بيانات قدّمها المزوّد طوعًا ووافق عليها. لا تُستنتج أبدًا من الأسماء أو الصور أو تخمين الذكاء الاصطناعي، ولا تُعرض علنًا، ولا تُستخدم للترتيب أو الاستبعاد تلقائيًا. أبقوه متوقفًا حتى انتهاء مراجعة الخصوصية.",
    },
    "localization.timezone": {
      label: "المنطقة الزمنية للمنصة",
      help: "تُستخدم للتقويم وتجديد حصة المحاضرات الأسبوعية.",
    },
    "localization.brand_name_en": {
      label: "اسم العلامة التجارية بالإنجليزية",
      help: "يظهر بجانب الشعار وفي عنوان المتصفح. تهجئة واحدة في كل مكان.",
    },
    "localization.brand_name_ar": {
      label: "اسم العلامة التجارية بالعربية",
      help: "الكتابة العربية للاسم بجانب الشعار للزوار العرب.",
    },
    "localization.brand_name_he": {
      label: "اسم العلامة التجارية بالعبرية",
      help: "الكتابة العبرية للاسم بجانب الشعار للزوار الناطقين بالعبرية.",
    },
    "localization.default_language_mode": {
      label: "اللغة التي يراها الزائر لأول مرة",
      help: "لغة المتصفح: العربية أو العبرية أو الإنجليزية إذا استخدمها المتصفح، وإلا الإنجليزية. الزائر الذي يختار لغة يحتفظ بها.",
    },
    "localization.date_format": {
      label: "صيغة التاريخ الرقمي (الصفحات الإنجليزية)",
      help: "كيف تُكتب التواريخ الرقمية للزوار الإنجليز. تحتفظ العربية والعبرية بترتيب يوم/شهر/سنة.",
    },
    "localization.currency_symbol_position": {
      label: "موضع رمز العملة",
      help: "قبل الرقم ($25) أو بعده (25 $). ينطبق على الأسعار في صفحة الأسعار العامة.",
    },
    "communication.support_email": {
      label: "عنوان البريد الإلكتروني للدعم",
      help: "عنوان التواصل مع الفريق. تُرسل رسائل نموذج التواصل إليه عندما لا يملك تكامل البريد مستلمًا خاصًا به، وتُحفظ دائمًا في صندوق المسؤول. اتركوه فارغًا إن لم يتوفر عنوان.",
    },
    "communication.email_categories": {
      label: "رسائل الإشعارات التي ترسلها تعليمي",
      help: "ألغوا تحديد نوع لإيقاف رسائله للجميع. لا تتأثر الإشعارات داخل التطبيق، ويمكن لكل شخص إيقاف الأنواع لنفسه.",
    },
    "communication.whatsapp_max_messages_per_summary": {
      label: "أكبر عدد من رسائل واتساب في ملخص واحد",
      help: "يستخدم الملخص هذا العدد كحد أقصى من أحدث الرسائل في التواريخ المختارة، وتُترك الأقدم. رقم أقل يعني استهلاك ذكاء اصطناعي أقل.",
    },
    "communication.whatsapp_max_days": {
      label: "أطول مدى زمني لملخص واتساب (أيام)",
      help: "لا يمكن للطلاب طلب ملخص لفترة أطول من هذا الحد.",
    },
  },
  options: {
    "plans.week_starts_on:sunday": "الأحد",
    "plans.week_starts_on:monday": "الاثنين",
    "plans.week_starts_on:saturday": "السبت",
    "plans.access_after_cancel:until_period_end": "حتى نهاية الفترة المدفوعة",
    "plans.access_after_cancel:immediate": "فورًا",
    "payments.vat_mode:inclusive": "الأسعار تشمل الضريبة",
    "payments.vat_mode:exclusive": "تُضاف الضريبة فوق السعر",
    "payments.currencies:USD": "الدولار الأمريكي (USD)",
    "payments.currencies:ILS": "الشيكل الإسرائيلي (ILS)",
    "payments.default_currency:USD": "الدولار الأمريكي (USD)",
    "payments.default_currency:ILS": "الشيكل الإسرائيلي (ILS)",
    "payments.commission_base:net_of_vat": "السعر دون الضريبة",
    "payments.commission_base:shown_price": "السعر الكامل المعروض",
    "payments.stripe_intervals:monthly": "شهري",
    "payments.stripe_intervals:yearly": "سنوي",
    "payments.stripe_upgrade_proration:create_prorations": "احتساب الفرق تناسبيًا",
    "payments.stripe_upgrade_proration:none": "السعر الجديد من التجديد القادم",
    "payments.stripe_downgrade_timing:period_end": "في نهاية الفترة المدفوعة",
    "payments.stripe_downgrade_timing:immediate": "فورًا (دون استرداد)",
    "payments.stripe_session_currency:USD": "الدولار الأمريكي (USD)",
    "payments.stripe_session_currency:ILS": "الشيكل الإسرائيلي (ILS)",
    "payments.rounding:half_up": "التقريب للأعلى عند النصف (المعتاد)",
    "payments.rounding:down": "دائمًا للأسفل",
    "payments.rounding:up": "دائمًا للأعلى",
    "payments.fx_source:provider_rate_at_payment": "سعر مزوّد الدفع وقت الدفع",
    "payments.fx_source:bank_of_israel_daily": "السعر اليومي لبنك إسرائيل",
    "payments.fx_source:fixed_admin_rate": "سعر ثابت يحدده المسؤول",
    "payments.fx_lock:at_checkout": "عند بدء الدفع",
    "payments.fx_lock:at_payment": "عند إتمام الدفع",
    "payments.fx_lock:at_payout": "عند دفع مستحقات المزوّد",
    "refunds.completed_session:none": "لا استرداد اعتيادي",
    "refunds.completed_session:manual_review": "مراجعة كل طلب يدويًا",
    "refunds.commission_reversal:proportional": "إعادة نسبية",
    "refunds.commission_reversal:full": "إعادتها كاملة",
    "refunds.commission_reversal:none": "الاحتفاظ بها",
    "refunds.processing_fee:not_refunded": "لا تُسترد",
    "refunds.processing_fee:refunded": "تُسترد",
    "refunds.chat_package:none": "لا استرداد",
    "refunds.chat_package:unused_proportional": "استرداد الجزء غير المستخدم",
    "refunds.chat_package:manual_review": "مراجعة يدوية",
    "localization.default_language_mode:browser": "اتباع لغة المتصفح",
    "localization.default_language_mode:en": "الإنجليزية دائمًا",
    "localization.default_language_mode:ar": "العربية دائمًا",
    "localization.default_language_mode:he": "العبرية دائمًا",
    "localization.date_format:dmy": "31/12/2026 (يوم/شهر/سنة)",
    "localization.date_format:ymd": "2026-12-31 (سنة-شهر-يوم)",
    "localization.date_format:mdy": "12/31/2026 (شهر/يوم/سنة)",
    "localization.currency_symbol_position:before": "قبل المبلغ",
    "localization.currency_symbol_position:after": "بعد المبلغ",
    "communication.email_categories:summaries": "جاهزية ملخصات المحاضرات",
    "communication.email_categories:sessions": "الحجوزات والجلسات والاجتماعات",
    "communication.email_categories:messages": "الرسائل والعروض",
    "communication.email_categories:community": "نقاشات المجتمع",
    "communication.email_categories:account": "الحساب وإشعارات أخرى",
    "localization.timezone:Asia/Jerusalem": "إسرائيل (Asia/Jerusalem)",
    "localization.timezone:UTC": "UTC",
    "localization.timezone:Europe/London": "لندن",
    "localization.timezone:Asia/Dubai": "دبي",
  },
};

const he: Pack = {
  langName: ["אנגלית", "ערבית", "עברית"],
  settings: {
    "plans.week_starts_on": {
      label: "תחילת השבוע",
      help: "מכסת ההרצאות השבועית מתחדשת ב-00:00 ביום זה (לפי אזור הזמן של הפלטפורמה). הרצאות שלא נוצלו אינן עוברות הלאה.",
    },
    "plans.count_documents_in_quota": {
      label: "לספור העלאות PDF וטקסט במכסת ההרצאות השבועית",
      help: "כבוי (מומלץ): רק הקלטות משתמשות בהרצאות השבועיות. מסמכים מוגנים במגבלת שימוש הוגן נפרדת למטה.",
    },
    "plans.access_after_cancel": {
      label: "גישה לאחר ביטול מנוי",
      help: "ביטול תמיד עוצר חידוש עתידי. כאן קובעים אם הגישה נמשכת עד סוף התקופה ששולמה או נעצרת מיד.",
    },
    "payments.offer_max_open": {
      label: "הצעות פתוחות שנותן שירות רשאי לשלוח בשיחה אחת",
      help: "מונע הצפת סטודנט בהצעות. מומלץ: 3.",
    },
    "payments.offer_max_slots": {
      label: "מספר מועדים בהצעת הזמנה אחת",
      help: "המספר הגדול ביותר של זמנים חלופיים בהצעת הזמנה אחת. מומלץ: 5.",
    },
    "payments.offer_max_amount": {
      label: "בקשת התשלום הבודדת הגדולה ביותר (ביחידות דולר/שקל)",
      help: "נותן שירות לא יכול לבקש יותר מסכום זה בבקשת תשלום אחת. מומלץ: 10000. בקשות קיימות אינן משתנות.",
    },
    "ai.dismissed_suppress_days": {
      label: "ימים שבהם הצעת עוזר שנדחתה נשארת מוסתרת",
      help: "אחרי שסטודנט דוחה הצעה, העוזר לא חוזר עליה במשך מספר הימים הזה. מומלץ: 14.",
    },
    "ai.assistant_horizon_days": {
      label: "כמה ימים קדימה העוזר מסתכל",
      help: "העוזר שוקל מועדים ומפגשים בתוך מספר הימים הזה. מומלץ: 14.",
    },
    "payments.vat_rate_percent": { label: "שיעור מע״מ (%)", help: "אושר על ידי הלקוח: 18%." },
    "payments.vat_mode": {
      label: "האם המחירים המוצגים כוללים מע״מ?",
      help: "כולל: המחיר שהקונה רואה כבר כולל מע״מ. נוסף: המע״מ מתווסף על המחיר בתשלום.",
    },
    "payments.vat_on_processing_fee": {
      label: "חיוב מע״מ על עמלת סליקה",
      help: "התייעצו עם רואה החשבון. כבוי עד אימות.",
    },
    "payments.processing_fee_percent": {
      label: "עמלת סליקה (%)",
      help: "עמלת שער התשלום שהקונה משלם. השאירו 0 עד לאישור שער וטבלת עמלות.",
    },
    "payments.processing_fee_fixed_minor": {
      label: "עמלת סליקה קבועה לכל תשלום (יחידה קטנה, למשל אגורות)",
      help: "השאירו 0 עד לאישור טבלת עמלות של השער.",
    },
    "payments.currencies": {
      label: "מטבעות שבהם הקונים יכולים לשלם",
      help: "אושר על ידי הלקוח: דולר אמריקאי ושקל.",
    },
    "payments.chat_package_max_messages": {
      label: "חבילת ההודעות הגדולה ביותר שנותן שירות רשאי להציע",
      help: "הגבול העליון למספר ההודעות בהצעת חבילה אחת.",
    },
    "payments.default_currency": {
      label: "מטבע ברירת מחדל",
      help: "מוצג ראשון כשהקונה לא בחר מטבע. חייב להיות אחד מהמטבעות הנתמכים.",
    },
    "payments.commission_base": {
      label: "על מה מחושבת עמלת הפלטפורמה",
      help: "ללא מע״מ: האחוז נלקח מהמחיר לפני מע״מ (מומלץ). המחיר המוצג: נלקח מהמחיר המלא שהקונה רואה.",
    },
    "payments.vat_on_commission": {
      label: "הוספת מע״מ על העמלה של תלימי",
      help: "מציג מע״מ על סכום העמלה בדף החשבון של נותן השירות. לעולם לא משנה את מה שהקונה משלם. כבוי עד שרואה החשבון מאמת.",
    },
    "payments.stripe_live_allowed": {
      label: "אפשר תשלומי Stripe אמיתיים",
      help: "כבוי (נדרש עד לאישור הבעלים). כל עוד כבוי, מפתח Stripe אמיתי נדחה ורק תשלומי מצב בדיקה עובדים. הפעילו רק לאחר אימות עסקי ב-Stripe והחלטת בעלים.",
    },
    "payments.stripe_intervals": {
      label: "תקופות חיוב שהקונה יכול לבחור",
      help: "חודשי ו/או שנתי. המחיר השנתי משתמש בהנחה השנתית של כל תוכנית. מנויים קיימים שומרים על התקופה והמחיר שהוסכמו.",
    },
    "payments.stripe_upgrade_proration": {
      label: "שדרוג מנוי באמצע התקופה",
      help: "חישוב יחסי: הקונה משלם רק את ההפרש לשאר התקופה. ללא: המחיר החדש מתחיל בחידוש הבא.",
    },
    "payments.stripe_downgrade_timing": {
      label: "הורדת מנוי",
      help: "בסוף התקופה ששולמה (מומלץ, לא מוחזר דבר) או מיד ללא החזר.",
    },
    "payments.stripe_session_payments": {
      label: "סטודנטים יכולים לשלם בכרטיס עבור מפגשי נותני שירות",
      help: "כשכבוי, הזמנות מפגשים נשארות ללא תשלום בפלטפורמה. מפגשים חינמיים אינם דורשים תשלום.",
    },
    "payments.stripe_chat_packages": {
      label: "סטודנטים יכולים לשלם בכרטיס על הצעות תשלום שאושרו בצ'אט",
      help: "כשכבוי, אי אפשר לשלם אונליין על הצעה שאושרה. חבילה ששולמה נרשמת כשולמה בלבד: הודעות אינן נספרות או מוגבלות אוטומטית עד שהלקוח יאשר את כלל הספירה.",
    },
    "payments.stripe_provider_plans": {
      label: "נותני שירות יכולים לשלם בכרטיס על תוכנית נותן שירות",
      help: "רק נותני שירות יכולים לרכוש תוכניות המיועדות להם (סטודנטים לא). המחירים נלקחים מהתוכנית ולא ממציאים מחירים. התשלום מפעיל את תוכנית נותן השירות והיא מסתיימת עם סיום המנוי.",
    },
    "payments.stripe_session_currency": {
      label: "מטבע מחירי מפגשי נותני השירות",
      help: "מחירי מפגשים נשמרים כסכומים ללא מטבע. תשלומי כרטיס משתמשים במטבע זה. מומלץ: דולר, כפי שהמחירים מוצגים היום. יש לאשר מול הלקוח.",
    },
    "payments.stripe_checkout_expiry": {
      label: "דקות שדף התשלום נשאר פתוח",
      help: "לאחר זמן זה תשלום שלא הושלם פג והקונה יכול לנסות שוב. Stripe מאפשרת 30 עד 1440 דקות. מומלץ: 60.",
    },
    "payments.payout_hold_days": {
      label: "ימים שבהם הכנסות נותן השירות מוחזקות לפני שהן זמינות",
      help: "מכסה את חלון ההחזר. מומלץ: 7, כמו חלון ההחזר של הקונה. חל על הכנסות חדשות בלבד.",
    },
    "payments.payouts_enabled": {
      label: "שלם לנותני שירות אוטומטית",
      help: "כבוי. הכנסות נותני השירות נרשמות בפנקס בלבד. תשלומים אמיתיים דורשים Stripe Connect, זכאות מדינה והחלטת בעלים.",
    },
    "payments.invoice_prefix": {
      label: "קידומת מספר חשבונית",
      help: "אותיות וספרות בלבד עד 8. מספרי חשבוניות קיימים אינם משתנים. התייעצו עם רואה החשבון לפני שינוי באמצע השנה.",
    },
    "payments.rounding": {
      label: "עיגול של כל סכום",
      help: "איך מעגלים שבר של יחידת המטבע הקטנה. כל רכיב מעוגל פעם אחת כדי שהסכום הכולל תמיד יסתדר.",
    },
    "payments.fx_source": {
      label: "מקור שער החליפין",
      help: "מאיפה מגיע שער דולר/שקל. השער שנעשה בו שימוש נשמר עם כל עסקה. אין המרה עד שספק תשלומים מספק שער.",
    },
    "payments.fx_lock": {
      label: "מתי שער החליפין ננעל",
      help: "הרגע שבו שער הרכישה כבר לא משתנה.",
    },
    "payments.fx_fixed_rate": {
      label: "שער קבוע: שקלים לכל 1 דולר",
      help: "משמש רק כשהמקור הוא ״שער קבוע״. 0 פירושו לא הוגדר.",
    },
    "refunds.provider_cancel_full_refund": {
      label: "נותן שירות מבטל מפגש: החזר מלא לקונה",
      help: "מומלץ: פעיל. אם כבוי, ביטול של נותן שירות עובר לבדיקה ידנית.",
    },
    "refunds.completed_session": {
      label: "מפגש שכבר התקיים",
      help: "אין החזר שגרתי כברירת מחדל. זכויות צרכן חוקיות וכללי מחלוקות עדיין חלים ומטופלים על ידי מנהל.",
    },
    "refunds.window_days": {
      label: "ימים שבהם הקונה יכול לבקש החזר",
      help: "נספרים מיום התשלום. לא חל כשנותן השירות מבטל.",
    },
    "refunds.commission_reversal": {
      label: "עמלה בהחזר",
      help: "יחסי: תלימי מחזירה מהעמלה שלה את אותו חלק שמוחזר מהמחיר.",
    },
    "refunds.processing_fee": {
      label: "עמלת סליקה בהחזר",
      help: "האם הקונה מקבל בחזרה גם את עמלת הסליקה. שערי תשלום בדרך כלל שומרים עליה.",
    },
    "refunds.chat_package": {
      label: "חבילות הודעות צ׳אט",
      help: "מכיוון שהודעות אינן נספרות אוטומטית, הכלל המומלץ הוא בדיקה ידנית של מנהל.",
    },
    "students.minimum_age": {
      label: "גיל מינימלי להרשמה",
      help: "חשבונות חדשים חייבים לאשר שהם בני הגיל הזה לפחות. מומלץ: 18. בדקו חובות הגנה וחוק לפני הפחתה.",
    },
    "providers.rate_chat_meetings": {
      label: "לאפשר דירוג אחרי פגישות Zoom שהתחילו מהצ׳אט (ללא הזמנה)",
      help: "כבוי (מומלץ): רק מפגשים שהוזמנו והושלמו ניתנים לדירוג. כשפעיל, סטודנט יכול לדרג פגישת צ׳אט רק אם שני הצדדים הצטרפו, הפגישה הושלמה ולא דורגה קודם.",
    },
    "ai.sensitive_filters_enabled": {
      label: "לאפשר העדפות רגישות של נותן שירות (כמו מגדר) רק כשסטודנט מבקש",
      help: "כשפעיל, העוזר רשאי להחיל בקשה מפורשת של סטודנט, תוך שימוש רק בפרטים שנותן השירות מסר מרצונו והסכים להם. לעולם לא מוסקים משמות, תמונות או ניחושי בינה מלאכותית, לא מוצגים בפומבי ולא משמשים לדירוג או הדרה אוטומטיים. השאירו כבוי עד סיום בדיקת הפרטיות.",
    },
    "localization.timezone": {
      label: "אזור הזמן של הפלטפורמה",
      help: "משמש ללוח השנה ולחידוש מכסת ההרצאות השבועית.",
    },
    "localization.brand_name_en": {
      label: "שם המותג באנגלית",
      help: "מוצג ליד הלוגו ובכותרת הדפדפן. איות אחד בכל מקום.",
    },
    "localization.brand_name_ar": {
      label: "שם המותג בערבית",
      help: "התעתיק הערבי ליד הלוגו עבור מבקרים דוברי ערבית.",
    },
    "localization.brand_name_he": {
      label: "שם המותג בעברית",
      help: "התעתיק העברי ליד הלוגו עבור מבקרים דוברי עברית.",
    },
    "localization.default_language_mode": {
      label: "השפה שמבקר חדש רואה",
      help: "שפת הדפדפן: ערבית, עברית או אנגלית כשהדפדפן משתמש באחת מהן, אחרת אנגלית. מבקר שבחר שפה שומר עליה.",
    },
    "localization.date_format": {
      label: "תבנית תאריך מספרית (עמודים באנגלית)",
      help: "איך נכתבים תאריכים מספריים למבקרים באנגלית. ערבית ועברית שומרות על סדר יום/חודש/שנה.",
    },
    "localization.currency_symbol_position": {
      label: "מיקום סמל המטבע",
      help: "לפני המספר ($25) או אחריו (25 $). חל על מחירים בעמוד התמחור הציבורי.",
    },
    "communication.support_email": {
      label: "כתובת דוא״ל לתמיכה",
      help: "איך אפשר לפנות לצוות. הודעות מטופס יצירת הקשר נשלחות לכאן כשלשילוב הדוא״ל אין נמען משלו, והן תמיד נשמרות בתיבת המנהל. השאירו ריק אם אין עדיין כתובת.",
    },
    "communication.email_categories": {
      label: "הודעות דוא״ל שתלימי שולחת",
      help: "בטלו סימון של סוג כדי להפסיק לשלוח את הודעותיו לכולם. התראות באפליקציה אינן מושפעות, וכל אדם עדיין יכול לכבות סוגים לעצמו.",
    },
    "communication.whatsapp_max_messages_per_summary": {
      label: "מספר ההודעות המרבי מוואטסאפ בסיכום אחד",
      help: "סיכום משתמש לכל היותר במספר הזה של ההודעות החדשות ביותר בתאריכים שנבחרו; ישנות יותר מושמטות. מספר נמוך יותר עולה פחות בשימוש בבינה מלאכותית.",
    },
    "communication.whatsapp_max_days": {
      label: "טווח התאריכים הארוך ביותר לסיכום וואטסאפ (ימים)",
      help: "סטודנטים לא יכולים לבקש סיכום לתקופה ארוכה מזו.",
    },
  },
  options: {
    "plans.week_starts_on:sunday": "ראשון",
    "plans.week_starts_on:monday": "שני",
    "plans.week_starts_on:saturday": "שבת",
    "plans.access_after_cancel:until_period_end": "עד סוף התקופה ששולמה",
    "plans.access_after_cancel:immediate": "מיד",
    "payments.vat_mode:inclusive": "המחירים כוללים מע״מ",
    "payments.vat_mode:exclusive": "המע״מ מתווסף על המחיר",
    "payments.currencies:USD": "דולר אמריקאי (USD)",
    "payments.currencies:ILS": "שקל חדש (ILS)",
    "payments.default_currency:USD": "דולר אמריקאי (USD)",
    "payments.default_currency:ILS": "שקל חדש (ILS)",
    "payments.commission_base:net_of_vat": "המחיר ללא מע״מ",
    "payments.commission_base:shown_price": "המחיר המלא המוצג",
    "payments.stripe_intervals:monthly": "חודשי",
    "payments.stripe_intervals:yearly": "שנתי",
    "payments.stripe_upgrade_proration:create_prorations": "חישוב יחסי של ההפרש",
    "payments.stripe_upgrade_proration:none": "המחיר החדש מהחידוש הבא",
    "payments.stripe_downgrade_timing:period_end": "בסוף התקופה ששולמה",
    "payments.stripe_downgrade_timing:immediate": "מיד (ללא החזר)",
    "payments.stripe_session_currency:USD": "דולר אמריקאי (USD)",
    "payments.stripe_session_currency:ILS": "שקל ישראלי (ILS)",
    "payments.rounding:half_up": "עיגול כלפי מעלה במחצית (רגיל)",
    "payments.rounding:down": "תמיד כלפי מטה",
    "payments.rounding:up": "תמיד כלפי מעלה",
    "payments.fx_source:provider_rate_at_payment": "שער ספק התשלומים בזמן התשלום",
    "payments.fx_source:bank_of_israel_daily": "השער היומי של בנק ישראל",
    "payments.fx_source:fixed_admin_rate": "שער קבוע שמנהל קבע",
    "payments.fx_lock:at_checkout": "כשהתשלום מתחיל",
    "payments.fx_lock:at_payment": "כשהתשלום מבוצע",
    "payments.fx_lock:at_payout": "כשנותן השירות מקבל תשלום",
    "refunds.completed_session:none": "אין החזר שגרתי",
    "refunds.completed_session:manual_review": "בדיקה ידנית של כל בקשה",
    "refunds.commission_reversal:proportional": "החזרה יחסית",
    "refunds.commission_reversal:full": "החזרה מלאה",
    "refunds.commission_reversal:none": "שמירה",
    "refunds.processing_fee:not_refunded": "לא מוחזרת",
    "refunds.processing_fee:refunded": "מוחזרת",
    "refunds.chat_package:none": "אין החזר",
    "refunds.chat_package:unused_proportional": "החזר החלק שלא נוצל",
    "refunds.chat_package:manual_review": "בדיקה ידנית",
    "localization.default_language_mode:browser": "לפי שפת הדפדפן",
    "localization.default_language_mode:en": "תמיד אנגלית",
    "localization.default_language_mode:ar": "תמיד ערבית",
    "localization.default_language_mode:he": "תמיד עברית",
    "localization.date_format:dmy": "31/12/2026 (יום/חודש/שנה)",
    "localization.date_format:ymd": "2026-12-31 (שנה-חודש-יום)",
    "localization.date_format:mdy": "12/31/2026 (חודש/יום/שנה)",
    "localization.currency_symbol_position:before": "לפני הסכום",
    "localization.currency_symbol_position:after": "אחרי הסכום",
    "communication.email_categories:summaries": "סיכומי הרצאות מוכנים",
    "communication.email_categories:sessions": "הזמנות, מפגשים ופגישות",
    "communication.email_categories:messages": "הודעות והצעות",
    "communication.email_categories:community": "דיונים בקהילה",
    "communication.email_categories:account": "החשבון והודעות אחרות",
    "localization.timezone:Asia/Jerusalem": "ישראל (Asia/Jerusalem)",
    "localization.timezone:UTC": "UTC",
    "localization.timezone:Europe/London": "לונדון",
    "localization.timezone:Asia/Dubai": "דובאי",
  },
};

const LANG_INDEX: Record<Lang, number> = { en: 0, ar: 1, he: 2 };

/** Per-language families (earnings labels, website text): the wording is generated from the language the field is for. */
function family(pack: Pack, key: string): Text | undefined {
  const m = key.match(
    /^(providers\.earnings_(pending|expected)_label|content\.(hero_subtitle|about_text|support_hours)|communication\.email_(greeting|footer))_(en|ar|he)$/,
  );
  if (!m) return undefined;
  const name = pack.langName[LANG_INDEX[m[m.length - 1] as Lang]];
  const isAr = pack === ar;
  if (m[2] === "pending")
    return isAr
      ? {
          label: `تسمية الأرباح للجلسات المكتملة غير المدفوعة بعد (${name})`,
          help: "تظهر في شاشة أرباح المزوّد. لا تُعرض المبالغ غير المدفوعة كأنها مستلمة.",
        }
      : {
          label: `תווית הכנסות למפגשים שהושלמו וטרם שולמו (${name})`,
          help: "מוצגת במסך ההכנסות של נותן השירות. סכומים שלא שולמו לעולם לא מוצגים כאילו התקבלו.",
        };
  if (m[2] === "expected")
    return isAr
      ? {
          label: `تسمية الأرباح للجلسات المقبولة القادمة (${name})`,
          help: "تظهر للجلسات المقبولة التي لم تُعقد ولم تُدفع بعد.",
        }
      : {
          label: `תווית הכנסות למפגשים עתידיים שאושרו (${name})`,
          help: "מוצגת למפגשים שאושרו אך טרם התקיימו או שולמו.",
        };
  if (m[4] === "greeting")
    return isAr
      ? {
          label: `تحية البريد الإلكتروني (${name})`,
          help: "السطر الأول في رسائل الإشعارات. يُستبدل {name} باسم المستلم؛ وإن لم يكن له اسم تُحذف التحية. اتركوه فارغًا لاستخدام النص الموصى به.",
        }
      : {
          label: `ברכת הדוא״ל (${name})`,
          help: "השורה הראשונה בהודעות ההתראה. {name} מוחלף בשם הנמען; אם אין לו שם הברכה מושמטת. השאירו ריק לשימוש בטקסט המומלץ.",
        };
  if (m[4] === "footer")
    return isAr
      ? {
          label: `تذييل البريد الإلكتروني (${name})`,
          help: "نص قصير أسفل كل رسالة إشعار، فوق رابط إعدادات الإشعارات. لا تقدموا وعودًا بشأن التسليم أو أوقات الاستجابة.",
        }
      : {
          label: `כותרת תחתונה של הדוא״ל (${name})`,
          help: "טקסט קצר בתחתית כל הודעת התראה, מעל הקישור להגדרות ההתראות. אל תבטיחו לגבי מסירה או זמני תגובה.",
        };
  if (m[3] === "hero_subtitle")
    return isAr
      ? {
          label: `مقدمة الصفحة الرئيسية تحت العنوان (${name})`,
          help: "الجملة تحت العنوان الرئيسي. الموصى به: صفوا ما يفعله المنتج اليوم فقط. اتركوها فارغة لاستخدام النص المدمج.",
        }
      : {
          label: `פתיח עמוד הבית מתחת לכותרת (${name})`,
          help: "המשפט מתחת לכותרת הראשית. מומלץ: תארו רק מה שהמוצר עושה היום. השאירו ריק לשימוש בטקסט המובנה.",
        };
  if (m[3] === "about_text")
    return isAr
      ? {
          label: `قصة صفحة «من نحن» (${name})`,
          help: "نص قصير وواقعي يظهر أعلى صفحة «من نحن». اكتبوا ما هو صحيح اليوم فقط. اتركوه فارغًا لاستخدام النص المدمج.",
        }
      : {
          label: `סיפור עמוד ״אודות״ (${name})`,
          help: "טקסט קצר ועובדתי בראש עמוד האודות. כתבו רק מה שנכון היום. השאירו ריק לשימוש בטקסט המובנה.",
        };
  return isAr
    ? {
        label: `ساعات الدعم (${name})`,
        help: "مثال: «من الأحد إلى الخميس، 09:00-17:00 بتوقيت إسرائيل». تظهر في صفحة التواصل عند تعبئتها فقط. لا تعدوا بأوقات استجابة لا تستطيعون الوفاء بها.",
      }
    : {
        label: `שעות תמיכה (${name})`,
        help: "לדוגמה: ״ראשון עד חמישי, 09:00-17:00 (שעון ישראל)״. מוצג בעמוד יצירת הקשר רק כשממלאים. אל תבטיחו זמני תגובה שלא תוכלו לעמוד בהם.",
      };
}

export function settingText(
  lang: Lang,
  key: string,
  fallback: { label: string; help: string },
): { label: string; help: string } {
  if (lang === "en") return fallback;
  const pack = lang === "ar" ? ar : he;
  return pack.settings[key] ?? family(pack, key) ?? fallback;
}

export function optionText(lang: Lang, key: string, option: string, fallback: string): string {
  if (lang === "en") return fallback;
  return (lang === "ar" ? ar : he).options[`${key}:${option}`] ?? fallback;
}

const GROUPS: Record<Exclude<Lang, "en">, Record<string, string>> = {
  ar: {
    plans: "الخطط والاشتراكات",
    payments: "المدفوعات والإعدادات المالية",
    students: "إعدادات الطلاب",
    providers: "إعدادات مقدّمي الخدمة",
    ai: "إعدادات الذكاء الاصطناعي",
    communication: "إعدادات التواصل",
    localization: "اللغة والتوطين",
    content: "العلامة التجارية ومحتوى الموقع",
    privacy: "الخصوصية وسياسات المنصة",
    features: "إدارة الميزات",
    refunds: "المبالغ المستردة",
  },
  he: {
    plans: "תוכניות ומנויים",
    payments: "תשלומים והגדרות כספיות",
    students: "הגדרות סטודנטים",
    providers: "הגדרות נותני שירות",
    ai: "הגדרות בינה מלאכותית",
    communication: "הגדרות תקשורת",
    localization: "שפה והתאמה מקומית",
    content: "מותג ותוכן האתר",
    privacy: "פרטיות ומדיניות הפלטפורמה",
    features: "ניהול תכונות",
    refunds: "החזרים",
  },
};

export function groupText(lang: Lang, key: string, fallback: string): string {
  return lang === "en" ? fallback : (GROUPS[lang][key] ?? fallback);
}
