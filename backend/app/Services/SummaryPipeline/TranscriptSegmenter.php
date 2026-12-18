<?php

namespace App\Services\SummaryPipeline;

/**
 * Splits a transcript into SOURCE SEGMENTS with stable ids (s1, s2 ...).
 *
 * - If the transcript carries timestamp markers at the start of a line ([hh:mm:ss] / [mm:ss]) each marker
 *   starts a segment and `start` is its offset in seconds.
 * - Otherwise paragraphs are used and `start` stays null: a timestamp is never invented.
 * Long paragraphs are split at sentence boundaries so no segment exceeds $maxChars (multibyte safe).
 */
class TranscriptSegmenter
{
    /** @return array<int, array{id: string, start: ?int, text: string}> */
    public function segment(string $transcript, int $maxChars = 900): array
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $transcript));
        if ($text === '') {
            return [];
        }

        $raw = [];
        if (preg_match('/^\s*\[(?:(\d{1,2}):)?(\d{1,2}):(\d{2})\]/m', $text)) {
            $parts = preg_split('/^\s*(\[(?:\d{1,2}:)?\d{1,2}:\d{2}\])/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
            $pendingStart = null;
            foreach ($parts as $part) {
                if (preg_match('/^\[(?:(\d{1,2}):)?(\d{1,2}):(\d{2})\]$/', trim($part), $m)) {
                    $pendingStart = ((int) ($m[1] ?: 0)) * 3600 + ((int) $m[2]) * 60 + (int) $m[3];

                    continue;
                }
                $raw[] = ['start' => $pendingStart, 'text' => trim($part)];
                $pendingStart = null;
            }
        } else {
            foreach (preg_split('/\n\s*\n/u', $text) ?: [] as $p) {
                $raw[] = ['start' => null, 'text' => trim($p)];
            }
        }

        $out = [];
        $n = 0;
        foreach ($raw as $r) {
            if ($r['text'] === '') {
                continue;
            }
            foreach ($this->split($r['text'], $maxChars) as $i => $piece) {
                $n++;
                // Only the first piece of a timestamped block keeps the offset; later pieces stay unknown.
                $out[] = ['id' => 's'.$n, 'start' => $i === 0 ? $r['start'] : null, 'text' => $piece];
            }
        }

        return $out;
    }

    /** @return array<int, string> */
    private function split(string $text, int $max): array
    {
        if (mb_strlen($text) <= $max) {
            return [$text];
        }
        $sentences = preg_split('/(?<=[.!?؟。])\s+/u', $text) ?: [$text];
        $pieces = [];
        $cur = '';
        foreach ($sentences as $s) {
            while (mb_strlen($s) > $max) { // a single very long sentence
                if ($cur !== '') {
                    $pieces[] = $cur;
                    $cur = '';
                }
                $pieces[] = mb_substr($s, 0, $max);
                $s = mb_substr($s, $max);
            }
            if ($cur !== '' && mb_strlen($cur) + 1 + mb_strlen($s) > $max) {
                $pieces[] = $cur;
                $cur = $s;
            } else {
                $cur = $cur === '' ? $s : $cur.' '.$s;
            }
        }
        if ($cur !== '') {
            $pieces[] = $cur;
        }

        return $pieces;
    }
}
