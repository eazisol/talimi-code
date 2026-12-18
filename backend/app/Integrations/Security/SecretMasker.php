<?php

namespace App\Integrations\Security;

/**
 * Safe previews of credentials: "abcd••••••••••wxyz". Only a long secret shows a few leading and trailing
 * characters; a short one (a password, a token under 16 characters) is fully masked. The preview never
 * contains more than 8 characters of the original.
 */
class SecretMasker
{
    public const DOT = '•';

    public static function mask(?string $secret): string
    {
        $secret = (string) $secret;
        $length = mb_strlen($secret);
        if ($length === 0) {
            return '';
        }
        if ($length < 16) {
            return str_repeat(self::DOT, 10);
        }

        $edge = $length >= 32 ? 4 : 3;

        return mb_substr($secret, 0, $edge).str_repeat(self::DOT, 10).mb_substr($secret, -$edge);
    }

    /** True when a submitted value is a masked placeholder (it must never be stored as a credential). */
    public static function looksMasked(string $value): bool
    {
        return str_contains($value, self::DOT) || preg_match('/^\*{4,}$/', $value) === 1;
    }
}
