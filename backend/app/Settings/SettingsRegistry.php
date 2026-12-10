<?php

namespace App\Settings;

/**
 * Catalogue of every business setting an administrator may change without a developer.
 *
 * Each definition is the single description of a setting: its group, type, validation, recommended default and the
 * `config()` path the business code already reads. PlatformSettings applies the saved (or default) value to that path at boot,
 * so the existing server-side logic enforces it with no second source of truth. Infrastructure settings (keys, DB, queue, CORS,
 * secrets) are NEVER registered here: they stay in env/config or in the encrypted Integration Registry.
 *
 * Fields: group, type (bool|int|decimal|enum|string|multi), label, help, default, config (path), to_config (optional
 * converter name), min/max, options, impact (normal|financial|privacy: needs explicit confirmation + optional effective date),
 * provisional (true = business rule not verified by accounting/legal; shown as such), requires (setting key that must be on).
 */
class SettingsRegistry
{
    public const GROUPS = [
        'plans' => 'Plans and Subscriptions',
        'payments' => 'Payments and Financial Settings',
        'students' => 'Student Settings',
        'providers' => 'Provider Settings',
        'ai' => 'AI Settings',
        'communication' => 'Communication Settings',
        'localization' => 'Language and Localization',
        'content' => 'Branding and Website Content',
        'privacy' => 'Privacy and Platform Policies',
        'features' => 'Feature Management',
    ];

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        static $defs = null;

