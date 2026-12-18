<?php

namespace App\Services;

/**
 * Timestamped transcription support (pure functions, no network).
 *
 * The model is asked for a [mm:ss] marker at the start of each paragraph, RELATIVE to the start of the audio window it was
 * given. A chunked run sends every chunk after the first with `overlap_ms` of lead-in audio, so
 *   absolute = chunk.start_ms - chunk.overlap_ms + relative.
 * Parsing is defensive: markers that go backwards, or point past the end of the window, are reported and not trusted
 * (their text is kept, only the time is dropped, so no timestamp is ever invented or guessed). Text heard again in the
 * lead-in (absolute start before the chunk's own start) was already transcribed by the previous chunk and is dropped.
 * Transcripts written before this feature (plain text) are untouched: callers only use this when markers are present.
 */
class TimestampedTranscript
{
    /** @return array{segments: array<int, array{start_ms: ?int, text: string}>, flags: array<int, array{type: string, detail: string}>} */
    public static function parseWindow(string $text, int $windowStartMs, int $windowDurationMs): array
    {
        $flags = [];
        $segments = [];
        $parts = preg_split('/^[ \t]*\[(\d{1,3}:\d{2}(?::\d{2})?)\][ \t]*/m', trim($text), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        // $parts = [preamble, ts1, text1, ts2, text2 ...]
        $preamble = trim((string) ($parts[0] ?? ''));
        if ($preamble !== '') {
            $segments[] = ['start_ms' => null, 'text' => $preamble];
        }
        $lastRel = -1;
        for ($i = 1; $i + 1 <= count($parts) - 1 || $i < count($parts); $i += 2) {
            $ts = $parts[$i] ?? null;
            $body = trim((string) ($parts[$i + 1] ?? ''));
            if ($ts === null) {
                break;
            }
            $relMs = self::toMs($ts);
            $start = $windowStartMs + $relMs;
            if ($relMs < $lastRel) {
                $flags[] = ['type' => 'timestamp_out_of_order', 'detail' => "Marker {$ts} goes back in time; its time was dropped."];
                $start = null;
            } elseif ($windowDurationMs > 0 && $relMs > $windowDurationMs + 5000) {
                $flags[] = ['type' => 'timestamp_beyond_window', 'detail' => "Marker {$ts} is after the end of the audio window; its time was dropped."];
                $start = null;
            } else {
                $lastRel = $relMs;
            }
            if ($body !== '') {
                $segments[] = ['start_ms' => $start, 'text' => $body];
            }
        }

        return ['segments' => $segments, 'flags' => $flags];
    }

    /**
     * @param  iterable<int, array{start_ms: int, overlap_ms: int, duration_ms: int, transcript: ?string}>  $chunks  ordered, done chunks
     * @return array{text: string, segments: array<int, array{start_ms: ?int, text: string}>, flags: array<int, array{type: string, detail: string}>}
     */
    public static function mergeChunks(iterable $chunks): array
    {
        $all = [];
        $flags = [];
        foreach ($chunks as $c) {
            $windowStart = max(0, (int) $c['start_ms'] - (int) $c['overlap_ms']);
            $parsed = self::parseWindow((string) ($c['transcript'] ?? ''), $windowStart, (int) $c['duration_ms'] + (int) $c['overlap_ms']);
            $flags = array_merge($flags, $parsed['flags']);
            foreach ($parsed['segments'] as $s) {
                // Lead-in audio the previous chunk already covered: drop it (only when its time is known).
                if ($s['start_ms'] !== null && $s['start_ms'] < (int) $c['start_ms'] && $all !== []) {
                    continue;
                }
                $all[] = $s;
            }
        }

        // Global order + duplicates.
        $out = [];
        $lastStart = -1;
        $lastNorm = null;
        foreach ($all as $s) {
            $norm = mb_strtolower(preg_replace('/\s+/u', ' ', $s['text']) ?? '');
            if ($norm === $lastNorm) {
                $flags[] = ['type' => 'duplicate_segment', 'detail' => 'An identical consecutive segment was removed.'];

                continue;
            }
            if ($s['start_ms'] !== null) {
                if ($s['start_ms'] < $lastStart) {
                    $flags[] = ['type' => 'timestamp_out_of_order', 'detail' => 'A segment started before the previous one; its time was dropped.'];
                    $s['start_ms'] = null;
                } else {
                    $lastStart = $s['start_ms'];
                }
            }
            $out[] = $s;
            $lastNorm = $norm;
        }

        return ['text' => self::render($out), 'segments' => $out, 'flags' => $flags];
    }

    /** Coverage check: flags long stretches of the recording with no timed segment. */
    public static function coverageFlags(array $segments, int $totalMs, int $maxGapMs = 180000): array
    {
        $times = array_values(array_filter(array_map(fn ($s) => $s['start_ms'], $segments), fn ($t) => $t !== null));
        $flags = [];
        $prev = 0;
        foreach (array_merge($times, [$totalMs]) as $t) {
            if ($t - $prev > $maxGapMs) {
                $flags[] = ['type' => 'coverage_gap', 'detail' => 'No transcript between '.self::fmt($prev).' and '.self::fmt($t).'.'];
            }
            $prev = max($prev, $t);
        }

        return $flags;
    }

    /** @param array<int, array{start_ms: ?int, text: string}> $segments */
    public static function render(array $segments): string
    {
        return implode("\n\n", array_map(fn ($s) => ($s['start_ms'] === null ? '' : '['.self::fmt($s['start_ms']).'] ').$s['text'], $segments));
    }

    public static function fmt(int $ms): string
    {
        $s = intdiv($ms, 1000);

        return $s >= 3600 ? sprintf('%02d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%02d:%02d', intdiv($s, 60), $s % 60);
    }

    private static function toMs(string $ts): int
    {
        $p = array_map('intval', explode(':', $ts));

        return (count($p) === 3 ? $p[0] * 3600 + $p[1] * 60 + $p[2] : $p[0] * 60 + $p[1]) * 1000;
    }
}
