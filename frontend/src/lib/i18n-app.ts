import { ApiError } from "@/lib/api";
import { useI18n, type Lang } from "@/lib/i18n";
import { currentLang } from "@/lib/i18n-lang";
import { recordSections } from "@/lib/i18n/record";
import { studySections } from "@/lib/i18n/study";
import { socialSections } from "@/lib/i18n/social";
import { accountSections } from "@/lib/i18n/account";
import { mentorPagesSections } from "@/lib/i18n/mentor-pages";
import { adminPeopleSections } from "@/lib/i18n/admin-people";
import { adminContentSections } from "@/lib/i18n/admin-content";
import { appExtraSections } from "@/lib/i18n/app-extra";
import { mergeAiKnown } from "@/lib/i18n/ai-b4";
import { communityB4Sections } from "@/lib/i18n/community-b4";
import { calendarB4Sections } from "@/lib/i18n/calendar-b4";
import { mergeAccountB5Known } from "@/lib/i18n/account-b5";
import { mergeServerMessages } from "@/lib/i18n/server-messages";
import { lectureErrorsB5Sections } from "@/lib/i18n/lecture-errors-b5";
import { googleB5Sections } from "@/lib/i18n/google-b5";
import { studyB5Sections } from "@/lib/i18n/study-b5";
import { adminB5Sections } from "@/lib/i18n/admin-b5";
import { mentorB5Sections } from "@/lib/i18n/mentor-b5";
import { assistantG5Sections } from "@/lib/i18n/assistant-g5";
import { profileSubscriptionB6Sections } from "@/lib/i18n/profile-subscription-b6";
import { multilingualB8Sections } from "@/lib/i18n/multilingual-b8";
import { documentSummarySections } from "@/lib/i18n/document-summary";
import { integrationsSections } from "@/lib/i18n/integrations";
import { whatsappModuleSections } from "@/lib/i18n/whatsapp-module";
import { uploadQuotaSections } from "@/lib/i18n/upload-quota";
import { chatOffersSections } from "@/lib/i18n/chat-offers";

/**
 * Translations for the signed-in app shell and the three dashboards.
 *
 * Navigation entries are keyed by their English label, which pages also use as
 * the `activeLabel` marker, so the key stays stable while the text changes.
 */
