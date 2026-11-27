<?php

namespace App\Integrations\Security;

/**
 * Removes anything that looks like a credential from text that may be stored, logged or shown:
 * provider error bodies, exception messages, URLs with keys in the query string, bearer tokens.
 * Known secrets of the integration being handled can be passed in and are removed verbatim as well.
 */
class Redactor
{
    public const PLACEHOLDER = '[redacted]';

    /**
     * @param  array<int, string>  $knownSecrets
     */
    public static function clean(?string $text, array $knownSecrets = [], int $max = 400): string
    {
        $text = (string) $text;
        if ($text === '') {
            return '';
        }

        foreach ($knownSecrets as $secret) {
            if (is_string($secret) && strlen($secret) >= 6) {
                $text = str_replace($secret, self::PLACEHOLDER, $text);
            }
        }

        $patterns = [
            '/(bearer|basic)\s+[A-Za-z0-9\-._~+\/=]{8,}/i' => '$1 '.self::PLACEHOLDER,
            '/([?&](?:key|api_key|apikey|token|access_token|secret|client_secret|password|signature)=)[^&\s"\']+/i' => '$1'.self::PLACEHOLDER,
            '/("(?:api_key|apiKey|token|apiToken|secret|client_secret|password|access_token|refresh_token|private_key)"\s*:\s*")[^"]*(")/i' => '$1'.self::PLACEHOLDER.'$2',
            '/\bAIza[0-9A-Za-z_\-]{20,}/' => self::PLACEHOLDER,
            '/\bsk-[A-Za-z0-9_\-]{16,}/' => self::PLACEHOLDER,
            '/\bAKIA[0-9A-Z]{12,}/' => self::PLACEHOLDER,
            '/\bya29\.[0-9A-Za-z_\-]{20,}/' => self::PLACEHOLDER,
            '/\b[A-Za-z0-9]{40,}\b/' => self::PLACEHOLDER,
        ];
        foreach ($patterns as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        $text = preg_replace('/\s+/', ' ', $text) ?? $text;

        return mb_substr(trim($text), 0, $max);
    }
}
