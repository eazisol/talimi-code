<?php

namespace App\Support;

/**
 * International phone number normalisation for WhatsApp matching.
 *
 * Result: the number in E.164 digits WITHOUT the plus sign (what Green API uses before "@c.us"), or null when the input
 * is not a plausible number. Accepted spellings: "+972 50-123-4567", "00972501234567", "972501234567" and a national number
 * with a trunk zero ("050-123-4567"), which gets the default country calling code (services.whatsapp.default_country_code,
 * 972 unless configured otherwise: ASSUMPTION, the client has not named the country set).
 */
class PhoneNumber
{
    public static function normalize(?string $raw, ?string $defaultCountryCode = null): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }

        $international = str_starts_with($raw, '+') || str_starts_with(preg_replace('/\D/', '', $raw) ?? '', '00');
        $digits = preg_replace('/\D/', '', $raw) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        if (! $international) {
            $cc = preg_replace('/\D/', '', (string) ($defaultCountryCode ?? config('services.whatsapp.default_country_code', '972')));
            if (str_starts_with($digits, '0')) {
                $digits = $cc.ltrim($digits, '0');          // national format with a trunk zero
            } elseif ($cc !== '' && ! str_starts_with($digits, $cc)) {
                return null;                                  // no country code and no trunk zero: ambiguous, never guess
            }
        }

        // E.164: at most 15 digits, no leading zero; shorter than 8 digits is not a real number
        if (! preg_match('/^[1-9]\d{7,14}$/', $digits)) {
            return null;
        }

        return $digits;
    }

    /** "972501234567@c.us" -> "972501234567"; anything that is not a personal WhatsApp id -> null. */
    public static function fromJid(?string $jid): ?string
    {
        if (! is_string($jid) || ! preg_match('/^(\d{8,15})@c\.us$/', $jid, $m)) {
            return null;
        }

        return $m[1];
    }

    /** "972501234567" -> "+972 •••• 4567": enough for an admin to recognise it, never the whole number. */
    public static function mask(?string $digits): string
    {
        $digits = (string) $digits;
        if (strlen($digits) < 7) {
            return '••••';
        }

        return '+'.substr($digits, 0, 3).' •••• '.substr($digits, -4);
    }
}
