<?php

// Values applied from Admin > Platform Settings (see App\Settings\SettingsRegistry). Defaults are the client-authorised recommendations.
return [
    'minimum_age' => 18, // registration requires a confirmation of at least this age
    'rate_chat_meetings' => false, // C-2: ratings after Zoom meetings started from chat (no booking)
    'earnings_labels' => [
        'pending' => ['en' => 'Pending', 'ar' => 'قيد الانتظار', 'he' => 'ממתין'],
        'expected' => ['en' => 'Expected', 'ar' => 'متوقع', 'he' => 'צפוי'],
    ],
    'localization' => [
        'brand' => ['en' => 'Talimi', 'ar' => 'تعليمي', 'he' => 'תלימי'],
        'default_language_mode' => 'browser',
        'date_format' => 'dmy',
        'currency_symbol_position' => 'before',
    ],
    'content' => [
        'hero_subtitle' => ['en' => '', 'ar' => '', 'he' => ''],
        'about_text' => ['en' => '', 'ar' => '', 'he' => ''],
        'support_hours' => ['en' => '', 'ar' => '', 'he' => ''],
    ],
    'offers' => [
        'max_open_per_conversation' => 3,   // M-6: open offers a provider may have in one conversation
        'max_booking_slots' => 5,           // M-6: time slots in one booking offer
        'max_payment_amount_major' => 10000, // M-6: largest single payment request, in major units (USD/ILS)
    ],
    'assistant' => [
        'dismissed_suppress_days' => 14,    // M-6: how long a dismissed recommendation stays hidden
        'horizon_days' => 14,               // M-6: how far ahead the assistant looks
    ],
    'communication' => [
        'email' => [
            'greeting' => ['en' => 'Hi {name},', 'ar' => 'مرحبًا {name}،', 'he' => 'שלום {name},'],
            'footer' => [
                'en' => "You're receiving this because you have a Talimi account. You can manage which e-mails you get in your notification settings.",
                'ar' => 'وصلتك هذه الرسالة لأن لديك حسابًا في تعليمي. يمكنك اختيار الرسائل التي تصلك من إعدادات الإشعارات.',
                'he' => 'קיבלת הודעה זו כי יש לך חשבון בתלימי. אפשר לבחור אילו הודעות לקבל בהגדרות ההתראות.',
            ],
        ],
        'support_email' => '',   // H-1: shown to users and used as contact-form recipient when the e-mail integration has none
        'email_categories' => ['summaries', 'sessions', 'messages', 'community', 'account'], // H-1: notification e-mails the platform sends
    ],
    'whatsapp' => [
        'max_messages_per_summary' => 1000, // F-1: newest N messages of the range go into one summary
        'max_days' => 30,                   // F-1: longest date range a student may request
    ],
];
