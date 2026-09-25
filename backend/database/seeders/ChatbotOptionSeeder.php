<?php

namespace Database\Seeders;

use App\Models\ChatbotGreeting;
use App\Models\ChatbotOption;
use Illuminate\Database\Seeder;

/**
 * Seeds the Talimi Assistant option tree (v1) in English, Arabic and Hebrew.
 *
 * A role that already has options is left alone, so re-running `db:seed` never
 * discards what an admin has edited in the dashboard. To restore the defaults
 * for a role, delete its rows first:
 *   ChatbotOption::where('role', 'student')->delete();
 */
class ChatbotOptionSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->greetings() as $role => $greeting) {
            ChatbotGreeting::firstOrCreate(['role' => $role], $greeting);
        }

        foreach ($this->tree() as $role => $options) {
            if (ChatbotOption::where('role', $role)->exists()) {
                $this->command?->info("Assistant options for '{$role}' already exist — left untouched.");

                continue;
            }

            $this->insert($role, null, $options);
        }
    }

    /** @param  array<int, array<string, mixed>>  $options */
    private function insert(string $role, ?int $parentId, array $options): void
    {
        foreach (array_values($options) as $index => $option) {
            $node = ChatbotOption::create([
                'parent_id' => $parentId,
                'role' => $role,
                'label' => $option['label'],
                'hint' => $option['hint'] ?? [],
                'icon' => $option['icon'] ?? null,
                'route' => $option['to'] ?? null,
                'sort_order' => $index + 1,
                'is_active' => true,
            ]);

            if (! empty($option['children'])) {
                $this->insert($role, $node->id, $option['children']);
            }
        }
    }

    private function greetings(): array
    {
        return [
            'student' => [
                'title' => [
                    'en' => "Hi, I'm Talimi Assistant",
                    'ar' => 'مرحباً، أنا مساعد تعليمي',
                    'he' => 'היי, אני העוזר של Talimi',
                ],
                'body' => [
                    'en' => "Tell me what you'd like to do and I'll take you there.",
                    'ar' => 'أخبرني بما تريد فعله وسآخذك إلى هناك.',
                    'he' => 'ספר לי מה תרצה לעשות ואקח אותך לשם.',
                ],
            ],
            'mentor' => [
                'title' => [
                    'en' => 'Hi, mentor',
                    'ar' => 'مرحباً أيها المرشد',
                    'he' => 'היי, מנטור',
                ],
                'body' => [
                    'en' => "Pick a task and I'll open the right place for you.",
                    'ar' => 'اختر مهمة وسأفتح لك المكان المناسب.',
                    'he' => 'בחר משימה ואפתח עבורך את המקום הנכון.',
                ],
            ],
            'admin' => [
                'title' => [
                    'en' => 'Admin console assistant',
                    'ar' => 'مساعد لوحة التحكم',
                    'he' => 'עוזר לוח הניהול',
                ],
                'body' => [
                    'en' => 'Choose an area of the platform to manage.',
                    'ar' => 'اختر مجالاً من المنصة لإدارته.',
                    'he' => 'בחר תחום בפלטפורמה לניהול.',
                ],
            ],
        ];
    }

    private function tree(): array
    {
        return [
            'student' => $this->studentOptions(),
            'mentor' => $this->mentorOptions(),
            'admin' => $this->adminOptions(),
        ];
    }

    private function studentOptions(): array
    {
        return [
            [
                'label' => ['en' => 'Turn a lecture into notes', 'ar' => 'حوّل محاضرة إلى ملاحظات', 'he' => 'הפוך הרצאה לסיכום'],
                'hint' => ['en' => 'Record or upload, then get an AI summary', 'ar' => 'سجّل أو ارفع، ثم احصل على ملخص بالذكاء الاصطناعي', 'he' => 'הקלט או העלה, ואז קבל סיכום AI'],
                'icon' => 'Mic',
                'children' => [
                    [
                        'label' => ['en' => 'Record or upload a lecture', 'ar' => 'سجّل أو ارفع محاضرة', 'he' => 'הקלט או העלה הרצאה'],
                        'hint' => ['en' => 'Audio, video or PDF up to 25MB', 'ar' => 'صوت أو فيديو أو PDF حتى 25 ميجابايت', 'he' => 'אודיו, וידאו או PDF עד 25MB'],
                        'icon' => 'Mic',
                        'to' => '/record',
                    ],
                    [
                        'label' => ['en' => 'Read my summaries', 'ar' => 'اقرأ ملخصاتي', 'he' => 'קרא את הסיכומים שלי'],
                        'hint' => ['en' => 'Everything processed so far', 'ar' => 'كل ما تمت معالجته حتى الآن', 'he' => 'כל מה שעובד עד כה'],
                        'icon' => 'FileText',
                        'to' => '/summaries',
                    ],
                    [
                        'label' => ['en' => 'WhatsApp summaries', 'ar' => 'ملخصات واتساب', 'he' => 'סיכומי וואטסאפ'],
                        'hint' => ['en' => 'Summaries sent to your phone', 'ar' => 'ملخصات تُرسل إلى هاتفك', 'he' => 'סיכומים שנשלחים לטלפון שלך'],
                        'icon' => 'MessagesSquare',
                        'to' => '/whatsapp-summaries',
                    ],
                ],
            ],
            [
                'label' => ['en' => 'Study smarter', 'ar' => 'ذاكر بذكاء', 'he' => 'למד בחוכמה'],
                'hint' => ['en' => 'Flashcards, quizzes and spaced repetition', 'ar' => 'بطاقات تعليمية واختبارات ومراجعة متباعدة', 'he' => 'כרטיסיות, בחנים וחזרה מרווחת'],
                'icon' => 'GraduationCap',
                'children' => [
                    [
                        'label' => ['en' => 'Open study tools', 'ar' => 'افتح أدوات المذاكرة', 'he' => 'פתח כלי למידה'],
                        'hint' => ['en' => 'Decks, quizzes, glossary', 'ar' => 'مجموعات البطاقات والاختبارات والمصطلحات', 'he' => 'חפיסות, בחנים, מילון מונחים'],
                        'icon' => 'GraduationCap',
                        'to' => '/study',
                    ],
                    [
                        'label' => ['en' => 'My books', 'ar' => 'كتبي', 'he' => 'הספרים שלי'],
                        'hint' => ['en' => 'Upload a book and summarize chapters', 'ar' => 'ارفع كتاباً ولخّص فصوله', 'he' => 'העלה ספר וסכם פרקים'],
                        'icon' => 'BookMarked',
                        'to' => '/books',
                    ],
                ],
            ],
            [
                'label' => ['en' => 'Get help from a service provider', 'ar' => 'احصل على مساعدة من مزوّد خدمة', 'he' => 'קבל עזרה מנותן שירות'],
                'hint' => ['en' => 'Browse, book and message service providers', 'ar' => 'تصفّح مزوّدي الخدمة واحجز وراسلهم', 'he' => 'עיין, הזמן והתכתב עם נותני שירות'],
                'icon' => 'Users',
                'children' => [
                    [
                        'label' => ['en' => 'Find a service provider', 'ar' => 'ابحث عن مزوّد خدمة', 'he' => 'מצא נותן שירות'],
                        'hint' => ['en' => 'Filter by subject and rating', 'ar' => 'فلتر حسب المادة والتقييم', 'he' => 'סנן לפי נושא ודירוג'],
                        'icon' => 'Users',
                        'to' => '/mentors',
                    ],
                    [
                        'label' => ['en' => 'My sessions', 'ar' => 'جلساتي', 'he' => 'המפגשים שלי'],
                        'hint' => ['en' => 'Upcoming and past bookings', 'ar' => 'الحجوزات القادمة والسابقة', 'he' => 'הזמנות עתידיות וקודמות'],
                        'icon' => 'CalendarClock',
                        'to' => '/sessions',
                    ],
                    [
                        'label' => ['en' => 'Message a service provider', 'ar' => 'راسل مزوّد خدمة', 'he' => 'שלח הודעה לנותן שירות'],
                        'hint' => ['en' => 'Real-time chat', 'ar' => 'محادثة فورية', 'he' => "צ'אט בזמן אמת"],
                        'icon' => 'MessagesSquare',
                        'to' => '/messages',
                    ],
                ],
            ],
            [
                'label' => ['en' => 'My account', 'ar' => 'حسابي', 'he' => 'החשבון שלי'],
                'hint' => ['en' => 'Profile, plan and settings', 'ar' => 'الملف الشخصي والاشتراك والإعدادات', 'he' => 'פרופיל, מנוי והגדרות'],
                'icon' => 'UserCircle',
                'children' => [
                    [
                        'label' => ['en' => 'Edit my profile', 'ar' => 'تعديل ملفي الشخصي', 'he' => 'ערוך את הפרופיל שלי'],
                        'icon' => 'UserCircle',
                        'to' => '/profile',
                    ],
                    [
                        'label' => ['en' => 'Plans & billing', 'ar' => 'الباقات والفواتير', 'he' => 'מסלולים וחיוב'],
                        'icon' => 'CreditCard',
                        'to' => '/pricing',
                    ],
                    [
                        'label' => ['en' => 'Contact support', 'ar' => 'تواصل مع الدعم', 'he' => 'צור קשר עם התמיכה'],
                        'icon' => 'HelpCircle',
                        'to' => '/support',
                    ],
                ],
            ],
        ];
    }

    private function mentorOptions(): array
    {
        return [
            [
                'label' => ['en' => 'Manage my sessions', 'ar' => 'إدارة جلساتي', 'he' => 'ניהול המפגשים שלי'],
                'hint' => ['en' => 'Availability, bookings and calls', 'ar' => 'الأوقات المتاحة والحجوزات والمكالمات', 'he' => 'זמינות, הזמנות ושיחות'],
                'icon' => 'Video',
                'children' => [
                    [
                        'label' => ['en' => 'Upcoming sessions', 'ar' => 'الجلسات القادمة', 'he' => 'מפגשים קרובים'],
                        'icon' => 'Video',
                        'to' => '/mentor/sessions',
                    ],
                    [
                        'label' => ['en' => 'Set my availability', 'ar' => 'حدّد أوقات توفرك', 'he' => 'הגדר את הזמינות שלי'],
                        'hint' => ['en' => 'Weekly hours, timezone, days off', 'ar' => 'الساعات الأسبوعية والمنطقة الزمنية وأيام الإجازة', 'he' => 'שעות שבועיות, אזור זמן, ימי חופש'],
                        'icon' => 'Settings',
                        'to' => '/mentor/settings',
                    ],
                ],
            ],
            [
                'label' => ['en' => 'My students', 'ar' => 'طلابي', 'he' => 'התלמידים שלי'],
                'hint' => ['en' => 'Track progress and reply to messages', 'ar' => 'تابع التقدم وردّ على الرسائل', 'he' => 'עקוב אחר התקדמות והשב להודעות'],
                'icon' => 'Users',
                'children' => [
                    [
                        'label' => ['en' => 'Student list', 'ar' => 'قائمة الطلاب', 'he' => 'רשימת תלמידים'],
                        'icon' => 'Users',
                        'to' => '/mentor/students',
                    ],
                    [
                        'label' => ['en' => 'Inbox', 'ar' => 'صندوق الرسائل', 'he' => 'תיבת הודעות'],
                        'hint' => ['en' => 'Real-time chat with students', 'ar' => 'محادثة فورية مع الطلاب', 'he' => "צ'אט בזמן אמת עם תלמידים"],
                        'icon' => 'MessagesSquare',
                        'to' => '/mentor/messages',
                    ],
                    [
                        'label' => ['en' => 'Reviews about me', 'ar' => 'التقييمات عني', 'he' => 'ביקורות עליי'],
                        'icon' => 'Star',
                        'to' => '/mentor/reviews',
                    ],
                ],
            ],
            [
                'label' => ['en' => 'Earnings & payouts', 'ar' => 'الأرباح والمدفوعات', 'he' => 'רווחים ותשלומים'],
                'hint' => ['en' => "See what you've made this month", 'ar' => 'اطّلع على ما حققته هذا الشهر', 'he' => 'ראה כמה הרווחת החודש'],
                'icon' => 'Wallet',
                'children' => [
                    [
                        'label' => ['en' => 'Earnings dashboard', 'ar' => 'لوحة الأرباح', 'he' => 'לוח הרווחים'],
                        'icon' => 'Wallet',
                        'to' => '/mentor/earnings',
                    ],
                    [
                        'label' => ['en' => 'Mentor overview', 'ar' => 'نظرة عامة للمرشد', 'he' => 'סקירת מנטור'],
                        'icon' => 'LayoutDashboard',
                        'to' => '/mentor',
                    ],
                ],
            ],
            [
                'label' => ['en' => 'Grow my profile', 'ar' => 'طوّر ملفي الشخصي', 'he' => 'פתח את הפרופיל שלי'],
                'hint' => ['en' => 'Public page and community presence', 'ar' => 'الصفحة العامة والحضور في المجتمع', 'he' => 'עמוד ציבורי ונוכחות בקהילה'],
                'icon' => 'UserCircle',
                'children' => [
                    [
                        'label' => ['en' => 'Edit public profile', 'ar' => 'تعديل الملف العام', 'he' => 'ערוך פרופיל ציבורי'],
                        'icon' => 'UserCircle',
                        'to' => '/mentor/profile',
                    ],
                    [
                        'label' => ['en' => 'Post in the community', 'ar' => 'انشر في المجتمع', 'he' => 'פרסם בקהילה'],
                        'hint' => ['en' => 'You post with a Mentor badge', 'ar' => 'تنشر بشارة مرشد', 'he' => 'אתה מפרסם עם תג מנטור'],
                        'icon' => 'MessagesSquare',
                        'to' => '/community',
                    ],
                ],
            ],
        ];
    }

    private function adminOptions(): array
    {
        return [
            [
                'label' => ['en' => 'People', 'ar' => 'الأشخاص', 'he' => 'אנשים'],
                'icon' => 'Users',
                'children' => [
                    ['label' => ['en' => 'Users', 'ar' => 'المستخدمون', 'he' => 'משתמשים'], 'icon' => 'Users', 'to' => '/admin/users'],
                    ['label' => ['en' => 'Mentor verification', 'ar' => 'توثيق المرشدين', 'he' => 'אימות מנטורים'], 'icon' => 'ShieldCheck', 'to' => '/admin/mentors'],
                    ['label' => ['en' => 'Admins', 'ar' => 'المشرفون', 'he' => 'מנהלים'], 'icon' => 'ShieldCheck', 'to' => '/admin/list'],
                ],
            ],
            [
                'label' => ['en' => 'Content & moderation', 'ar' => 'المحتوى والإشراف', 'he' => 'תוכן ופיקוח'],
                'icon' => 'FileText',
                'children' => [
                    ['label' => ['en' => 'Summaries', 'ar' => 'الملخصات', 'he' => 'סיכומים'], 'icon' => 'FileText', 'to' => '/admin/summaries'],
                    ['label' => ['en' => 'Community reports', 'ar' => 'بلاغات المجتمع', 'he' => 'דיווחי קהילה'], 'icon' => 'MessagesSquare', 'to' => '/admin/community'],
                    ['label' => ['en' => 'Feedbacks', 'ar' => 'الملاحظات', 'he' => 'משובים'], 'icon' => 'MessagesSquare', 'to' => '/admin/feedbacks'],
                ],
            ],
            [
                'label' => ['en' => 'Business', 'ar' => 'الأعمال', 'he' => 'עסקים'],
                'icon' => 'CreditCard',
                'children' => [
                    ['label' => ['en' => 'Orders', 'ar' => 'الطلبات', 'he' => 'הזמנות'], 'icon' => 'CreditCard', 'to' => '/admin/orders'],
                    ['label' => ['en' => 'Overview', 'ar' => 'نظرة عامة', 'he' => 'סקירה כללית'], 'icon' => 'LayoutDashboard', 'to' => '/admin'],
                ],
            ],
        ];
    }
}
