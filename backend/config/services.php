<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
        // Seconds an interactive /calendar/sync may spend calling Google before
        // handing the remainder to the queue. Keep it comfortably below the web
        // server's read timeout, or the request dies as a gateway 502.
        'calendar_sync_budget' => (float) env('GOOGLE_CALENDAR_SYNC_BUDGET', 15),
        // Endpoints are configurable so a local stub can stand in for Google in
        // tests; the defaults are Google's real URLs.
        'api_base' => env('GOOGLE_API_BASE', 'https://www.googleapis.com'),
        'oauth_token_url' => env('GOOGLE_OAUTH_TOKEN_URL', 'https://oauth2.googleapis.com/token'),
        'oauth_revoke_url' => env('GOOGLE_OAUTH_REVOKE_URL', 'https://oauth2.googleapis.com/revoke'),
        'oauth_auth_url' => env('GOOGLE_OAUTH_AUTH_URL', 'https://accounts.google.com/o/oauth2/v2/auth'),

        // Drive -> lecture import. Client approved on 2026-11-27, so it is ON by default (an administrator can still switch it off
        // in Admin > Integrations > Google Drive). Audio/video follow the lecture allow-list; PDF and plain text/Markdown are
        // imported as document lectures.
        'drive' => [
            'import_enabled' => (bool) env('DRIVE_IMPORT_ENABLED', true),
            'import_lock_wait' => 20, // seconds a second import of the same file waits for the first one
            'import_max_bytes' => (int) (env('DRIVE_IMPORT_MAX_BYTES') ?: env('LECTURE_MAX_UPLOAD_SIZE', 150 * 1024 * 1024)),
            'import_mime_allowlist' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env(
                    'DRIVE_IMPORT_MIME_ALLOWLIST',
                    'audio/mpeg,audio/wav,audio/mp4,audio/aac,audio/ogg,audio/x-m4a,audio/mp3,audio/x-wav,audio/webm,video/mp4,video/webm,application/ogg,application/pdf,text/plain,text/markdown'
                ))
            ))),
        ],
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        // Overridable so a local stub can stand in for the provider (batch 4 mocked-provider contract).
        'base_url' => rtrim((string) env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com'), '/'),
        // Seconds an interactive (summary/quiz/glossary/Ask AI) generateContent call may take.
        'generate_timeout' => (int) env('GEMINI_GENERATE_TIMEOUT', 300),
        // Interactive calls (Ask AI, rewrite, graph, quiz, glossary) must end before the web server's own request limit.
        'interactive_timeout' => (int) env('GEMINI_INTERACTIVE_TIMEOUT', 50),
        // Google retires model ids: `gemini-2.0-flash` now 404s with a pointer to its
        // replacement. Both of these are overridable so a retirement can be handled by
        // changing .env, without waiting on a deploy.
        'summary_model' => env('GEMINI_SUMMARY_MODEL', 'gemini-3.6-flash'),
        'summary_fallback_models' => env('GEMINI_SUMMARY_FALLBACK_MODELS', 'gemini-3.6-flash,gemini-3.7-flash,gemini-3.5-flash'),
        'transcribe_model' => env('GEMINI_TRANSCRIBE_MODEL', 'gemini-3.5-transcribe'),
        'transcribe_fallback_models' => env('GEMINI_TRANSCRIBE_FALLBACK_MODELS', 'gemini-3.5-transcribe,gemini-3.6-flash,gemini-3.7-flash,gemini-3.5-flash'),
        // Opt-in: let a failed transcription model fall back to a general chat model. Those bill per token
        // (audio is ~32 tokens/s) rather than as a dedicated transcription model, so it is OFF by default:
        // with it off, only fallbacks that are themselves transcribe models are tried.
        'transcribe_allow_general_fallback' => (bool) filter_var(env('GEMINI_TRANSCRIBE_ALLOW_GENERAL_FALLBACK', false), FILTER_VALIDATE_BOOLEAN),
        'file_poll_attempts' => (int) env('GEMINI_FILE_POLL_ATTEMPTS', 180),
        'file_poll_seconds' => (int) env('GEMINI_FILE_POLL_SECONDS', 5),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'base_url' => rtrim((string) env('OPENAI_BASE_URL', 'https://api.openai.com/v1'), '/'),
        'chat_timeout' => (int) env('OPENAI_CHAT_TIMEOUT', 300),
        'transcribe_model' => env('OPENAI_TRANSCRIBE_MODEL', 'gpt-transcribe'),
        'transcribe_timeout' => (int) env('OPENAI_TRANSCRIBE_TIMEOUT', 900),
        'transcribe_max_file_size' => (int) env('OPENAI_TRANSCRIBE_MAX_FILE_SIZE', 25 * 1024 * 1024),
        'summary_model' => env('OPENAI_SUMMARY_MODEL', 'gpt-4o-mini'),
    ],

    // Interactive AI cost controls (batch 4). Both default OFF: enabling them is a client decision.
    'ai_limits' => [
        // When true, POST /ask refuses requests that carry no owned summary_id (a bare selection is billable text).
        'ask_requires_summary' => (bool) env('AI_ASK_REQUIRES_SUMMARY', false),
        // Per-user cap of interactive AI calls (ask, quiz, glossary, assistant) per calendar day. 0 = unlimited.
        'daily_interactive_calls' => (int) env('AI_DAILY_INTERACTIVE_CALLS', 0),
        // How many times a lecture may be re-queued (every 5 minutes) after provider outages/timeouts
        // before it fails with a clear reason. 6 = about 30 minutes of waiting. Each re-queue also gets
        // the job's own 3 attempts.
        'provider_outage_max_reschedules' => max(0, (int) env('AI_PROVIDER_OUTAGE_MAX_RESCHEDULES', 6)),
    ],

    'lectures' => [
        'rescue_queued_after' => (int) env('LECTURE_RESCUE_QUEUED_AFTER', 45),

        // true (default): a stalled lecture is re-queued from a GET only when the queue looks starved.
        'rescue_via_queue_only' => (bool) filter_var(env('LECTURE_RESCUE_VIA_QUEUE_ONLY', true), FILTER_VALIDATE_BOOLEAN),

        // Largest lecture audio a student may upload, in bytes. Anything above the
        // web server's own body limit has to arrive through the chunked endpoints.
        'max_upload_size' => (int) env('LECTURE_MAX_UPLOAD_SIZE', 150 * 1024 * 1024),

        // Size of a single part in a chunked upload. Kept well under the usual
        // 8-20MB PHP post_max_size so no single request can be rejected.
        'upload_chunk_size' => (int) env('LECTURE_UPLOAD_CHUNK_SIZE', 5 * 1024 * 1024),

        // How long an unfinished chunked upload is kept before it can be swept.
        'upload_ttl_hours' => (int) env('LECTURE_UPLOAD_TTL_HOURS', 24),

        // CLIENT DECISION (audit AUD-P2-015): when on, a free-plan lecture whose length
        // can neither be probed from the file nor taken from the client is refused
        // instead of slipping past the per-lecture cap. Off = current behaviour.
        'reject_unknown_duration' => (bool) env('LECTURE_REJECT_UNKNOWN_DURATION', false),

        // Free plan policy (client decision 2026-11-27): 3 lectures per week, 120 minutes per lecture. The previous monthly
        // minutes ledger was removed. The week runs Sunday 00:00 to Saturday 23:59:59 in the calendar timezone (a proposal the
        // client has not explicitly confirmed; both values are configurable).
        'count_documents_in_quota' => false,
        'free_document_ai_per_month' => 30,
        'free_max_lecture_minutes' => (int) env('LECTURE_FREE_MAX_MINUTES', 120),
        'free_uploads_per_week' => (int) env('LECTURE_FREE_UPLOADS_PER_WEEK', 3),
        'week_starts_on' => env('LECTURE_WEEK_STARTS_ON', 'sunday'),
        'quota_timezone' => env('LECTURE_QUOTA_TIMEZONE'),
    ],

    /*
     | Which AI provider to use for transcription, summarization, flashcards, and quiz generation.
     | Accepted values: "gemini" (default) | "openai"
     */
    'summary_model' => env('SUMMARY_MODEL', 'gemini'),

    /*
     | Optional per-capability provider assignment (transcription, summary, flashcards, quiz, glossary, ask,
     | rewrite, graph) => "gemini" | "openai". Empty = every capability uses the active provider above.
     | Managed from Admin > Integrations > AI provider settings; there is no environment variable for it.
     */
    'ai_capabilities' => [],

    /*
     | Hard size cap for a summary saved through PUT /summaries/{id} (characters of
     | content_markdown; content_html gets twice that). Hardening only.
     */
    'summary' => [
        'max_content_chars' => (int) env('SUMMARY_MAX_CONTENT_CHARS', 200000),
    ],

    /*
     | Payments. No real payment provider (PSP) is integrated yet.
     | - fake: when true, checkout orders are confirmed without taking money and
     |   grant the plan immediately. Off by default and NEVER honoured when
     |   APP_ENV=production (see PaymentService::fakePaymentsEnabled()).
     | - webhook_secret: shared secret for POST /api/v1/public/webhooks/payments.
     |   Unset = webhook disabled (404). When set, callers must send
     |   X-Talimi-Signature: hex(HMAC-SHA256(raw request body, secret)).
     */
    'payments' => [
        'fake' => (bool) env('PAYMENTS_FAKE', false) && env('APP_ENV') !== 'production',
        'webhook_secret' => env('PAYMENTS_WEBHOOK_SECRET') ?: null,
    ],

    /*
     | Transactional email goes through the WebXceed CRM endpoint rather than a
     | Laravel mail driver. Set TALIMI_EMAIL_ENABLED=false to silence it locally.
     */
    'talimi_email' => [
        'enabled' => env('TALIMI_EMAIL_ENABLED', true),
        'endpoint' => env('TALIMI_EMAIL_ENDPOINT', 'https://crm.webxceed.com/api/send-email'),
        // No default: the key must come from the environment. Empty = emails are skipped.
        'api_key' => env('TALIMI_EMAIL_API_KEY', ''),
        'from' => env('TALIMI_EMAIL_FROM', 'Talimi'),
        'from_name' => env('TALIMI_EMAIL_FROM_NAME', 'Talimi'),
        // Where public contact-form messages are e-mailed. Empty = they are only stored for the admin inbox.
        'contact_to' => env('TALIMI_CONTACT_TO', ''),
        'timeout' => (int) env('TALIMI_EMAIL_TIMEOUT', 15),

        // Emails send in-process by default so they work with no queue worker.
        // Turn this on only if `php artisan queue:work` is definitely running —
        // it buys retries, at the cost of silence when the worker is down.
        'queue' => (bool) env('TALIMI_EMAIL_QUEUE', false),
    ],

    /*
     | Direct messages. Open by default (anyone may start a conversation); the audit
     | (AUD-P2-012) suggests restricting it, which is a client decision, so it is opt-in.
     */
    'messaging' => [
        // Long-poll hold time (seconds, max 20). Single-threaded dev servers (php artisan serve on
        // Windows) stall every other request while a poll is open: set 1-2 there.
        'poll_timeout' => (int) env('MESSAGING_POLL_TIMEOUT', 20),
    ],

    /*
    | Provider offers inside a conversation (booking offers and payment requests). A payment request never charges
    | anything: gateway, currency, commission, tax and refund rules are pending with the client.
    */
    'offers' => [
        'expiry_days' => (int) env('CHAT_OFFER_EXPIRY_DAYS', 7),
    ],

    /*
     | Batch 9 / CM-B9 — WhatsApp integration via Green API (green-api.com).
     |
     | Live integration is BLOCKED until credentials are supplied.
     | Set WHATSAPP_INTEGRATION_ENABLED=true only after the instance is provisioned.
     |
     | Credential keys (never commit real values — keep in .env only):
     |   GREEN_API_ID_INSTANCE  — numeric instance ID from your Green API dashboard
     |   GREEN_API_TOKEN        — apiToken for that instance
     |   GREEN_API_WEBHOOK_SECRET — the Green API "webhookUrlToken": Green API sends it as
     |                              `Authorization: Bearer <token>` on every webhook (it does NOT sign bodies)
     |
     | Archive note: getChatHistory is capped at 1 000 messages per call. Pre-integration
     | history is NOT available. Never promise unlimited archive to users.
     */
    'whatsapp' => [
        'enabled'        => (bool) env('WHATSAPP_INTEGRATION_ENABLED', false),
        'id_instance'    => env('GREEN_API_ID_INSTANCE', ''),
        'api_token'      => env('GREEN_API_TOKEN', ''),
        'api_url'        => env('GREEN_API_API_URL', 'https://api.green-api.com'),
        'webhook_secret' => env('GREEN_API_WEBHOOK_SECRET', ''),
        'timeout'        => (int) env('GREEN_API_TIMEOUT', 30),
        // Calling code used for numbers written without a country code ("050..."). ASSUMPTION: the client has not named the
        // supported countries; numbers without a trunk zero and without a country code are never guessed.
        'default_country_code' => env('WHATSAPP_DEFAULT_COUNTRY_CODE', '972'),
    ],

    /*
     | Zoom (Server-to-Server OAuth) for chat video meetings. Managed in Admin > Integrations; business code reads
     | config('services.zoom.*') only. Credentials stay in the encrypted settings store (never commit real values):
     |   ZOOM_ACCOUNT_ID, ZOOM_CLIENT_ID, ZOOM_CLIENT_SECRET, ZOOM_WEBHOOK_SECRET_TOKEN
     | Live use is BLOCKED until the owner supplies a Zoom app, licensed hosts and the webhook secret token.
     */
    'zoom' => [
        'enabled'              => (bool) env('ZOOM_INTEGRATION_ENABLED', false),
        'account_id'           => env('ZOOM_ACCOUNT_ID', ''),
        'client_id'            => env('ZOOM_CLIENT_ID', ''),
        'client_secret'        => env('ZOOM_CLIENT_SECRET', ''),
        'webhook_secret_token' => env('ZOOM_WEBHOOK_SECRET_TOKEN', ''),
        'host_emails'          => env('ZOOM_HOST_EMAILS', ''),
        'max_duration_minutes' => (int) env('ZOOM_MAX_DURATION_MINUTES', 60),
        'recording_enabled'    => (bool) env('ZOOM_RECORDING_ENABLED', false),
        'timeout'              => (int) env('ZOOM_TIMEOUT', 20),
        'api_url'              => env('ZOOM_API_URL', 'https://api.zoom.us/v2'),
        'oauth_url'            => env('ZOOM_OAUTH_URL', 'https://zoom.us/oauth/token'),
    ],

    /*
     | Stripe (test mode first). Filled by the Integration Registry from Admin > Integrations; business code reads config() only.
     | `live_allowed` is NOT editable from the integration page: live keys are refused until the owner enables it in Platform Settings
     | (payments.stripe_live_allowed) after business verification.
     */
    'stripe' => [
        'enabled'         => (bool) env('STRIPE_ENABLED', false),
        // The environment NEW payments use. Credentials of the two environments are separate and never mixed.
        'mode'            => env('STRIPE_MODE', 'test'),
        'test' => [
            'secret_key'      => env('STRIPE_TEST_SECRET_KEY', ''),
            'publishable_key' => env('STRIPE_TEST_PUBLISHABLE_KEY', ''),
            'webhook_secret'  => env('STRIPE_TEST_WEBHOOK_SECRET', ''),
        ],
        'live' => [
            'secret_key'      => env('STRIPE_LIVE_SECRET_KEY', ''),
            'publishable_key' => env('STRIPE_LIVE_PUBLISHABLE_KEY', ''),
            'webhook_secret'  => env('STRIPE_LIVE_WEBHOOK_SECRET', ''),
        ],
        'statement_descriptor' => env('STRIPE_STATEMENT_DESCRIPTOR', ''),
        'timeout'         => (int) env('STRIPE_TIMEOUT', 20),
        'api_url'         => env('STRIPE_API_URL', 'https://api.stripe.com'),
        'live_allowed'    => false,
    ],

    /*
     | Batch 9 / G5–G6 assistant architecture flags (credentials configured after staging).
     | - personal_context: when true, chat may append the student's private planner context
     |   (assignments, goals, calendar, sessions) to the model prompt only.
     | - wellbeing_enabled: platform kill-switch for soft study-balance tips. Default OFF.
     |   Tips also require per-user wellbeing_suggestions_enabled + wellbeing_consented_at.
     */
    'assistant' => [
        'personal_context' => (bool) env('ASSISTANT_PERSONAL_CONTEXT', true),
        'wellbeing_enabled' => (bool) env('ASSISTANT_WELLBEING_ENABLED', false),
    ],

];