const base = {
  nav: {
    Dashboard: "Dashboard",
    Recordings: "Recordings",
    Summaries: "Summaries",
    "WhatsApp Summaries": "WhatsApp Summaries",
    "My Books": "My Books",
    Courses: "Courses",
    "Study Tools": "Study Tools",
    Planner: "Planner",
    Community: "Community",
    Providers: "Providers",
    "My sessions": "My sessions",
    Calendar: "Calendar",
    "Google Drive": "Google Drive",
    Messages: "Messages",
    Notifications: "Notifications",
    Profile: "Profile",
    Subscription: "Subscription",
    Sessions: "Sessions",
    Students: "Students",
    Reviews: "Reviews",
    Earnings: "Earnings",
    "Public profile": "Public profile",
    Settings: "Settings",
    Overview: "Overview",
    Users: "Users",
    Admins: "Admins",
    Orders: "Orders",
    Processing: "Processing",
    Feedbacks: "Feedbacks",
    Colleges: "Colleges",
    Majors: "Majors",
    Blog: "Blog",
    "Assistant bot": "Assistant bot",
    Integrations: "Integrations",
    WhatsApp: "WhatsApp",
    Home: "Home",
    Record: "Record",
    Study: "Study",
    Chats: "Chats",
    "Report a problem": "Report a problem",
  } as Record<string, string>,
  shell: {
    openMenu: "Open menu",
    goBack: "Go back",
    logOut: "Log out",
    switchToProviding: "Switch to providing",
    switchToLearning: "Switch to learning",
    loadingAccount: "Loading your account…",
    signInTitle: "Sign in to continue",
    signInBody: "Your Talimi workspace is private and requires an account.",
    logIn: "Log in",
    noAccessTitle: "You don't have access to this area",
    noAccessAdmins: "This section is limited to platform administrators.",
    noAccessMentors: "This section is limited to mentors.",
    noAccessRole: "This page is not available for your account type.",
    backToDashboard: "Back to my dashboard",
    studentSub: "Student",
    mentorSub: "Service provider",
    adminSub: "Platform Administrator",
    uploadInProgressTitle: "An upload is still in progress",
    uploadInProgressOne: "A lecture is still uploading.",
    uploadInProgressMany: "{count} lectures are still uploading.",
    uploadInProgressBody:
      "Logging out now cancels the transfer and you will need to upload the recording again. Stay signed in until it finishes, or log out anyway.",
    staySignedIn: "Stay signed in",
    logOutAnyway: "Log out anyway",
    collapseSidebar: "Collapse sidebar",
    expandSidebar: "Expand sidebar",
    searchPlaceholder: "Search summaries, courses, books…",
    searchNoMatch: "Nothing matches “{query}”.",
    searching: "Searching…",
    searchFailed: "Search failed.",
    searchHint: "↑↓ to move · Enter to open · Esc to close",
    groupSummaries: "Summaries",
    groupCourses: "Courses",
    groupBooks: "Books",
    groupDecks: "Flashcard decks",
    course: "Course",
    book: "Book",
    deck: "Deck",
    groupFolders: "Folders",
    groupHighlights: "Highlights",
    groupFlashcards: "Flashcards",
    groupQuizzes: "Quizzes",
    groupGlossary: "Glossary",
    groupSessions: "Sessions",
    folder: "Folder",
    highlights: "{count, plural, one {# highlight} other {# highlights}}",
    inFolder: "In {folder}",
    inDeck: "In {deck}",
    quiz: "Quiz",
    sessionWith: "With {name}",
    foundInText: "Found in the summary text",
    groupThreads: "Community",
    groupProviders: "Service providers",
    replies: "{count, plural, one {# reply} other {# replies}}",
    general: "General",
    cards: "{count, plural, one {# card} other {# cards}}",
  },
  student: {
    pageTitle: "Dashboard",
    uploadLecture: "Upload lecture",
    viewSummaries: "View summaries",
    studyTools: "Study tools",
    bookSession: "Book a session",
    googleDrive: "Google Drive",
    serviceProvider: "Service provider",
    loading: "Loading your dashboard…",
    loadError: "Could not load your dashboard.",
    tryAgain: "Try again",
    welcome: "Welcome back, {name}",
    welcomeFirst: "Welcome, {name}",
    studentFallback: "Student",
    heroBody: "Upload a lecture and let Talimi turn it into a clear study summary.",
    streak: "Study streak",
    days: "{count, plural, one {# day} other {# days}}",
    noActivity: "No study activity yet.",
    longestStreak: "Best: {count, plural, one {# day} other {# days}}",
    lastActive: "Last studied {date}",
    cardsDue: "Cards due",
    upcomingSessionsCount: "Sessions",
    weeklyGoal: "Weekly goal",
    setGoal: "Set a goal",
    goalProgress: "{done} / {target} min",
    setWeeklyGoal: "Set weekly goal",
    summaries: "Summaries",
    cards: "Cards",
    quizzes: "Quizzes",
    upcomingSessions: "Upcoming sessions",
    openCalendar: "Open calendar",
    recentSummaries: "Recent summaries",
    viewAll: "View all",
    open: "Open",
    noSummaries: "No summaries yet. Upload your first lecture to get started.",
    myCourses: "My courses",
    courseSummaries: "{count, plural, one {# summary} other {# summaries}}",
    noCourses: "No courses created yet.",
    subscription: "Subscription",
    free: "Free",
    uploadsThisMonth: "Uploads this month",
    usage: "{used} of {limit} used",
    unlimited: "unlimited",
    usageUnavailable: "Usage unavailable",
    managePlan: "Manage plan",
    goalTitle: "Weekly study goal",
    goalBody:
      "How many minutes do you want to study this week? Reviewing flashcards, finishing quizzes and getting lectures summarized all count.",
    minutesPerWeek: "Minutes per week",
    goalRange: "Choose between 10 and 2400 minutes.",
    cancel: "Cancel",
    saveGoal: "Save goal",
    goalSaved: "Weekly goal set to {minutes} minutes.",
    goalFailed: "Could not save your weekly goal.",
    hours: "{count} h",
    minutes: "{count} min",
    noSessionsTitle: "No upcoming sessions",
    noSessionsBody: "Sessions you book with a service provider show up here.",
    connectCalendar: "Connect your calendar",
    noSessionsTail: "to see your other events alongside them.",
  },
  mentor: {
    pageTitle: "Provider Dashboard",
    viewPublicProfile: "View public profile",
    welcome: "Welcome back, {name} 👋",
    welcomeFirst: "Welcome, {name} 👋",
    heroBody:
      "You have {sessions} sessions today, {chats} chat awaiting a reply and {requests} new requests.",
    viewStudents: "View my students",
    activeStudents: "Active students",
    sessionsThisMonth: "Sessions this month",
    avgRating: "Avg. rating",
    earningsMtd: "Earnings (MTD)",
    thisWeek: "+{count} this week",
    reviewsCount: "{count, plural, one {# review} other {# reviews}}",
    servicesPricing: "My services & pricing",
    edit: "Edit",
    editServices: "Edit services & pricing",
    editServicesBody: "Set an accessible price for each service you offer.",
    chatPerQuestion: "Chat — per question ($)",
    zoomPer30: "Zoom call — per 30 min ($)",
    savePricing: "Save pricing",
    chat: "Chat",
    chatHint: "Short question / clarification",
    zoomCall: "Zoom call",
    zoomHint: "Live 1-on-1 · per 30 min",
    weeklyAvailability: "Weekly availability",
    availabilityHint: "Tap a day to toggle when you accept sessions.",
    weekdays: ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"],
    upcomingPending: "Upcoming & pending",
    fullSchedule: "Full schedule",
    confirmed: "Confirmed",
    pending: "Pending",
    join: "Join",
    reply: "Reply",
    studentReviews: "Student reviews",
    incomingRequests: "Incoming requests",
    noRequests: "No new booking requests right now.",
    accept: "Accept",
    decline: "Decline",
    monthlyGoal: "Monthly goal",
    sessionsTarget: "{count} sessions target",
    completedOf: "{done} of {target} completed",
    earningsPayouts: "Earnings & payouts",
    unreadMessages: "Unread messages",
    unreadBody:
      "You have {count} unread messages from students. Reply quickly to keep your response rate high.",
    openInbox: "Open inbox",
    availabilityHintLive: "Days you currently accept sessions. Change them in Settings.",
    noAvailability: "No weekly availability set yet.",
    unreadNone: "No unread messages.",
    withUpcoming: "{count} with an upcoming session",
    completedCount: "{count} completed",
  },
  admin: {
    pageTitle: "Admin Dashboard",
    inviteAdmin: "Invite admin",
    totalUsers: "Total users",
    activeMentors: "Active mentors",
    revenueMonth: "Revenue (month)",
    sessions: "Sessions",
    thisMonth: "+{count} this month",
    pending: "{count} pending",
    summariesCount: "{count, plural, one {# summary} other {# summaries}}",
    userGrowth: "User growth",
    noGrowth: "No new users in the last six months yet.",
    lastSixMonths: "Last 6 months",
    mentors: "Mentors",
    viewAll: "View all",
    name: "Name",
    contact: "Contact",
    rating: "Rating",
    plan: "Plan",
    joined: "Joined",
    approval: "Approval",
    status: "Status",
    actions: "Actions",
    loadingMentors: "Loading mentors…",
    noMentors: "No mentors yet.",
    active: "Active",
    inactive: "Inactive",
    moderationQueue: "Moderation queue",
    nothingToModerate: "Nothing to moderate right now.",
    openModeration: "Open moderation",
    systemHealth: "System health",
    operational: "Operational",
    degraded: "Degraded",
    storageUsage: "Storage usage",
    storageBody: "Recordings & summaries",
    storageUsed: "{used} of {total} used",
    approved: "approved",
    rejected: "rejected",
  },
};

