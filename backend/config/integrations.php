<?php

/*
|--------------------------------------------------------------------------
| Integration Management framework
|--------------------------------------------------------------------------
| See docs/integrations/ARCHITECTURE.md. Nothing in this file is editable from the Admin UI: it is the
| infrastructure side of the module (the encryption keys, the guard rails and the retention policy).
*/

return [

    /*
     | Dedicated master keys for the encrypted credential store. They live ONLY in the server environment
     | (never in the database, never in the Admin UI, and they are not APP_KEY).
     |
     |   INTEGRATIONS_ENCRYPTION_KEYS="v1:base64:....,v2:base64:...."   (every key still needed to decrypt)
     |   INTEGRATIONS_ENCRYPTION_CURRENT=v2                              (the key new secrets are written with)
     |
     | Generate a key with `php artisan integrations:keys generate`. Without a usable key the module refuses to
     | store or read a secret (fail secure) and the Admin page says so.
     */
    'encryption' => [
        'keys' => (string) env('INTEGRATIONS_ENCRYPTION_KEYS', ''),
        'current' => (string) env('INTEGRATIONS_ENCRYPTION_CURRENT', ''),
        'cipher' => 'aes-256-gcm',
    ],

    /*
     | Separate configurations per deployment environment, so a copied database never activates another
     | environment's credentials. Defaults to APP_ENV.
     */
    'environment' => env('INTEGRATIONS_ENVIRONMENT') ?: env('APP_ENV', 'production'),

    /*
     | SMTP hosts an administrator may select, in addition to the host the server environment already uses.
     | Comma separated; exact hosts only. Read here (not with env() in app code) so config:cache stays safe.
     */
    'smtp_allowed_hosts' => (string) env('INTEGRATIONS_SMTP_ALLOWED_HOSTS', ''),

    // Seconds a password re-confirmation stays valid for sensitive actions (replace, activate, disable, rollback).
    'reauth_ttl' => (int) env('INTEGRATIONS_REAUTH_TTL', 600),

    // Connection tests: attempts per admin per integration per minute.
    'test_rate_limit' => (int) env('INTEGRATIONS_TEST_RATE_LIMIT', 6),

    // Health results older than this many minutes are shown as "stale".
    'health_stale_minutes' => (int) env('INTEGRATIONS_HEALTH_STALE_MINUTES', 1440),

    /*
     | Retention. Retired credential versions are kept so a rollback is possible, but not forever: after this
     | many days a superseded version's secrets are erased (the version row and its audit trail stay).
     */
    'retention' => [
        'superseded_secret_days' => (int) env('INTEGRATIONS_SECRET_RETENTION_DAYS', 90),
        'keep_superseded_versions' => (int) env('INTEGRATIONS_KEEP_VERSIONS', 5),
        'test_result_days' => 90,
        'error_days' => 90,
    ],

    // Provider tests may only talk to hosts matched here (host => allowed ports). See EndpointGuard.
    'egress' => [
        'timeout_seconds' => 10,
        'max_response_bytes' => 1_000_000,
        'allow_private_hosts' => (bool) env('INTEGRATIONS_ALLOW_PRIVATE_HOSTS', false),
        // Optional PEM file of trusted CA certificates (e.g. on Windows PHP without curl.cainfo). TLS verification is ALWAYS on; this only
        // tells it where the trusted roots are. Never a way to switch verification off.
        'ca_bundle' => (string) env('INTEGRATIONS_CA_BUNDLE', ''),
    ],

    /*
     | The Admin account created by ADMIN_SEED_EMAIL is the platform owner and holds every integrations.*
     | permission. Any other admin needs an explicit grant made on the server:
     |   php artisan integrations:grant-permission someone@example.com integrations.view integrations.test
     | There is deliberately no Admin UI for granting these permissions.
     */
    'owner_email' => env('ADMIN_SEED_EMAIL', 'admin@talimi.co'),

    'permissions' => [
        'integrations.view',
        'integrations.configure',
        'integrations.test',
        'integrations.activate',
        'integrations.disable',
        'integrations.rollback',
        'integrations.audit',
    ],

    /*
     | Variables that belong to the infrastructure, not to a third-party integration. They are NEVER editable
     | from the Admin page and no provider definition may map a field onto them (an architectural test
     | enforces this). Listed so the exception is documented in one place.
     */
    'protected_env' => [
        'APP_KEY', 'APP_ENV', 'APP_DEBUG', 'APP_URL', 'INTEGRATIONS_ENCRYPTION_KEYS', 'INTEGRATIONS_ENCRYPTION_CURRENT',
        'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
        'REDIS_CLIENT', 'REDIS_HOST', 'REDIS_PASSWORD', 'REDIS_PORT', 'CACHE_STORE', 'QUEUE_CONNECTION',
        'SESSION_DRIVER', 'SESSION_SECURE_COOKIE', 'SANCTUM_STATEFUL_DOMAINS', 'CORS_ALLOWED_ORIGINS',
        'CORS_ALLOWED_ORIGIN_PATTERNS', 'ADMIN_SEED_EMAIL', 'ADMIN_SEED_PASSWORD', 'INTEGRATIONS_CA_BUNDLE', 'FILESYSTEM_DISK',
        'BROADCAST_CONNECTION', 'MAIL_MAILER_INFRA', 'FRONTEND_URL', 'LOG_CHANNEL', 'LOG_LEVEL',
    ],

    // Only set to true by the test suite: registers the demonstration provider used to prove extensibility.
    'register_demo_provider' => false,
];
