<?php

/*
 * CORS is configured from the environment.
 *
 *   CORS_ALLOWED_ORIGINS          comma-separated exact origins; when set (non-blank) it
 *                                 REPLACES the default origin list.
 *   CORS_ALLOWED_ORIGIN_PATTERNS  comma-separated regexes (e.g. #^https://.*\.example\.com$#);
 *                                 when set it REPLACES the default pattern list. Invalid
 *                                 regexes are skipped (and logged) so they cannot break requests.
 *
 * A bare "*" is never honoured: this API uses credentials, and "*" with credentials is
 * invalid/unsafe. Such entries are dropped; if nothing valid is left, the defaults apply.
 *
 * Outside production, any http://localhost:<port> and http://127.0.0.1:<port> is also
 * allowed so local development and E2E work on arbitrary ports. In production the
 * localhost origins are never part of the defaults.
 */
$csv = static function (?string $value): array {
    if ($value === null || trim($value) === '') {
        return [];
    }

    return array_values(array_filter(
        array_map('trim', explode(',', $value)),
        static fn (string $item): bool => $item !== '',
    ));
};

// The container's 'env' binding does not exist yet while config files are first loaded;
// fall back to APP_ENV (unset means production, the safe default).
$isProduction = app()->bound('env')
    ? app()->environment('production')
    : strtolower((string) env('APP_ENV', 'production')) === 'production';

$defaultOrigins = [
    'https://beta.talimi.co',
    'https://talimi.co',
    'https://www.talimi.co',
    'https://talilmi-ai-study-nexus.lovable.app',
    'https://talilmi-learn-flow.lovable.app',
    'capacitor://localhost',
];

$defaultPatterns = [
    '#^https://.*\.lovable\.app$#',
    '#^https://.*\.lovableproject\.com$#',
    '#^https://.*\.talimi\.co$#',
];

$origins = array_values(array_filter(
    $csv(env('CORS_ALLOWED_ORIGINS')),
    static fn (string $origin): bool => $origin !== '*',
));
if ($origins === []) {
    $origins = $defaultOrigins;
}

$patterns = [];
foreach ($csv(env('CORS_ALLOWED_ORIGIN_PATTERNS')) as $pattern) {
    if (@preg_match($pattern, '') === false) {
        try {
            \Illuminate\Support\Facades\Log::warning('Ignoring invalid CORS_ALLOWED_ORIGIN_PATTERNS entry.', ['pattern' => $pattern]);
        } catch (\Throwable) {
            // Logging is best-effort while config is loading.
        }

        continue;
    }
    $patterns[] = $pattern;
}
if ($patterns === []) {
    $patterns = $defaultPatterns;
}

if (! $isProduction) {
    $patterns[] = '#^http://(localhost|127\.0\.0\.1)(:\d+)?$#';
}

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $origins,

    'allowed_origins_patterns' => $patterns,

    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Content-Type',
        'Idempotency-Key',
        'Origin',
        'X-Requested-With',
        'X-Socket-ID',
        'X-Talimi-Lang',
        'X-XSRF-TOKEN',
    ],

    'exposed_headers' => [],

    // Seconds a browser may cache a preflight. 0 forced an extra OPTIONS round trip before every
    // API call; browsers cap this (Chrome 2h, Firefox 24h), so 600 is a safe, short default.
    'max_age' => (int) env('CORS_MAX_AGE', 600),

    'supports_credentials' => true,

];