type BaseDict = typeof base;

const baseAr: BaseDict = {
  nav: {
    Dashboard: "لوحة التحكم",
    Recordings: "التسجيلات",
    Summaries: "الملخصات",
    "WhatsApp Summaries": "ملخصات واتساب",
    "My Books": "كتبي",
    Courses: "المساقات",
    "Study Tools": "أدوات الدراسة",
    Planner: "مخطط الدراسة",
    Community: "المجتمع",
    Providers: "مقدّمو الخدمة",
    "My sessions": "جلساتي",
    Calendar: "التقويم",
    "Google Drive": "جوجل درايف",
    Messages: "الرسائل",
    Notifications: "الإشعارات",
    Profile: "الملف الشخصي",
    Subscription: "الاشتراك",
    Sessions: "الجلسات",
    Students: "الطلاب",
    Reviews: "التقييمات",
    Earnings: "الأرباح",
    "Public profile": "الملف العام",
    Settings: "الإعدادات",
    Overview: "نظرة عامة",
    Users: "المستخدمون",
    Admins: "المشرفون",
    Orders: "الطلبات",
    Processing: "المعالجة",
    Feedbacks: "الملاحظات",
    Colleges: "الكليات",
    Majors: "التخصصات",
    Blog: "المدونة",
    "Assistant bot": "المساعد الآلي",
    Integrations: "التكاملات",
    WhatsApp: "واتساب",
    Home: "الرئيسية",
    Record: "تسجيل",
    Study: "دراسة",
    Chats: "المحادثات",
    "Report a problem": "الإبلاغ عن مشكلة",
  },
  shell: {
    openMenu: "فتح القائمة",
    goBack: "رجوع",
    logOut: "تسجيل الخروج",
    switchToProviding: "التبديل إلى تقديم الخدمة",
    switchToLearning: "التبديل إلى التعلّم",
    loadingAccount: "جارٍ تحميل حسابك…",
    signInTitle: "سجّل الدخول للمتابعة",
    signInBody: "مساحة عملك في تلِلمي خاصة وتتطلب حسابًا.",
    logIn: "تسجيل الدخول",
    noAccessTitle: "ليس لديك صلاحية الوصول إلى هذه المنطقة",
    noAccessAdmins: "هذا القسم مخصص لمشرفي المنصة فقط.",
    noAccessMentors: "هذا القسم مخصص لمقدّمي الخدمة فقط.",
    noAccessRole: "هذه الصفحة غير متاحة لنوع حسابك.",
    backToDashboard: "العودة إلى لوحة التحكم",
    studentSub: "طالب",
    mentorSub: "مقدّم خدمة",
    adminSub: "مشرف المنصة",
    uploadInProgressTitle: "لا يزال هناك رفع قيد التنفيذ",
    uploadInProgressOne: "لا تزال محاضرة قيد الرفع.",
    uploadInProgressMany: "لا تزال {count} محاضرات قيد الرفع.",
    uploadInProgressBody:
      "تسجيل الخروج الآن يلغي النقل وستحتاج إلى رفع التسجيل مرة أخرى. ابقَ مسجّل الدخول حتى ينتهي، أو سجّل الخروج على أي حال.",
    staySignedIn: "البقاء مسجّل الدخول",
    logOutAnyway: "تسجيل الخروج على أي حال",
    collapseSidebar: "طيّ الشريط الجانبي",
    expandSidebar: "توسيع الشريط الجانبي",
    searchPlaceholder: "ابحث في الملخصات والمساقات والكتب…",
    searchNoMatch: "لا نتائج تطابق “{query}”.",
    searching: "جارٍ البحث…",
    searchFailed: "فشل البحث.",
    searchHint: "↑↓ للتنقل · Enter للفتح · Esc للإغلاق",
    groupSummaries: "الملخصات",
    groupCourses: "المساقات",
    groupBooks: "الكتب",
    groupDecks: "مجموعات البطاقات",
    course: "مساق",
    book: "كتاب",
    deck: "مجموعة",
    groupFolders: "المجلدات",
    groupHighlights: "المقتطفات",
    groupFlashcards: "البطاقات",
    groupQuizzes: "الاختبارات",
    groupGlossary: "المصطلحات",
    groupSessions: "الجلسات",
    folder: "مجلد",
    highlights:
      "{count, plural, zero {# مقتطف} one {مقتطف واحد} two {مقتطفان} few {# مقتطفات} many {# مقتطفًا} other {# مقتطف}}",
    inFolder: "في {folder}",
    inDeck: "في {deck}",
    quiz: "اختبار",
    sessionWith: "مع {name}",
    foundInText: "وُجد في نص الملخص",
    groupThreads: "المجتمع",
    groupProviders: "مقدّمو الخدمة",
    replies:
      "{count, plural, zero {# رد} one {رد واحد} two {ردان} few {# ردود} many {# ردًا} other {# رد}}",
    general: "عام",
    cards:
      "{count, plural, zero {# بطاقة} one {بطاقة واحدة} two {بطاقتان} few {# بطاقات} many {# بطاقة} other {# بطاقة}}",
  },
  student: {
    pageTitle: "لوحة التحكم",
    uploadLecture: "رفع محاضرة",
    viewSummaries: "عرض الملخصات",
    studyTools: "أدوات الدراسة",
    bookSession: "حجز جلسة",
    googleDrive: "جوجل درايف",
    serviceProvider: "مقدّم خدمة",
    loading: "جارٍ تحميل لوحة التحكم…",
    loadError: "تعذّر تحميل لوحة التحكم.",
    tryAgain: "حاول مرة أخرى",
    welcome: "مرحبًا بعودتك، {name}",
    welcomeFirst: "مرحبًا بك، {name}",
    studentFallback: "طالب",
    heroBody: "ارفع محاضرة ودع تلِلمي يحوّلها إلى ملخص دراسي واضح.",
    streak: "سلسلة الدراسة",
    days: "{count, plural, zero {# يوم} one {يوم واحد} two {يومان} few {# أيام} many {# يومًا} other {# يوم}}",
    noActivity: "لا يوجد نشاط دراسي بعد.",
    longestStreak:
      "الأفضل: {count, plural, zero {# يوم} one {يوم واحد} two {يومان} few {# أيام} many {# يومًا} other {# يوم}}",
    lastActive: "آخر دراسة {date}",
    cardsDue: "بطاقات مستحقة",
    upcomingSessionsCount: "جلسات",
    weeklyGoal: "الهدف الأسبوعي",
    setGoal: "حدّد هدفًا",
    goalProgress: "{done} / {target} دقيقة",
    setWeeklyGoal: "تحديد الهدف الأسبوعي",
    summaries: "الملخصات",
    cards: "البطاقات",
    quizzes: "الاختبارات",
    upcomingSessions: "الجلسات القادمة",
    openCalendar: "فتح التقويم",
    recentSummaries: "أحدث الملخصات",
    viewAll: "عرض الكل",
    open: "فتح",
    noSummaries: "لا توجد ملخصات بعد. ارفع محاضرتك الأولى للبدء.",
    myCourses: "مساقاتي",
    courseSummaries:
      "{count, plural, zero {# ملخص} one {ملخص واحد} two {ملخصان} few {# ملخصات} many {# ملخصًا} other {# ملخص}}",
    noCourses: "لم يتم إنشاء مساقات بعد.",
    subscription: "الاشتراك",
    free: "مجاني",
    uploadsThisMonth: "الرفوعات هذا الشهر",
    usage: "استُخدم {used} من {limit}",
    unlimited: "غير محدود",
    usageUnavailable: "بيانات الاستخدام غير متاحة",
    managePlan: "إدارة الخطة",
    goalTitle: "هدف الدراسة الأسبوعي",
    goalBody:
      "كم دقيقة تريد أن تدرس هذا الأسبوع؟ مراجعة البطاقات وإنهاء الاختبارات وتلخيص المحاضرات كلها تُحتسب.",
    minutesPerWeek: "دقائق في الأسبوع",
    goalRange: "اختر بين 10 و2400 دقيقة.",
    cancel: "إلغاء",
    saveGoal: "حفظ الهدف",
    goalSaved: "تم تحديد الهدف الأسبوعي إلى {minutes} دقيقة.",
    goalFailed: "تعذّر حفظ هدفك الأسبوعي.",
    hours: "{count} س",
    minutes: "{count} د",
    noSessionsTitle: "لا توجد جلسات قادمة",
    noSessionsBody: "الجلسات التي تحجزها مع مقدّم خدمة تظهر هنا.",
    connectCalendar: "اربط تقويمك",
    noSessionsTail: "لعرض أحداثك الأخرى معها.",
  },
  mentor: {
    pageTitle: "لوحة مقدّم الخدمة",
    viewPublicProfile: "عرض الملف العام",
    welcome: "مرحبًا بعودتك، {name} 👋",
    welcomeFirst: "مرحبًا بك، {name} 👋",
    heroBody: "لديك {sessions} جلسات اليوم، و{chats} محادثة بانتظار الرد، و{requests} طلبات جديدة.",
    viewStudents: "عرض طلابي",
    activeStudents: "الطلاب النشطون",
    sessionsThisMonth: "جلسات هذا الشهر",
    avgRating: "متوسط التقييم",
    earningsMtd: "الأرباح (منذ بداية الشهر)",
    thisWeek: "+{count} هذا الأسبوع",
    reviewsCount:
      "{count, plural, zero {# تقييم} one {تقييم واحد} two {تقييمان} few {# تقييمات} many {# تقييمًا} other {# تقييم}}",
    servicesPricing: "خدماتي وأسعاري",
    edit: "تعديل",
    editServices: "تعديل الخدمات والأسعار",
    editServicesBody: "حدّد سعرًا مناسبًا لكل خدمة تقدّمها.",
    chatPerQuestion: "محادثة — لكل سؤال ($)",
    zoomPer30: "مكالمة زوم — لكل 30 دقيقة ($)",
    savePricing: "حفظ الأسعار",
    chat: "محادثة",
    chatHint: "سؤال قصير / توضيح",
    zoomCall: "مكالمة زوم",
    zoomHint: "مباشرة فردية · لكل 30 دقيقة",
    weeklyAvailability: "التوفر الأسبوعي",
    availabilityHint: "اضغط على يوم لتبديل متى تقبل الجلسات.",
    weekdays: ["أحد", "اثنين", "ثلاثاء", "أربعاء", "خميس", "جمعة", "سبت"],
    upcomingPending: "القادمة والمعلّقة",
    fullSchedule: "الجدول الكامل",
    confirmed: "مؤكدة",
    pending: "معلّقة",
    join: "انضمام",
    reply: "رد",
    studentReviews: "تقييمات الطلاب",
    incomingRequests: "الطلبات الواردة",
    noRequests: "لا توجد طلبات حجز جديدة حاليًا.",
    accept: "قبول",
    decline: "رفض",
    monthlyGoal: "الهدف الشهري",
    sessionsTarget: "الهدف {count} جلسة",
    completedOf: "اكتمل {done} من {target}",
    earningsPayouts: "الأرباح والمدفوعات",
    unreadMessages: "رسائل غير مقروءة",
    unreadBody:
      "لديك {count} رسائل غير مقروءة من الطلاب. ردّ بسرعة للحفاظ على معدل استجابتك مرتفعًا.",
    openInbox: "فتح صندوق الوارد",
    availabilityHintLive: "الأيام التي تقبل فيها الجلسات حاليًا. يمكنك تغييرها من الإعدادات.",
    noAvailability: "لم تحدّد توفرًا أسبوعيًا بعد.",
    unreadNone: "لا توجد رسائل غير مقروءة.",
    withUpcoming: "{count} لديهم جلسة قادمة",
    completedCount: "{count} مكتملة",
  },
  admin: {
    pageTitle: "لوحة المشرف",
    inviteAdmin: "دعوة مشرف",
    totalUsers: "إجمالي المستخدمين",
    activeMentors: "مقدّمو الخدمة النشطون",
    revenueMonth: "الإيرادات (الشهر)",
    sessions: "الجلسات",
    thisMonth: "+{count} هذا الشهر",
    pending: "{count} قيد الانتظار",
    summariesCount:
      "{count, plural, zero {# ملخص} one {ملخص واحد} two {ملخصان} few {# ملخصات} many {# ملخصًا} other {# ملخص}}",
    userGrowth: "نمو المستخدمين",
    noGrowth: "لا يوجد مستخدمون جدد خلال الأشهر الستة الأخيرة بعد.",
    lastSixMonths: "آخر 6 أشهر",
    mentors: "مقدّمو الخدمة",
    viewAll: "عرض الكل",
    name: "الاسم",
    contact: "التواصل",
    rating: "التقييم",
    plan: "الخطة",
    joined: "تاريخ الانضمام",
    approval: "الموافقة",
    status: "الحالة",
    actions: "الإجراءات",
    loadingMentors: "جارٍ تحميل مقدّمي الخدمة…",
    noMentors: "لا يوجد مقدّمو خدمة بعد.",
    active: "نشط",
    inactive: "غير نشط",
    moderationQueue: "قائمة الإشراف",
    nothingToModerate: "لا شيء يحتاج إلى إشراف الآن.",
    openModeration: "فتح الإشراف",
    systemHealth: "حالة النظام",
    operational: "يعمل",
    degraded: "متدهور",
    storageUsage: "استخدام التخزين",
    storageBody: "التسجيلات والملخصات",
    storageUsed: "استُخدم {used} من {total}",
    approved: "تمت الموافقة",
    rejected: "تم الرفض",
  },
};