        return $defs ??= self::build();
    }

    public static function find(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    private static function build(): array
    {
        $d = [];
        $add = function (string $key, array $def) use (&$d): void {
            $d[$key] = $def + ['key' => $key, 'impact' => 'normal', 'provisional' => false, 'config' => null, 'to_config' => null];
        };

        // ---- Plans and Subscriptions (A-3). Per-plan limits (lectures per week, minutes per lecture, document fair use) live on the plan itself: Admin > Plans.
        $add('plans.week_starts_on', ['group' => 'plans', 'type' => 'enum', 'label' => 'Week starts on', 'help' => 'The weekly lecture allowance renews at 00:00 on this day (in the platform time zone). Unused lectures never carry over.', 'default' => 'sunday', 'options' => ['sunday' => 'Sunday', 'monday' => 'Monday', 'saturday' => 'Saturday'], 'config' => 'services.lectures.week_starts_on']);
        $add('plans.count_documents_in_quota', ['group' => 'plans', 'type' => 'bool', 'label' => 'Count PDF and text uploads in the weekly lecture allowance', 'help' => 'Off (recommended): only recordings use the weekly lectures. Documents are protected by the separate fair-use limit below.', 'default' => false, 'config' => 'services.lectures.count_documents_in_quota']);
        $add('plans.access_after_cancel', ['group' => 'plans', 'type' => 'enum', 'label' => 'Access after a subscription is cancelled', 'help' => 'Cancelling always stops future renewal. This chooses whether access continues until the paid period ends or stops at once.', 'default' => 'until_period_end', 'options' => ['until_period_end' => 'Until the paid period ends', 'immediate' => 'Immediately'], 'config' => 'billing.access_after_cancel', 'impact' => 'financial']);

        // ---- Payments and Financial Settings (B-1..B-6, M2-07). Calculation only: no gateway is activated by any of these.
        $add('payments.vat_rate_percent', ['group' => 'payments', 'type' => 'decimal', 'label' => 'VAT rate (%)', 'help' => 'Confirmed by the client: 18 %.', 'default' => 18, 'min' => 0, 'max' => 50, 'config' => 'billing.vat_rate_bps', 'to_config' => 'percent_to_bps', 'impact' => 'financial']);
        $add('payments.vat_mode', ['group' => 'payments', 'type' => 'enum', 'label' => 'Do displayed prices include VAT?', 'help' => 'Included: the price a buyer sees already contains VAT. Added: VAT is added on top at checkout.', 'default' => 'inclusive', 'options' => ['inclusive' => 'Prices include VAT', 'exclusive' => 'VAT is added on top'], 'config' => 'billing.vat_mode', 'impact' => 'financial', 'provisional' => true]);
        $add('payments.vat_on_processing_fee', ['group' => 'payments', 'type' => 'bool', 'label' => 'Charge VAT on the payment-processing fee', 'help' => 'Ask your accountant. Off until verified.', 'default' => false, 'config' => 'billing.vat_applies_to_processing_fee', 'impact' => 'financial', 'provisional' => true]);
        $add('payments.processing_fee_percent', ['group' => 'payments', 'type' => 'decimal', 'label' => 'Payment-processing fee (%)', 'help' => 'The gateway fee that the buyer pays. Leave 0 until a gateway and its fee table are approved.', 'default' => 0, 'min' => 0, 'max' => 20, 'config' => 'billing.processing_fee_bps', 'to_config' => 'percent_to_bps', 'impact' => 'financial', 'provisional' => true]);
        $add('payments.processing_fee_fixed_minor', ['group' => 'payments', 'type' => 'int', 'label' => 'Fixed processing fee per payment (minor units, e.g. cents)', 'help' => 'Leave 0 until a gateway fee table is approved.', 'default' => 0, 'min' => 0, 'max' => 100000, 'config' => 'billing.processing_fee_fixed_minor', 'impact' => 'financial', 'provisional' => true]);
        $add('payments.currencies', ['group' => 'payments', 'type' => 'multi', 'label' => 'Currencies buyers can pay in', 'help' => 'Confirmed by the client: USD and ILS.', 'default' => ['USD', 'ILS'], 'options' => ['USD' => 'US dollar (USD)', 'ILS' => 'Israeli shekel (ILS)'], 'config' => 'billing.currencies', 'impact' => 'financial']);
        $add('payments.chat_package_max_messages', ['group' => 'payments', 'type' => 'int', 'label' => 'Largest chat message package a provider may offer', 'help' => 'Upper limit for the number of messages in one package offer.', 'default' => 1000, 'min' => 1, 'max' => 100000, 'config' => 'chat_packages.max_messages']);

        $add('payments.default_currency', ['group' => 'payments', 'type' => 'enum', 'label' => 'Default currency', 'help' => 'Shown first when a buyer has not chosen one. Must be one of the supported currencies.', 'default' => 'ILS', 'options' => ['ILS' => 'Israeli shekel (ILS)', 'USD' => 'US dollar (USD)'], 'config' => 'billing.default_currency']);
        $add('payments.commission_base', ['group' => 'payments', 'type' => 'enum', 'label' => 'What the platform commission is calculated on', 'help' => 'Net of VAT: the commission % is taken from the price without VAT (recommended). Shown price: taken from the full price the buyer sees.', 'default' => 'net_of_vat', 'options' => ['net_of_vat' => 'Price without VAT', 'shown_price' => 'Full shown price'], 'config' => 'billing.commission_base', 'impact' => 'financial', 'provisional' => true]);
        $add('payments.vat_on_commission', ['group' => 'payments', 'type' => 'bool', 'label' => 'Add VAT on Talimi\'s commission', 'help' => 'Shows VAT on the commission amount on the provider statement. It never changes what the buyer pays. Off until your accountant verifies it.', 'default' => false, 'config' => 'billing.vat_on_commission', 'impact' => 'financial', 'provisional' => true]);
        $add('payments.rounding', ['group' => 'payments', 'type' => 'enum', 'label' => 'Rounding of each amount', 'help' => 'How a fraction of the smallest currency unit is rounded. Each component is rounded once so totals always add up.', 'default' => 'half_up', 'options' => ['half_up' => 'Half up (standard)', 'down' => 'Always down', 'up' => 'Always up'], 'config' => 'billing.rounding', 'impact' => 'financial']);
        $add('payments.fx_source', ['group' => 'payments', 'type' => 'enum', 'label' => 'Exchange-rate source', 'help' => 'Where the USD/ILS rate comes from. The rate used is stored with every transaction. No conversion happens until a payment provider supplies a rate.', 'default' => 'provider_rate_at_payment', 'options' => ['provider_rate_at_payment' => 'Payment provider rate at payment', 'bank_of_israel_daily' => 'Bank of Israel daily rate', 'fixed_admin_rate' => 'Fixed rate set by an administrator'], 'config' => 'billing.fx.source', 'impact' => 'financial', 'provisional' => true]);
        $add('payments.fx_lock', ['group' => 'payments', 'type' => 'enum', 'label' => 'When the exchange rate is fixed', 'help' => 'The moment after which the rate for a purchase no longer changes.', 'default' => 'at_payment', 'options' => ['at_checkout' => 'When checkout starts', 'at_payment' => 'When payment is made', 'at_payout' => 'When the provider is paid'], 'config' => 'billing.fx.lock', 'impact' => 'financial', 'provisional' => true]);
        $add('payments.fx_fixed_rate', ['group' => 'payments', 'type' => 'decimal', 'label' => 'Fixed rate: ILS per 1 USD', 'help' => 'Used only when the source is "Fixed rate". 0 means not set.', 'default' => 0, 'min' => 0, 'max' => 100, 'config' => 'billing.fx.fixed_rate_ils_per_usd', 'impact' => 'financial', 'provisional' => true]);

        // ---- Refunds and cancellation (B-5). Calculation and policy only: no refund is ever sent to a gateway from here.
        $add('refunds.provider_cancel_full_refund', ['group' => 'payments', 'type' => 'bool', 'label' => 'Provider cancels a session: full refund to the buyer', 'help' => 'Recommended on. If off, a provider cancellation goes to manual review.', 'default' => true, 'config' => 'billing.refunds.provider_cancel_full_refund', 'impact' => 'financial']);
        $add('refunds.completed_session', ['group' => 'payments', 'type' => 'enum', 'label' => 'Session already held', 'help' => 'No routine refund by default. Legal consumer rights and dispute rules still apply and are handled by an administrator.', 'default' => 'none', 'options' => ['none' => 'No routine refund', 'manual_review' => 'Review each request manually'], 'config' => 'billing.refunds.completed_session', 'impact' => 'financial', 'provisional' => true]);
        $add('refunds.window_days', ['group' => 'payments', 'type' => 'int', 'label' => 'Days a buyer may ask for a refund', 'help' => 'Counted from the payment. Does not apply when the provider cancels.', 'default' => 7, 'min' => 0, 'max' => 365, 'config' => 'billing.refunds.window_days', 'impact' => 'financial', 'provisional' => true]);
        $add('refunds.commission_reversal', ['group' => 'payments', 'type' => 'enum', 'label' => 'Commission on a refund', 'help' => 'Proportional: Talimi returns the same share of its commission as the share of the price that is refunded.', 'default' => 'proportional', 'options' => ['proportional' => 'Return proportionally', 'full' => 'Return all of it', 'none' => 'Keep it'], 'config' => 'billing.refunds.commission_reversal', 'impact' => 'financial']);
        $add('refunds.processing_fee', ['group' => 'payments', 'type' => 'enum', 'label' => 'Payment-processing fee on a refund', 'help' => 'Whether the buyer also gets the processing fee back. Gateways usually keep it.', 'default' => 'not_refunded', 'options' => ['not_refunded' => 'Not refunded', 'refunded' => 'Refunded'], 'config' => 'billing.refunds.processing_fee', 'impact' => 'financial', 'provisional' => true]);
        $add('refunds.chat_package', ['group' => 'payments', 'type' => 'enum', 'label' => 'Chat message packages', 'help' => 'Because messages are not counted automatically, the recommended rule is a manual review by an administrator.', 'default' => 'manual_review', 'options' => ['none' => 'No refund', 'unused_proportional' => 'Refund the unused share', 'manual_review' => 'Review manually'], 'config' => 'billing.refunds.chat_package', 'impact' => 'financial', 'provisional' => true]);

        // ---- Student Settings (D-3)
        $add('students.minimum_age', ['group' => 'students', 'type' => 'int', 'label' => 'Minimum age to register', 'help' => 'New accounts must confirm they are at least this age. Recommended: 18. Check your safeguarding and legal duties before lowering it.', 'default' => 18, 'min' => 13, 'max' => 99, 'config' => 'platform.minimum_age', 'impact' => 'privacy']);

        // ---- Offers and assistant rules (previously fixed in code)
        $add('payments.offer_max_open', ['group' => 'payments', 'type' => 'int', 'label' => 'Open offers a provider may have in one conversation', 'help' => 'Stops a provider from flooding a student with offers. Recommended: 3.', 'default' => 3, 'min' => 1, 'max' => 20, 'config' => 'platform.offers.max_open_per_conversation']);
        $add('payments.offer_max_slots', ['group' => 'payments', 'type' => 'int', 'label' => 'Time slots in one booking offer', 'help' => 'The most alternative times a provider can put in one booking offer. Recommended: 5.', 'default' => 5, 'min' => 1, 'max' => 20, 'config' => 'platform.offers.max_booking_slots']);
        $add('payments.offer_max_amount', ['group' => 'payments', 'type' => 'int', 'label' => 'Largest single payment request (in USD/ILS units)', 'help' => 'A provider cannot ask for more than this in one payment request. Recommended: 10000. Existing requests are not changed.', 'default' => 10000, 'min' => 1, 'max' => 1000000, 'impact' => 'financial', 'config' => 'platform.offers.max_payment_amount_major']);
        $add('ai.dismissed_suppress_days', ['group' => 'ai', 'type' => 'int', 'label' => 'Days a dismissed assistant suggestion stays hidden', 'help' => 'After a student dismisses a suggestion the assistant does not repeat it for this many days. Recommended: 14.', 'default' => 14, 'min' => 1, 'max' => 90, 'config' => 'platform.assistant.dismissed_suppress_days']);
        $add('ai.assistant_horizon_days', ['group' => 'ai', 'type' => 'int', 'label' => 'How many days ahead the assistant looks', 'help' => 'The assistant considers deadlines and sessions within this many days. Recommended: 14.', 'default' => 14, 'min' => 1, 'max' => 60, 'config' => 'platform.assistant.horizon_days']);

        // ---- Provider Settings (C-1, C-2)
        $add('providers.rate_chat_meetings', ['group' => 'providers', 'type' => 'bool', 'label' => 'Allow ratings after Zoom meetings started from chat (without a booking)', 'help' => 'Off (recommended): only booked and completed sessions can be rated. When on, a student can rate a chat meeting only if both people joined, the meeting is completed and it was not rated before.', 'default' => false, 'config' => 'platform.rate_chat_meetings']);
        $add('providers.earnings_pending_label_en', ['group' => 'providers', 'type' => 'string', 'label' => 'Earnings label for completed, not yet paid sessions (English)', 'help' => 'Shown on the provider earnings screen. Unpaid amounts are never shown as received.', 'default' => 'Pending', 'config' => 'platform.earnings_labels.pending.en']);
        $add('providers.earnings_pending_label_ar', ['group' => 'providers', 'type' => 'string', 'label' => 'Same label in Arabic', 'help' => 'Leave the recommended text unless a native reviewer suggests another.', 'default' => 'قيد الانتظار', 'config' => 'platform.earnings_labels.pending.ar']);
        $add('providers.earnings_pending_label_he', ['group' => 'providers', 'type' => 'string', 'label' => 'Same label in Hebrew', 'help' => 'Leave the recommended text unless a native reviewer suggests another.', 'default' => 'ממתין', 'config' => 'platform.earnings_labels.pending.he']);
        $add('providers.earnings_expected_label_en', ['group' => 'providers', 'type' => 'string', 'label' => 'Earnings label for accepted future sessions (English)', 'help' => 'Shown for sessions that are accepted but not held or paid yet.', 'default' => 'Expected', 'config' => 'platform.earnings_labels.expected.en']);
        $add('providers.earnings_expected_label_ar', ['group' => 'providers', 'type' => 'string', 'label' => 'Same label in Arabic', 'help' => 'Leave the recommended text unless a native reviewer suggests another.', 'default' => 'متوقع', 'config' => 'platform.earnings_labels.expected.ar']);
        $add('providers.earnings_expected_label_he', ['group' => 'providers', 'type' => 'string', 'label' => 'Same label in Hebrew', 'help' => 'Leave the recommended text unless a native reviewer suggests another.', 'default' => 'צפוי', 'config' => 'platform.earnings_labels.expected.he']);

        // ---- Language and localization (G-1, G-4, G-5). Brand spellings are provisional until the client sends the official ones; Arabic/Hebrew wording still needs native review (separate task).
        $add('localization.brand_name_en', ['group' => 'localization', 'type' => 'string', 'label' => 'Brand name in English', 'help' => 'Shown beside the logo and in the browser title. One spelling everywhere.', 'default' => 'Talimi', 'provisional' => true, 'config' => 'platform.localization.brand.en']);
        $add('localization.brand_name_ar', ['group' => 'localization', 'type' => 'string', 'label' => 'Brand name in Arabic', 'help' => 'Arabic transliteration shown beside the logo for Arabic visitors.', 'default' => 'تعليمي', 'provisional' => true, 'config' => 'platform.localization.brand.ar']);
        $add('localization.brand_name_he', ['group' => 'localization', 'type' => 'string', 'label' => 'Brand name in Hebrew', 'help' => 'Hebrew transliteration shown beside the logo for Hebrew visitors.', 'default' => 'תלימי', 'provisional' => true, 'config' => 'platform.localization.brand.he']);
        $add('localization.default_language_mode', ['group' => 'localization', 'type' => 'enum', 'label' => 'Language a first-time visitor sees', 'help' => 'Browser language: Arabic, Hebrew or English when the browser uses one of them, otherwise English. A visitor who picks a language keeps it.', 'default' => 'browser', 'options' => ['browser' => 'Follow the browser language', 'en' => 'Always English', 'ar' => 'Always Arabic', 'he' => 'Always Hebrew'], 'config' => 'platform.localization.default_language_mode']);
        $add('localization.date_format', ['group' => 'localization', 'type' => 'enum', 'label' => 'Numeric date format (English pages)', 'help' => 'How numeric dates are written for English visitors. Arabic and Hebrew keep their own day/month/year order.', 'default' => 'dmy', 'options' => ['dmy' => '31/12/2026 (day/month/year)', 'ymd' => '2026-12-31 (year-month-day)', 'mdy' => '12/31/2026 (month/day/year)'], 'config' => 'platform.localization.date_format']);
        $add('localization.currency_symbol_position', ['group' => 'localization', 'type' => 'enum', 'label' => 'Currency symbol position', 'help' => 'Before the number ($25) or after it (25 $). Applies to prices on the public pricing page.', 'default' => 'before', 'options' => ['before' => 'Before the amount', 'after' => 'After the amount'], 'config' => 'platform.localization.currency_symbol_position']);

        // ---- Website content (I-5, I-7, I-8). Empty text = the built-in wording is used. Nothing is invented: testimonials, partner logos, statistics, outstanding-student pages, an AI-training statement, integration lists and demo videos are NOT rendered anywhere until real, approved content exists.
        foreach (['en' => 'English', 'ar' => 'Arabic', 'he' => 'Hebrew'] as $l => $name) {
            $add("content.hero_subtitle_$l", ['group' => 'content', 'type' => 'text', 'label' => "Home page introduction under the headline ($name)", 'help' => 'The sentence below the main headline. Recommended: describe only what the product does today (record or upload, then summaries and study tools). Leave empty to use the built-in text.', 'default' => '', 'provisional' => true, 'config' => "platform.content.hero_subtitle.$l"]);
            $add("content.about_text_$l", ['group' => 'content', 'type' => 'text', 'label' => "About page story ($name)", 'help' => 'Short, factual text shown at the top of the About page. Write only things that are true today. Leave empty to use the built-in text.', 'default' => '', 'provisional' => true, 'config' => "platform.content.about_text.$l"]);
            $add("content.support_hours_$l", ['group' => 'content', 'type' => 'string', 'label' => "Support hours ($name)", 'help' => 'For example "Sunday to Thursday, 09:00-17:00 (Israel time)". Shown on the Contact page only when filled in. Do not promise response times you cannot keep.', 'default' => '', 'config' => "platform.content.support_hours.$l"]);
        }

        // ---- E-mail and communication (H-1). Sender name/address and the SMTP/CRM credentials stay in Admin > Integrations (single source).
        $add('communication.support_email', ['group' => 'communication', 'type' => 'string', 'label' => 'Support e-mail address', 'help' => 'Where people can reach the team. Contact-form messages are e-mailed here when the e-mail integration has no recipient of its own; they are always stored in the admin inbox. Leave empty if you have no address yet.', 'default' => '', 'format' => 'email', 'config' => 'platform.communication.support_email']);
        $add('communication.email_categories', ['group' => 'communication', 'type' => 'multi', 'label' => 'Notification e-mails Talimi sends', 'help' => 'Untick a kind to stop sending its e-mails to everyone. In-app notifications are not affected, and each person can still turn kinds off for themselves.', 'default' => ['summaries', 'sessions', 'messages', 'community', 'account'], 'options' => ['summaries' => 'Lecture summaries ready', 'sessions' => 'Bookings, sessions and meetings', 'messages' => 'Messages and offers', 'community' => 'Community discussions', 'account' => 'Account and other notices'], 'config' => 'platform.communication.email_categories']);

        $add('communication.email_greeting_en', ['group' => 'communication', 'type' => 'string', 'label' => 'E-mail greeting (English)', 'help' => 'First line of notification e-mails. {name} is replaced by the recipient\'s name; if they have no name the greeting is left out. Leave empty to use the recommended text.', 'default' => 'Hi {name},', 'provisional' => true, 'config' => 'platform.communication.email.greeting.en']);
        $add('communication.email_footer_en', ['group' => 'communication', 'type' => 'text', 'label' => 'E-mail footer (English)', 'help' => 'Short text at the bottom of every notification e-mail, above the link to notification settings. Do not make promises about delivery or response times.', 'default' => 'You\'re receiving this because you have a Talimi account. You can manage which e-mails you get in your notification settings.', 'provisional' => true, 'config' => 'platform.communication.email.footer.en']);
        $add('communication.email_greeting_ar', ['group' => 'communication', 'type' => 'string', 'label' => 'E-mail greeting (Arabic)', 'help' => 'First line of notification e-mails. {name} is replaced by the recipient\'s name; if they have no name the greeting is left out. Leave empty to use the recommended text.', 'default' => 'مرحبًا {name}،', 'provisional' => true, 'config' => 'platform.communication.email.greeting.ar']);
        $add('communication.email_footer_ar', ['group' => 'communication', 'type' => 'text', 'label' => 'E-mail footer (Arabic)', 'help' => 'Short text at the bottom of every notification e-mail, above the link to notification settings. Do not make promises about delivery or response times.', 'default' => 'وصلتك هذه الرسالة لأن لديك حسابًا في تعليمي. يمكنك اختيار الرسائل التي تصلك من إعدادات الإشعارات.', 'provisional' => true, 'config' => 'platform.communication.email.footer.ar']);
        $add('communication.email_greeting_he', ['group' => 'communication', 'type' => 'string', 'label' => 'E-mail greeting (Hebrew)', 'help' => 'First line of notification e-mails. {name} is replaced by the recipient\'s name; if they have no name the greeting is left out. Leave empty to use the recommended text.', 'default' => 'שלום {name},', 'provisional' => true, 'config' => 'platform.communication.email.greeting.he']);
        $add('communication.email_footer_he', ['group' => 'communication', 'type' => 'text', 'label' => 'E-mail footer (Hebrew)', 'help' => 'Short text at the bottom of every notification e-mail, above the link to notification settings. Do not make promises about delivery or response times.', 'default' => 'קיבלת הודעה זו כי יש לך חשבון בתלימי. אפשר לבחור אילו הודעות לקבל בהגדרות ההתראות.', 'provisional' => true, 'config' => 'platform.communication.email.footer.he']);

        // ---- WhatsApp group summaries (F-1). Only admin-approved groups with an active admin-granted membership are ever summarised.
        $add('communication.whatsapp_max_messages_per_summary', ['group' => 'communication', 'type' => 'int', 'label' => 'Most WhatsApp messages in one summary', 'help' => 'A summary uses at most this many of the newest messages in the chosen dates. Older ones are left out. A lower number costs less AI usage.', 'default' => 1000, 'min' => 50, 'max' => 5000, 'config' => 'platform.whatsapp.max_messages_per_summary']);
        $add('communication.whatsapp_max_days', ['group' => 'communication', 'type' => 'int', 'label' => 'Longest date range for a WhatsApp summary (days)', 'help' => 'Students cannot ask for a summary over a longer period than this.', 'default' => 30, 'min' => 1, 'max' => 90, 'config' => 'platform.whatsapp.max_days']);

        // ---- AI Settings (E-1, M4-12)
        $add('ai.sensitive_filters_enabled', ['group' => 'ai', 'type' => 'bool', 'label' => 'Allow sensitive provider preferences (such as gender) only when a student asks', 'help' => 'When on, the assistant may apply a student\'s explicit request, using only details a provider supplied voluntarily and consented to. Never inferred from names, photos or AI guesses, never shown publicly, never used to rank or exclude automatically. Keep off until privacy review is done.', 'default' => false, 'config' => 'assistant_matching.sensitive_filters_enabled', 'impact' => 'privacy', 'provisional' => true]);

        // ---- Language and Localization (G-4)
        $add('localization.timezone', ['group' => 'localization', 'type' => 'enum', 'label' => 'Platform time zone', 'help' => 'Used for the calendar and the weekly lecture renewal.', 'default' => 'Asia/Jerusalem', 'options' => ['Asia/Jerusalem' => 'Israel (Asia/Jerusalem)', 'UTC' => 'UTC', 'Europe/London' => 'London', 'Asia/Dubai' => 'Dubai'], 'config' => 'app.calendar_timezone']);

        return $d;
    }
}
