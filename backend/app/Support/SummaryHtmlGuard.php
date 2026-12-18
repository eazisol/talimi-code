<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Second pass over summary HTML that HTMLPurifier has already cleaned.
 *
 * Purify decides which tags and attributes may exist; this decides where an image or link may point:
 *
 *  - <img> may only show an image Talimi itself stored for the summary or a small inline
 *    PNG/JPEG/GIF data URI. Our own images are always rewritten to ONE canonical path
 *    (`/api/v1/summary-images/<summary id>/<uuid>.<ext>`); the files live on the private disk and the
 *    API hands out short-lived signed URLs for them (see SummaryImageUrls). Any other address is removed,
 *    because an external image is a tracking pixel for everyone who opens or shares the summary, and the
 *    PDF renderer must never fetch a URL chosen by a user (SSRF).
 *  - SVG is never allowed (not as an upload, not as data:image/svg+xml): it can carry script.
 *  - Links may be http, https or mailto only; data: links are dropped.
 *
 * The input is Purify output (lowercase tags, double-quoted attributes), which is what makes the
 * simple tag matching below reliable. It is idempotent, so it is safe to run again before rendering.
 */
class SummaryHtmlGuard
{
    /** Largest inline image we keep (characters of the data URI). */
    public const MAX_DATA_URI = 2_000_000;

    /** Path under which the app serves a stored summary image (always behind a signed, expiring URL). */
    public const ROUTE_PREFIX = '/api/v1/summary-images/';

    /** Private storage folder for summary images (disk `local`; never web-reachable). */
    public const DIRECTORY = 'summary-images';

    private const KEY_PATTERN = '#^\d+/[A-Za-z0-9\-]+\.(png|jpe?g|gif|webp)$#i';

    public static function restrict(?string $html): ?string
    {
        if ($html === null || $html === '') {
            return $html;
        }

        $html = preg_replace_callback('/<img\b[^>]*>/i', function (array $m) {
            return self::canonicalImageTag($m[0]);
        }, $html) ?? $html;

        // Drop any href that is not http(s) or mailto (data:, vbscript:, ...).
        return preg_replace_callback('/\shref="([^"]*)"/i', function (array $m) {
            $url = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
            $scheme = strtolower((string) parse_url(trim($url), PHP_URL_SCHEME));

            return in_array($scheme, ['', 'http', 'https', 'mailto'], true) && ! preg_match('/^\s*(data|javascript|vbscript):/i', $url)
                ? $m[0]
                : '';
        }, $html) ?? $html;
    }

    /**
     * "<summary id>/<uuid>.<ext>" when $src points at one of OUR stored images, in any of its spellings:
     * the canonical route path, a signed/expiring URL for it, or the legacy public-disk path. Null otherwise.
     * Only the path is looked at: a foreign host with the same path would be rewritten to our own route,
     * which serves nothing unless that exact file exists, so nothing external is ever fetched.
     */
    public static function imageKey(string $src): ?string
    {
        $path = (string) parse_url(html_entity_decode($src, ENT_QUOTES | ENT_HTML5), PHP_URL_PATH);
        $legacy = (string) parse_url(Storage::disk('public')->url(self::DIRECTORY.'/'), PHP_URL_PATH);

        foreach (array_filter([self::ROUTE_PREFIX, $legacy]) as $prefix) {
            if (str_starts_with($path, $prefix)) {
                $key = substr($path, strlen($prefix));

                return preg_match(self::KEY_PATTERN, $key) ? $key : null;
            }
        }

        return null;
    }

    /** Where the file for a key lives (private disk first, legacy public disk until it has been moved), or null. */
    public static function pathForKey(string $key): ?string
    {
        if (! preg_match(self::KEY_PATTERN, $key)) {
            return null;
        }
        $private = Storage::disk('local')->path(self::DIRECTORY.'/'.$key);
        if (is_file($private)) {
            return $private;
        }
        $legacy = Storage::disk('public')->path(self::DIRECTORY.'/'.$key);

        return is_file($legacy) ? $legacy : null;
    }

    /** Resolves one of our own image URLs (any spelling) to its file on disk, or null. */
    public static function localPathFor(string $src): ?string
    {
        $key = self::imageKey($src);

        return $key ? self::pathForKey($key) : null;
    }

    /** The canonical path stored in the HTML for a key. */
    public static function canonicalSrc(string $key): string
    {
        return self::ROUTE_PREFIX.$key;
    }

    /** The image tag with a canonical src, an inline raster image kept as is, or '' (dropped). */
    private static function canonicalImageTag(string $tag): string
    {
        if (! preg_match('/\ssrc="([^"]*)"/i', $tag, $m)) {
            return '';
        }
        $src = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);

        if (preg_match('#^data:image/(png|jpe?g|gif);base64,[A-Za-z0-9+/=]+$#i', $src)) {
            return strlen($src) <= self::MAX_DATA_URI ? $tag : '';
        }

        $key = self::imageKey($src);
        if ($key === null) {
            return '';
        }

        return preg_replace('/\ssrc="[^"]*"/i', ' src="'.self::canonicalSrc($key).'"', $tag, 1) ?? '';
    }
}
