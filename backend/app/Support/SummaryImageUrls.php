<?php

namespace App\Support;

use Illuminate\Support\Facades\URL;

/**
 * Turns the canonical image paths stored in a summary's HTML into short-lived signed URLs when the HTML is
 * handed to a client. A stored image can therefore only be opened by someone the API gave a URL to
 * (the owner, or a visitor of an active share link) and the URL stops working when it expires: a guessed
 * or leaked path alone shows nothing. The browser can use these in <img> (no Authorization header needed).
 *
 * Saving needs no inverse step: SummaryHtmlGuard turns any spelling back into the canonical path.
 */
class SummaryImageUrls
{
    /** Minutes a signed image URL stays valid. Reloading the summary issues fresh ones. */
    public const OWNER_TTL_MINUTES = 360;

    public const SHARE_TTL_MINUTES = 60;

    /** $summaryId: only that summary's own images are signed (a key copied from another summary stays unusable). */
    public static function sign(?string $html, ?int $summaryId = null, int $ttlMinutes = self::OWNER_TTL_MINUTES): ?string
    {
        if ($html === null || $html === '' || ! str_contains($html, '<img')) {
            return $html;
        }

        return preg_replace_callback('/(<img\b[^>]*\ssrc=")([^"]*)(")/i', function (array $m) use ($ttlMinutes, $summaryId) {
            $key = SummaryHtmlGuard::imageKey($m[2]);
            if ($key === null) {
                return $m[0];
            }
            [$summary, $file] = explode('/', $key, 2);
            if ($summaryId !== null && (int) $summary !== $summaryId) {
                return $m[1].'#'.$m[3]; // another summary's image: never signed here
            }
            $url = URL::temporarySignedRoute(
                'summary-images.show',
                now()->addMinutes($ttlMinutes),
                ['summary' => (int) $summary, 'file' => $file],
            );

            return $m[1].htmlspecialchars($url, ENT_QUOTES).$m[3];
        }, $html) ?? $html;
    }
}
