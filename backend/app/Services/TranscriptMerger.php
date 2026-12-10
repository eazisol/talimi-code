<?php

namespace App\Services;

/**
 * Joins the transcripts of consecutive audio windows that overlap by a few seconds.
 *
 * Each window after the first starts a little BEFORE the previous one ended, so a word cut at the boundary is heard whole by the
 * next window and the boundary text appears twice. The repeated words are removed by matching the tail of the text so far with the
 * head of the next part (case, punctuation and the 0-2 words that may be cut or re-heard differently are ignored). Words are only
 * ever dropped from the NEXT part's repeated head or from the last 0-2 words of the previous part when the next part repeats them
 * in full; with no confident match nothing is dropped (a rare repeated phrase is safer than lost speech).
 */
class TranscriptMerger
{
    public const MIN_MATCH_WORDS = 3;

    public const HEAD_WINDOW_WORDS = 80;

    public const MAX_TAIL_SKIP = 2;

    /** @param  array<int, string>  $parts transcripts in recording order (empty strings are silent chunks) */
    public static function merge(array $parts): string
    {
        $words = [];

        foreach ($parts as $part) {
            $next = preg_split('/\s+/u', trim((string) $part), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            if ($next === []) {
                continue;
            }

            $words = $words === [] ? $next : self::join($words, $next);
        }

        return implode(' ', $words);
    }

    /**
     * @param  array<int, string>  $a words so far
     * @param  array<int, string>  $b words of the next window
     * @return array<int, string>
     */
    private static function join(array $a, array $b): array
    {
        $normA = array_map([self::class, 'norm'], $a);
        $normB = array_map([self::class, 'norm'], $b);
        $headLimit = min(count($normB), self::HEAD_WINDOW_WORDS);
        $best = null; // [k, skipA, j]

        for ($skip = 0; $skip <= self::MAX_TAIL_SKIP; $skip++) {
            $end = count($normA) - $skip;

            for ($k = min($end, $headLimit); $k >= self::MIN_MATCH_WORDS; $k--) {
                $tail = array_slice($normA, $end - $k, $k);

                for ($j = 0; $j + $k <= $headLimit; $j++) {
                    if (array_slice($normB, $j, $k) === $tail) {
                        // Prefer the longest repeated run, then the one needing the least trimming.
                        if ($best === null || $k > $best[0] || ($k === $best[0] && $skip < $best[1])) {
                            $best = [$k, $skip, $j];
                        }
                        break;
                    }
                }
            }
        }

        if ($best === null) {
            return array_merge($a, $b);
        }

        [$k, $skip, $j] = $best;

        return array_merge(array_slice($a, 0, count($a) - $skip), array_slice($b, $j + $k));
    }

    private static function norm(string $word): string
    {
        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $word) ?? '');
    }
}
