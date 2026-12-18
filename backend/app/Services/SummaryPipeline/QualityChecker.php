<?php

namespace App\Services\SummaryPipeline;

/**
 * Deterministic, offline quality checks for a generated section. No model call, no network.
 * Flags have a severity: `blocking` (the section is retried) or `warning` (kept and reported).
 * Nothing here "fixes" content silently; it only reports.
 */
class QualityChecker
{
    /** @param array<int, array{id: string, start: ?int, text: string}> $segments */
    public function __construct(private array $segments = [])
    {
    }

    /** @return array<int, array{type: string, severity: string, detail: string}> */
    public function checkSection(string $markdown, string $sourceText, int $minChars): array
    {
        $flags = [];
        $body = trim($markdown);
        if (mb_strlen($body) < $minChars) {
            $flags[] = $this->flag('too_short', 'blocking', 'Section has '.mb_strlen($body)." characters; at least {$minChars} expected.");
        }
        foreach ($this->tableProblems($body) as $d) {
            $flags[] = $this->flag('invalid_table', 'blocking', $d);
        }
        foreach ($this->diagramProblems($body) as $d) {
            $flags[] = $this->flag('invalid_diagram', 'blocking', $d);
        }
        foreach ($this->citationProblems($body) as $d) {
            $flags[] = $this->flag('invalid_citation', 'blocking', $d);
        }
        foreach ($this->unsupportedNumbers($body, $sourceText) as $n) {
            $flags[] = $this->flag('unsupported_number', 'warning', "The number {$n} does not appear in the source material.");
        }
        foreach ($this->unexpandedAbbreviations($body, $sourceText) as $a) {
            $flags[] = $this->flag('abbreviation_not_in_source', 'warning', "The abbreviation {$a} is not in the source and is not expanded.");
        }

        return $flags;
    }

    /**
     * Whole-document checks.
     *
     * @param  array<string, string>  $sections  topic id => markdown
     * @return array<int, array{type: string, severity: string, detail: string}>
     */
    public function checkDocument(array $sections): array
    {
        $flags = [];
        $seen = [];
        foreach ($sections as $id => $md) {
            foreach (preg_split('/\n\s*\n/u', $md) ?: [] as $p) {
                $norm = mb_strtolower(preg_replace('/\s+/u', ' ', trim($p)) ?? '');
                if (mb_strlen($norm) < 80) {
                    continue;
                }
                $h = md5($norm);
                if (isset($seen[$h]) && $seen[$h] !== $id) {
                    $flags[] = $this->flag('duplicated_content', 'warning', "A paragraph in section {$id} repeats one from section {$seen[$h]}.");
                } else {
                    $seen[$h] = $id;
                }
            }
        }

        return $flags;
    }

    /** @return array<int, string> numbers present in the section but absent from the source (digits normalised) */
    public function unsupportedNumbers(string $output, string $source): array
    {
        $src = $this->numbers($source);
        $missing = [];
        foreach ($this->numbers($output) as $n) {
            // Single digits are too common (list numbering, "step 2"): only multi-digit or decimal values count.
            if (mb_strlen($n) < 2 && ! str_contains($n, '.')) {
                continue;
            }
            if (! in_array($n, $src, true)) {
                $missing[$n] = $n;
            }
        }

        return array_values($missing);
    }