const baseHe: BaseDict = {
  nav: {
    Dashboard: "לוח בקרה",
    Recordings: "הקלטות",
    Summaries: "סיכומים",
    "WhatsApp Summaries": "סיכומי וואטסאפ",
    "My Books": "הספרים שלי",
    Courses: "קורסים",
    "Study Tools": "כלי למידה",
    Planner: "מתכנן לימודים",
    Community: "קהילה",
    Providers: "נותני שירות",
    "My sessions": "המפגשים שלי",
    Calendar: "יומן",
    "Google Drive": "גוגל דרייב",
    Messages: "הודעות",
    Notifications: "התראות",
    Profile: "פרופיל",
    Subscription: "מנוי",
    Sessions: "מפגשים",
    Students: "סטודנטים",
    Reviews: "ביקורות",
    Earnings: "הכנסות",
    "Public profile": "פרופיל ציבורי",
    Settings: "הגדרות",
    Overview: "סקירה",
    Users: "משתמשים",
    Admins: "מנהלים",
    Orders: "הזמנות",
    Processing: "עיבוד",
    Feedbacks: "משובים",
    Colleges: "מכללות",
    Majors: "תחומי לימוד",
    Blog: "בלוג",
    "Assistant bot": "בוט עוזר",
    Integrations: "אינטגרציות",
    WhatsApp: "וואטסאפ",
    Home: "בית",
    Record: "הקלטה",
    Study: "למידה",
    Chats: "צ'אטים",
    "Report a problem": "דיווח על תקלה",
  },
  shell: {
    openMenu: "פתחו תפריט",
    goBack: "חזרה",
    logOut: "התנתקות",
    switchToProviding: "מעבר למתן שירות",
    switchToLearning: "מעבר ללמידה",
    loadingAccount: "טוען את החשבון שלכם…",
    signInTitle: "התחברו כדי להמשיך",
    signInBody: "סביבת העבודה שלכם בתלימי פרטית ודורשת חשבון.",
    logIn: "התחברות",
    noAccessTitle: "אין לכם גישה לאזור זה",
    noAccessAdmins: "אזור זה מיועד למנהלי הפלטפורמה בלבד.",
    noAccessMentors: "אזור זה מיועד לנותני שירות בלבד.",
    noAccessRole: "דף זה אינו זמין לסוג החשבון שלכם.",
    backToDashboard: "חזרה ללוח הבקרה שלי",
    studentSub: "סטודנט",
    mentorSub: "נותן שירות",
    adminSub: "מנהל פלטפורמה",
    uploadInProgressTitle: "העלאה עדיין מתבצעת",
    uploadInProgressOne: "הרצאה אחת עדיין בהעלאה.",
    uploadInProgressMany: "{count} הרצאות עדיין בהעלאה.",
    uploadInProgressBody:
      "התנתקות עכשיו תבטל את ההעברה ותצטרך להעלות את ההקלטה שוב. הישאר מחובר עד לסיום, או התנתק בכל זאת.",
    staySignedIn: "להישאר מחובר",
    logOutAnyway: "להתנתק בכל זאת",
    collapseSidebar: "כווץ סרגל צד",
    expandSidebar: "הרחב סרגל צד",
    searchPlaceholder: "חפשו סיכומים, קורסים, ספרים…",
    searchNoMatch: "אין תוצאות עבור “{query}”.",
    searching: "מחפש…",
    searchFailed: "החיפוש נכשל.",
    searchHint: "↑↓ לניווט · Enter לפתיחה · Esc לסגירה",
    groupSummaries: "סיכומים",
    groupCourses: "קורסים",
    groupBooks: "ספרים",
    groupDecks: "חפיסות כרטיסיות",
    course: "קורס",
    book: "ספר",
    deck: "חפיסה",
    groupFolders: "תיקיות",
    groupHighlights: "הדגשות",
    groupFlashcards: "כרטיסיות",
    groupQuizzes: "בחנים",
    groupGlossary: "מילון מונחים",
    groupSessions: "מפגשים",
    folder: "תיקייה",
    highlights: "{count, plural, one {הדגשה אחת} two {שתי הדגשות} other {# הדגשות}}",
    inFolder: "בתוך {folder}",
    inDeck: "בתוך {deck}",
    quiz: "בוחן",
    sessionWith: "עם {name}",
    foundInText: "נמצא בטקסט הסיכום",
    groupThreads: "קהילה",
    groupProviders: "נותני שירות",
    replies: "{count, plural, one {תגובה אחת} two {שתי תגובות} other {# תגובות}}",
    general: "כללי",
    cards: "{count, plural, one {כרטיסייה אחת} two {שתי כרטיסיות} other {# כרטיסיות}}",
  },
  student: {
    pageTitle: "לוח בקרה",
    uploadLecture: "העלאת הרצאה",
    viewSummaries: "צפייה בסיכומים",
    studyTools: "כלי למידה",
    bookSession: "הזמנת מפגש",
    googleDrive: "גוגל דרייב",
    serviceProvider: "נותן שירות",
    loading: "טוען את לוח הבקרה…",
    loadError: "לא ניתן לטעון את לוח הבקרה.",
    tryAgain: "נסו שוב",
    welcome: "ברוכים השבים, {name}",
    welcomeFirst: "ברוכים הבאים, {name}",
    studentFallback: "סטודנט",
    heroBody: "העלה הרצאה ותן לתלימי להפוך אותה לסיכום לימודי ברור.",
    streak: "רצף למידה",
    days: "{count, plural, one {יום אחד} two {יומיים} other {# ימים}}",
    noActivity: "עדיין אין פעילות למידה.",
    longestStreak: "שיא: {count, plural, one {יום אחד} two {יומיים} other {# ימים}}",
    lastActive: "למידה אחרונה {date}",
    cardsDue: "כרטיסיות לחזרה",
    upcomingSessionsCount: "מפגשים",
    weeklyGoal: "יעד שבועי",
    setGoal: "הגדירו יעד",
    goalProgress: "{done} / {target} דק׳",
    setWeeklyGoal: "הגדרת יעד שבועי",
    summaries: "סיכומים",
    cards: "כרטיסיות",
    quizzes: "בחנים",
    upcomingSessions: "מפגשים קרובים",
    openCalendar: "פתחו יומן",
    recentSummaries: "סיכומים אחרונים",
    viewAll: "הציגו הכול",
    open: "פתחו",
    noSummaries: "עדיין אין סיכומים. העלה את ההרצאה הראשונה כדי להתחיל.",
    myCourses: "הקורסים שלי",
    courseSummaries: "{count, plural, one {סיכום אחד} two {שני סיכומים} other {# סיכומים}}",
    noCourses: "עדיין לא נוצרו קורסים.",
    subscription: "מנוי",
    free: "חינם",
    uploadsThisMonth: "העלאות החודש",
    usage: "נוצלו {used} מתוך {limit}",
    unlimited: "ללא הגבלה",
    usageUnavailable: "נתוני שימוש אינם זמינים",
    managePlan: "ניהול מנוי",
    goalTitle: "יעד למידה שבועי",
    goalBody: "כמה דקות תרצה ללמוד השבוע? חזרה על כרטיסיות, סיום בחנים וסיכום הרצאות נספרים כולם.",
    minutesPerWeek: "דקות בשבוע",
    goalRange: "בחרו בין 10 ל-2400 דקות.",
    cancel: "ביטול",
    saveGoal: "שמרו יעד",
    goalSaved: "היעד השבועי הוגדר ל-{minutes} דקות.",
    goalFailed: "לא ניתן לשמור את היעד השבועי.",
    hours: "{count} ש׳",
    minutes: "{count} דק׳",
    noSessionsTitle: "אין מפגשים קרובים",
    noSessionsBody: "מפגשים שתזמין עם נותן שירות יופיעו כאן.",
    connectCalendar: "חברו את היומן שלכם",
    noSessionsTail: "כדי לראות לצדם גם את שאר האירועים שלכם.",
  },
  mentor: {
    pageTitle: "לוח בקרה לנותן שירות",
    viewPublicProfile: "צפייה בפרופיל הציבורי",
    welcome: "ברוכים השבים, {name} 👋",
    welcomeFirst: "ברוכים הבאים, {name} 👋",
    heroBody: "יש לכם {sessions} מפגשים היום, {chats} צ'אט שממתין לתשובה ו-{requests} בקשות חדשות.",
    viewStudents: "צפייה בסטודנטים שלי",
    activeStudents: "סטודנטים פעילים",
    sessionsThisMonth: "מפגשים החודש",
    avgRating: "דירוג ממוצע",
    earningsMtd: "הכנסות (מתחילת החודש)",
    thisWeek: "+{count} השבוע",
    reviewsCount: "{count, plural, one {ביקורת אחת} two {שתי ביקורות} other {# ביקורות}}",
    servicesPricing: "השירותים והמחירים שלי",
    edit: "עריכה",
    editServices: "עריכת שירותים ומחירים",
    editServicesBody: "קבע מחיר נגיש לכל שירות שאתה מציע.",
    chatPerQuestion: "צ'אט — לשאלה ($)",
    zoomPer30: "שיחת זום — ל-30 דקות ($)",
    savePricing: "שמרו מחירים",
    chat: "צ'אט",
    chatHint: "שאלה קצרה / הבהרה",
    zoomCall: "שיחת זום",
    zoomHint: "אחד על אחד בשידור חי · ל-30 דקות",
    weeklyAvailability: "זמינות שבועית",
    availabilityHint: "הקש על יום כדי לשנות מתי אתה מקבל מפגשים.",
    weekdays: ["א׳", "ב׳", "ג׳", "ד׳", "ה׳", "ו׳", "ש׳"],
    upcomingPending: "קרובים וממתינים",
    fullSchedule: "לוח זמנים מלא",
    confirmed: "מאושר",
    pending: "ממתין",
    join: "הצטרפות",
    reply: "תשובה",
    studentReviews: "ביקורות סטודנטים",
    incomingRequests: "בקשות נכנסות",
    noRequests: "אין כרגע בקשות הזמנה חדשות.",
    accept: "אישור",
    decline: "דחייה",
    monthlyGoal: "יעד חודשי",
    sessionsTarget: "יעד של {count} מפגשים",
    completedOf: "הושלמו {done} מתוך {target}",
    earningsPayouts: "הכנסות ותשלומים",
    unreadMessages: "הודעות שלא נקראו",
    unreadBody:
      "יש לכם {count} הודעות שלא נקראו מסטודנטים. השיבו במהירות כדי לשמור על שיעור תגובה גבוה.",
    openInbox: "פתחו תיבת דואר",
    availabilityHintLive: "הימים שבהם אתם מקבלים כרגע מפגשים. אפשר לשנות אותם בהגדרות.",
    noAvailability: "עדיין לא הוגדרה זמינות שבועית.",
    unreadNone: "אין הודעות שלא נקראו.",
    withUpcoming: "{count} עם מפגש קרוב",
    completedCount: "{count} הושלמו",
  },
  admin: {
    pageTitle: "לוח בקרה למנהל",
    inviteAdmin: "הזמנת מנהל",
    totalUsers: "סך המשתמשים",
    activeMentors: "נותני שירות פעילים",
    revenueMonth: "הכנסות (חודש)",
    sessions: "מפגשים",
    thisMonth: "+{count} החודש",
    pending: "{count} ממתינים",
    summariesCount: "{count, plural, one {סיכום אחד} two {שני סיכומים} other {# סיכומים}}",
    userGrowth: "צמיחת משתמשים",
    noGrowth: "עדיין אין משתמשים חדשים בששת החודשים האחרונים.",
    lastSixMonths: "6 החודשים האחרונים",
    mentors: "נותני שירות",
    viewAll: "הציגו הכול",
    name: "שם",
    contact: "יצירת קשר",
    rating: "דירוג",
    plan: "מנוי",
    joined: "הצטרף",
    approval: "אישור",
    status: "סטטוס",
    actions: "פעולות",
    loadingMentors: "טוען נותני שירות…",
    noMentors: "עדיין אין נותני שירות.",
    active: "פעיל",
    inactive: "לא פעיל",
    moderationQueue: "תור ניהול תוכן",
    nothingToModerate: "אין מה לבדוק כרגע.",
    openModeration: "פתחו ניהול תוכן",
    systemHealth: "תקינות המערכת",
    operational: "תקין",
    degraded: "ירידה בביצועים",
    storageUsage: "שימוש באחסון",
    storageBody: "הקלטות וסיכומים",
    storageUsed: "נוצלו {used} מתוך {total}",
    approved: "אושר",
    rejected: "נדחה",
  },
};

