<?php

namespace App\Integrations\Guide;

/**
 * Environment-specific URLs, built from trusted application configuration ONLY (never from the request, never typed
 * into the source). Staging, production and local therefore each show their own values, and a staging URL can never
 * leak into production instructions.
 */
final class UrlContext
{
    /** @return array<string, string> token => value, usable as {token} inside guide text. */
    public static function tokens(): array
    {
        $api = rtrim((string) config('app.url'), '/');
        $front = rtrim((string) config('app.frontend_url'), '/');
        $reverb = (array) config('broadcasting.connections.reverb.options', []);
        $scheme = (string) ($reverb['scheme'] ?? 'https');
        $host = (string) ($reverb['host'] ?? '');

        return [
            'api_url' => $api,
            'frontend_url' => $front,
            'ws_host' => $host,
            'ws_url' => $host !== '' ? ($scheme === 'https' ? 'wss' : 'ws').'://'.$host : '',
            'google_callback' => rtrim((string) config('services.google.redirect'), '/') ?: $api.'/api/v1/auth/google/callback',
            'webhook_whatsapp' => $api.'/api/v1/webhooks/whatsapp',
            'webhook_payments' => $api.'/api/v1/public/webhooks/payments',
        ];
    }

    /** Replaces every {token} in the given value (string or nested arrays of strings). */
    public static function resolve(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($v) => self::resolve($v), $value);
        }
        if (! is_string($value) || ! str_contains($value, '{')) {
            return $value;
        }
        $tokens = self::tokens();

        return preg_replace_callback('/\{([a-z_]+)\}/', fn ($m) => array_key_exists($m[1], $tokens) ? ($tokens[$m[1]] !== '' ? $tokens[$m[1]] : $m[0]) : $m[0], $value);
    }
}
