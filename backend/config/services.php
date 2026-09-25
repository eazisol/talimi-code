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
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        // Google retires model ids: `gemini-2.0-flash` now 404s with a pointer to its
        // replacement. Both of these are overridable so a retirement can be handled by
        // changing .env, without waiting on a deploy.
        'summary_model' => env('GEMINI_SUMMARY_MODEL', 'gemini-3.6-flash'),
        'summary_fallback_models' => env('GEMINI_SUMMARY_FALLBACK_MODELS', 'gemini-3.6-flash,gemini-3.7-flash,gemini-3.5-flash'),
        'transcribe_model' => env('GEMINI_TRANSCRIBE_MODEL', 'gemini-3.5-transcribe'),
        'transcribe_fallback_models' => env('GEMINI_TRANSCRIBE_FALLBACK_MODELS', 'gemini-3.5-transcribe,gemini-3.6-flash,gemini-3.7-flash,gemini-3.5-flash'),
        'file_poll_attempts' => (int) env('GEMINI_FILE_POLL_ATTEMPTS', 180),
        'file_poll_seconds' => (int) env('GEMINI_FILE_POLL_SECONDS', 5),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'transcribe_model' => env('OPENAI_TRANSCRIBE_MODEL', 'gpt-transcribe'),
        'transcribe_timeout' => (int) env('OPENAI_TRANSCRIBE_TIMEOUT', 900),
        'transcribe_max_file_size' => (int) env('OPENAI_TRANSCRIBE_MAX_FILE_SIZE', 25 * 1024 * 1024),
        'summary_model' => env('OPENAI_SUMMARY_MODEL', 'gpt-4o-mini'),
    ],

    'lectures' => [
        'rescue_queued_after' => (int) env('LECTURE_RESCUE_QUEUED_AFTER', 45),

        // Largest lecture audio a student may upload, in bytes. Anything above the
        // web server's own body limit has to arrive through the chunked endpoints.
        'max_upload_size' => (int) env('LECTURE_MAX_UPLOAD_SIZE', 150 * 1024 * 1024),

        // Size of a single part in a chunked upload. Kept well under the usual
        // 8-20MB PHP post_max_size so no single request can be rejected.
        'upload_chunk_size' => (int) env('LECTURE_UPLOAD_CHUNK_SIZE', 5 * 1024 * 1024),

        // How long an unfinished chunked upload is kept before it can be swept.
        'upload_ttl_hours' => (int) env('LECTURE_UPLOAD_TTL_HOURS', 24),
    ],

    /*
     | Which AI provider to use for transcription, summarization, flashcards, and quiz generation.
     | Accepted values: "gemini" (default) | "openai"
     */
    'summary_model' => env('SUMMARY_MODEL', 'gemini'),

    'payments' => [
        'fake' => env('PAYMENTS_FAKE', true),
    ],

    /*
     | Transactional email goes through the WebXceed CRM endpoint rather than a
     | Laravel mail driver. Set TALIMI_EMAIL_ENABLED=false to silence it locally.
     */
    'talimi_email' => [
        'enabled' => env('TALIMI_EMAIL_ENABLED', true),
        'endpoint' => env('TALIMI_EMAIL_ENDPOINT', 'https://crm.webxceed.com/api/send-email'),
        'api_key' => env('TALIMI_EMAIL_API_KEY', 'a7f3b9d2c1e84f6ab0c9d3e8f2b6a1c4'),
        'from' => env('TALIMI_EMAIL_FROM', 'Talimi'),
        'from_name' => env('TALIMI_EMAIL_FROM_NAME', 'Talimi'),
        'timeout' => (int) env('TALIMI_EMAIL_TIMEOUT', 15),

        // Emails send in-process by default so they work with no queue worker.
        // Turn this on only if `php artisan queue:work` is definitely running —
        // it buys retries, at the cost of silence when the worker is down.
        'queue' => (bool) env('TALIMI_EMAIL_QUEUE', false),
    ],

];