/** Page groups live in src/lib/i18n/*.ts so areas can grow independently. */
const en = {
  ...base,
  ...recordSections.en,
  ...studySections.en,
  ...socialSections.en,
  ...accountSections.en,
  ...mentorPagesSections.en,
  ...adminPeopleSections.en,
  ...adminContentSections.en,
  ...appExtraSections.en,
  ...lectureErrorsB5Sections.en,
  ...googleB5Sections.en,
  ...studyB5Sections.en,
  ...adminB5Sections.en,
  ...mentorB5Sections.en,
  ...communityB4Sections.en,
  ...calendarB4Sections.en,
  ...assistantG5Sections.en,
  ...multilingualB8Sections.en,
  ...documentSummarySections.en,
  ...integrationsSections.en,
  ...whatsappModuleSections.en,
  ...uploadQuotaSections.en,
  ...chatOffersSections.en,
  ...profileSubscriptionB6Sections.en,
};

export type AppDict = typeof en;

const ar: AppDict = {
  ...baseAr,
  ...recordSections.ar,
  ...studySections.ar,
  ...socialSections.ar,
  ...accountSections.ar,
  ...mentorPagesSections.ar,
  ...adminPeopleSections.ar,
  ...adminContentSections.ar,
  ...appExtraSections.ar,
  ...lectureErrorsB5Sections.ar,
  ...googleB5Sections.ar,
  ...studyB5Sections.ar,
  ...adminB5Sections.ar,
  ...mentorB5Sections.ar,
  ...communityB4Sections.ar,
  ...calendarB4Sections.ar,
  ...assistantG5Sections.ar,
  ...multilingualB8Sections.ar,
  ...documentSummarySections.ar,
  ...integrationsSections.ar,
  ...whatsappModuleSections.ar,
  ...uploadQuotaSections.ar,
  ...chatOffersSections.ar,
  ...profileSubscriptionB6Sections.ar,
};