    /** @return array<int, string> */
    private function numbers(string $text): array
    {
        $text = strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '٬' => '']);
        $text = preg_replace('/(?<=\d),(?=\d{3}\b)/', '', $text) ?? $text; // 1,000 -> 1000
        $text = preg_replace('/\{\{src:s\d+\}\}/', '', $text) ?? $text;      // citation ids are not numbers
        preg_match_all('/\d+(?:\.\d+)?/', $text, $m);

        return array_values(array_unique($m[0]));
    }

    /** @return array<int, string> */
    private function unexpandedAbbreviations(string $output, string $source): array
    {
        preg_match_all('/\b[A-Z]{2,6}\b/', $output, $m);
        $bad = [];
        foreach (array_unique($m[0]) as $abbr) {
            if (str_contains($source, $abbr)) {
                continue; // lecturer said it: fine
            }
            // Expanded at first mention looks like "Full Name (ABC)".
            if (preg_match('/\([^()]*\b'.preg_quote($abbr, '/').'\b[^()]*\)/u', $output)) {
                continue;
            }
            $bad[] = $abbr;
        }

        return $bad;
    }

    /** @return array<int, string> */
    private function tableProblems(string $md): array
    {
        $problems = [];
        $lines = preg_split('/\n/', $md) ?: [];
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            if (! str_contains($lines[$i], '|') || ! isset($lines[$i + 1]) || ! preg_match('/^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/', $lines[$i + 1])) {
                continue;
            }
            $cols = $this->cells($lines[$i]);
            if ($cols < 2) {
                $problems[] = 'A table has fewer than two columns.';
            }
            $j = $i + 2;
            while ($j < $count && str_contains($lines[$j], '|') && trim($lines[$j]) !== '') {
                if ($this->cells($lines[$j]) !== $cols) {
                    $problems[] = 'A table row has '.$this->cells($lines[$j])." cells but the header has {$cols}.";
                }
                $j++;
            }
            $i = $j;
        }

        return $problems;
    }

    private function cells(string $line): int
    {
        return count(explode('|', trim(trim($line), '|')));
    }

    /**
     * A diagram is a fenced block ```diagram with JSON {"type":"flow","title":..,"nodes":[{"id","label"}],"edges":[{"from","to","label"?}]}.
     * It is only DATA: the reader renders it with its own code, nothing generated is ever executed.
     *
     * @return array<int, string>
     */
    public function diagramProblems(string $md): array
    {
        $problems = [];
        if (! preg_match_all('/```diagram\s*\n(.*?)\n```/s', $md, $blocks)) {
            return str_contains($md, '```diagram') ? ['A diagram block is not closed.'] : [];
        }
        foreach ($blocks[1] as $json) {
            $d = json_decode($json, true);
            if (! is_array($d) || ($d['type'] ?? null) !== 'flow' || ! is_array($d['nodes'] ?? null) || ! is_array($d['edges'] ?? null)) {
                $problems[] = 'A diagram is not valid JSON of type "flow" with nodes and edges.';

                continue;
            }
            $ids = [];
            foreach ($d['nodes'] as $n) {
                $id = is_array($n) ? ($n['id'] ?? null) : null;
                $label = is_array($n) ? ($n['label'] ?? null) : null;
                if (! is_string($id) || $id === '' || isset($ids[$id]) || ! is_string($label) || $label === '' || mb_strlen($label) > 80) {
                    $problems[] = 'A diagram node is missing an id/label, repeats an id, or its label is longer than 80 characters.';

                    continue 2;
                }
                $ids[$id] = true;
            }
            if (count($ids) < 2 || count($ids) > 14) {
                $problems[] = 'A diagram needs between 2 and 14 nodes.';
            }
            foreach ($d['edges'] as $e) {
                if (! is_array($e) || ! isset($ids[$e['from'] ?? '']) || ! isset($ids[$e['to'] ?? ''])) {
                    $problems[] = 'A diagram edge points to a node that does not exist.';

                    break;
                }
            }
        }

        return $problems;
    }

    /** @return array<int, string> */
    private function citationProblems(string $md): array
    {
        $known = array_column($this->segments, 'id');
        $problems = [];
        preg_match_all('/\{\{src:(s\d+)\}\}/', $md, $m);
        foreach (array_unique($m[1]) as $id) {
            if (! in_array($id, $known, true)) {
                $problems[] = "Citation {$id} does not match any source segment.";
            }
        }

        return $problems;
    }

    /** @return array{type: string, severity: string, detail: string} */
    private function flag(string $type, string $severity, string $detail): array
    {
        return ['type' => $type, 'severity' => $severity, 'detail' => $detail];
    }
}
