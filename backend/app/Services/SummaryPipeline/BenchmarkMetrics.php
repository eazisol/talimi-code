<?php

namespace App\Services\SummaryPipeline;

/** Deterministic, offline measures for comparing a generated summary with its source. They are signals, not a verdict on quality. */
class BenchmarkMetrics
{
    /** @return array<string, int|float|null> */
    public static function measure(string $source, string $summary): array
    {
        $srcNums = self::numbers($source);
        $outNums = self::numbers($summary);
        $srcTerms = self::terms($source);
        $outLower = mb_strtolower($summary);

        $covered = array_filter($srcNums, fn ($n) => in_array($n, $outNums, true));
        $termsCovered = array_filter($srcTerms, fn ($t) => str_contains($outLower, mb_strtolower($t)));
        $unsupported = array_diff($outNums, $srcNums);

        return [
            'source_chars' => mb_strlen($source),
            'summary_chars' => mb_strlen($summary),
            'compression_ratio' => mb_strlen($source) > 0 ? round(mb_strlen($summary) / mb_strlen($source), 3) : null,
            'number_recall' => $srcNums ? round(count($covered) / count($srcNums), 3) : null,
            'unsupported_numbers' => count($unsupported),
            'term_recall' => $srcTerms ? round(count($termsCovered) / count($srcTerms), 3) : null,
            'timestamp_links' => preg_match_all('/\(#t=\d+\)/', $summary),
            'table_blocks' => preg_match_all('/^\|.+\|\s*$/m', $summary),
            'diagram_blocks' => preg_match_all('/^```diagram/m', $summary),
            'raw_markers_left' => preg_match_all('/\{\{src:|```|TALIMI[A-Z]+\d+X/', $summary),
        ];
    }

    /** @return list<string> */
    private static function numbers(string $t): array
    {
        preg_match_all('/\d+(?:[.,]\d+)?/u', preg_replace('/\[\d{1,2}:\d{2}(?::\d{2})?\]|\(#t=\d+\)|\{\{src:s\d+\}\}|\bs\d+\b/u', ' ', $t) ?? $t, $m);

        return array_values(array_unique(array_map(fn ($n) => str_replace(',', '.', $n), $m[0])));
    }

    /** Capitalised words, acronyms and words repeated 3+ times (a rough terminology set). @return list<string> */
    private static function terms(string $t): array
    {
        preg_match_all('/\b[A-Z][A-Za-z]{2,}\b|\b\p{L}{6,}\b/u', $t, $m);
        $count = array_count_values(array_map('mb_strtolower', $m[0]));
        $terms = [];
        foreach ($count as $w => $n) {
            if ($n >= 3) {
                $terms[] = $w;
            }
        }

        return array_slice($terms, 0, 60);
    }
}