const he: AppDict = {
  ...baseHe,
  ...recordSections.he,
  ...studySections.he,
  ...socialSections.he,
  ...accountSections.he,
  ...mentorPagesSections.he,
  ...adminPeopleSections.he,
  ...adminContentSections.he,
  ...appExtraSections.he,
  ...lectureErrorsB5Sections.he,
  ...googleB5Sections.he,
  ...studyB5Sections.he,
  ...adminB5Sections.he,
  ...mentorB5Sections.he,
  ...communityB4Sections.he,
  ...calendarB4Sections.he,
  ...assistantG5Sections.he,
  ...multilingualB8Sections.he,
  ...documentSummarySections.he,
  ...integrationsSections.he,
  ...whatsappModuleSections.he,
  ...uploadQuotaSections.he,
  ...chatOffersSections.he,
  ...profileSubscriptionB6Sections.he,
};

const dictionaries: Record<Lang, AppDict> = { en, ar, he };
mergeAiKnown(dictionaries);
mergeAccountB5Known(dictionaries);
mergeServerMessages(dictionaries);

/** The merged app dictionaries, exposed so the i18n parity spec can inspect them. */
export const appDictionaries = dictionaries;

/** Fills `{name}` placeholders and ICU-style plurals: `{count, plural, one {# day} other {# days}}`. */
export function fill(template: string, values: Record<string, string | number>) {
  const withPlurals = template.replace(
    /\{(\w+), plural,((?:\s*\w+\s*\{[^{}]*\})+)\s*\}/g,
    (match, key: string, body: string) => {
      if (!(key in values)) return match;
      const count = Number(values[key]);
      const options: Record<string, string> = {};
      for (const m of body.matchAll(/(\w+)\s*\{([^{}]*)\}/g)) options[m[1]] = m[2];
      let category = "other";
      try {
        category = new Intl.PluralRules(currentLang()).select(count);
      } catch {
        /* unsupported locale: use "other" */
      }
      const chosen = options[category] ?? options.other ?? "";
      return chosen.replace(/#/g, String(count));
    },
  );
  return withPlurals.replace(/\{(\w+)\}/g, (match, key: string) =>
    key in values ? String(values[key]) : match,
  );
}

const WEEKDAY_INDEX: Record<string, number> = {
  Sun: 0,
  Mon: 1,
  Tue: 2,
  Wed: 3,
  Thu: 4,
  Fri: 5,
  Sat: 6,
};

const MONTH_INDEX: Record<string, number> = {
  Jan: 0,
  Feb: 1,
  Mar: 2,
  Apr: 3,
  May: 4,
  Jun: 5,
  Jul: 6,
  Aug: 7,
  Sep: 8,
  Oct: 9,
  Nov: 10,
  Dec: 11,
};

/** Plan names are stored in English; only the rendered label changes. */
export function planLabel(t: AppDict, plan: string) {
  const tp = t.adminPeople;
  return plan === "Free"
    ? tp.free
    : plan === "Pro"
      ? tp.pro
      : plan === "Premium"
        ? tp.premium
        : plan;
}

/** The API labels chart months with English abbreviations ("Jul"); show them in the UI language. */
export function monthLabel(english: string, lang: Lang = currentLang()): string {
  const index = MONTH_INDEX[english];
  if (index === undefined || lang === "en") return english;
  return new Intl.DateTimeFormat(lang === "ar" ? "ar-u-nu-latn" : "he", {
    month: "short",
    timeZone: "UTC",
  }).format(new Date(Date.UTC(2024, index, 1)));
}

/** Translates an English short weekday ("Mon") coming from the API. */
export function weekdayLabel(t: AppDict, english: string) {
  const index = WEEKDAY_INDEX[english];
  return index === undefined ? english : t.mentor.weekdays[index];
}

/**
 * Translates an English phrase the API or the upload queue produced, when it is one we know.
 * Anything unknown (validation messages, user content) is returned untouched.
 */
export function tx(text: string | null | undefined, lang: Lang = currentLang()): string {
  if (!text) return text ?? "";
  const dict = dictionaries[lang];
  const direct = dict.known[text];
  if (direct !== undefined) return direct;

  const cooling = /^The question generator is cooling down\. Try again in (\d+) seconds\.$/.exec(
    text,
  );
  if (cooling) return fill(dict.patterns.rateLimited, { seconds: cooling[1] });

  const download = /^Too many requests\. Try again in (\d+) seconds\.$/.exec(text);
  if (download) return fill(dict.patterns.downloadRateLimited, { seconds: download[1] });

  // Free plan weekly allowance used up (the API sends English with the renewal date as YYYY-MM-DD).
  const weekly =
    /^You have used your (\d+) lectures for this week\. Your allowance renews on (\d{4}-\d{2}-\d{2})\.$/.exec(
      text,
    );
  if (weekly) return fill(dict.uploadQuota.exhausted, { limit: weekly[1], date: weekly[2] });

  // Quota lines generated from the plan limits (PlanResource): any number, three languages.
  const quotaLines: Record<Lang, { weekly: string; minutes: string }> = {
    en: { weekly: "{n} lectures / week", minutes: "Up to {n} minutes per lecture" },
    ar: { weekly: "{n} محاضرات أسبوعيًا", minutes: "حتى {n} دقيقة لكل محاضرة" },
    he: { weekly: "{n} הרצאות בשבוע", minutes: "עד {n} דקות להרצאה" },
  };
  const weeklyLine = /^(\d+) lectures \/ week$/.exec(text);
  if (weeklyLine) return quotaLines[lang].weekly.replace("{n}", weeklyLine[1]);
  const minutesLine = /^Up to (\d+) minutes per lecture$/.exec(text);
  if (minutesLine) return quotaLines[lang].minutes.replace("{n}", minutesLine[1]);

  const en = dictionaries.en.patterns;
  if (text.startsWith(en.failedPrefix)) {
    return dict.patterns.failedPrefix + tx(text.slice(en.failedPrefix.length), lang);
  }
  if (text.startsWith(en.bookFailedPrefix)) {
    return dict.patterns.bookFailedPrefix + tx(text.slice(en.bookFailedPrefix.length), lang);
  }
  return text;
}

/** Same contract as `errorMessage` in `@/lib/api`, but known API phrases are translated. */
export function errorMessage(cause: unknown, fallback: string) {
  return cause instanceof ApiError && cause.message ? tx(cause.message) : fallback;
}

/** The dictionary for a language, for code that runs outside the language provider. */
export function appText(lang: Lang = currentLang()): AppDict {
  return dictionaries[lang];
}

/** App-shell and dashboard strings for the current UI language. */
export function useAppT() {
  const { lang, dir } = useI18n();
  const t = dictionaries[lang];
  return { t, lang, dir, nav: (label: string) => t.nav[label] ?? label };
}
