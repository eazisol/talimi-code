<?php

namespace App\Services\SummaryPipeline;

use App\Exceptions\AiRequestFailedException;
use App\Models\Lecture;
use App\Models\SummaryPipelineRun;
use App\Services\AiService;
use App\Services\Contracts\AiSummaryProvider;
use Illuminate\Support\Facades\Log;

/**
 * Structured, resumable summary generation (plan -> sections -> validation -> assembly).
 *
 * Provider-agnostic: it only needs AiSummaryProvider::generateStageText(). Every paid call is recorded
 * by the provider under `pipeline.<stage>`. A rerun for the same transcript/mode/prompt reuses the stored
 * plan and every finished section, so a retry never pays twice for work already done.
 * Nothing external is ever cited and no timestamp is invented: a `{{src:sN}}` marker becomes a link only
 * when that source segment really has a start offset.
 */
class SummaryPipeline
{
    public const PROMPT_VERSION = 'sp-1';

    public function __construct(
        private AiSummaryProvider|AiService $ai,
        private TranscriptSegmenter $segmenter = new TranscriptSegmenter,
    ) {
    }

    /**
     * @return array{content: string, tokens_used: int, model: string, flags: array<int, array<string, mixed>>}
     *
     * @throws AiRequestFailedException
     */
    public function run(Lecture $lecture, string $transcript, string $mode = 'study'): array
    {
        $mode = in_array($mode, ['review', 'study', 'full'], true) ? $mode : 'study';
        $hash = hash('sha256', $transcript.'|'.$mode.'|'.self::PROMPT_VERSION);

        $run = SummaryPipelineRun::firstOrNew(['lecture_id' => $lecture->id]);
        if ($run->exists && $run->input_hash !== $hash) {
            $run->forceFill(['plan' => null, 'sections' => null, 'flags' => null, 'stage_usage' => null, 'calls' => 0, 'tokens' => 0]); // new input: start over
        }
        $segments = $this->segmenter->segment($transcript);
        if ($segments === []) {
            throw new AiRequestFailedException('The transcript is empty; nothing to summarize.');
        }
        $run->forceFill(['mode' => $mode, 'prompt_version' => self::PROMPT_VERSION, 'input_hash' => $hash, 'status' => 'running', 'failure_reason' => null, 'segments' => $segments])->save();

        $model = 'unknown';
        try {
            $plan = $run->plan ?: $this->plan($run, $lecture, $segments, $mode, $model);
            $sections = $run->sections ?? [];
            $checker = new QualityChecker($segments);
            $byId = array_column($segments, null, 'id');
            $minChars = (int) (config('ai_pipeline.min_section_chars.'.$mode) ?? 400);

            foreach ($plan as $topic) {
                $key = $topic['id'];
                $inputs = implode('', array_map(fn ($sid) => $byId[$sid]['text'] ?? '', $topic['segment_ids']));
                $topicHash = md5($topic['title'].json_encode($topic['key_points']).$inputs.$mode.self::PROMPT_VERSION);
                if (isset($sections[$key]) && ($sections[$key]['hash'] ?? null) === $topicHash && ($sections[$key]['status'] ?? '') === 'done') {
                    continue; // validated earlier: never re-sent
                }
                $sections[$key] = $this->section($run, $lecture, $topic, $byId, $checker, $mode, $minChars, $topicHash, $model);
                $run->forceFill(['sections' => $sections])->save(); // persist after every section (resume point)
            }

            // Evidence-grounded review + targeted repair (bounded: one review and at most one repair per section).
            if ((bool) config('ai_pipeline.review', true)) {
                foreach ($plan as $topic) {
                    $key = $topic['id'];
                    if (! isset($sections[$key]) || ($sections[$key]['reviewed_hash'] ?? null) === $sections[$key]['hash']) {
                        continue; // already reviewed for this exact input: never paid twice
                    }
                    $sections[$key] = $this->reviewAndRepair($run, $lecture, $topic, $sections[$key], $byId, $checker, $mode, $minChars, $model);
                    $run->forceFill(['sections' => $sections])->save();
                }
            }

            // Exam-revision material for study/full (config ai_pipeline.study_materials): grounded, validated, optional.
            if ((bool) config('ai_pipeline.study_materials', true) && in_array($mode, ['study', 'full'], true)) {
                try {
                    $mat = $this->studyMaterials($run, $lecture, $plan, $sections, $model);
                    if ($mat !== null) {
                        $sections['_materials'] = $mat;
                        $run->forceFill(['sections' => $sections])->save();
                    }
                } catch (AiRequestFailedException $e) {
                    if (str_contains($e->getMessage(), 'limit was reached')) {
                        throw $e;
                    }
                    $matFailed = true; // the summary itself is complete; the appendix is optional
                }
            }

            $docFlags = $checker->checkDocument(array_map(fn ($s) => $s['markdown'], array_diff_key($sections, ['_materials' => 1])));
            $flags = $docFlags;
            if (! empty($matFailed)) {
                $flags[] = ['type' => 'study_materials_unavailable', 'severity' => 'warning', 'detail' => 'The study-material call failed; the summary was kept without it.'];
            }
            foreach (array_diff_key($sections, ['_materials' => 1]) as $id => $s) {
                foreach ($s['flags'] ?? [] as $f) {
                    $flags[] = $f + ['section' => $id];
                }
            }
            $markdown = $this->assemble($lecture, $plan, $sections, $byId);
            $run->forceFill(['status' => 'complete', 'flags' => $flags])->save();

            return ['content' => $markdown, 'tokens_used' => (int) $run->tokens, 'model' => $model, 'flags' => $flags];
        } catch (\Throwable $e) {
            $run->forceFill(['status' => 'failed', 'failure_reason' => mb_substr($e->getMessage(), 0, 500)])->save();
            throw $e instanceof AiRequestFailedException ? $e : new AiRequestFailedException('Summary pipeline failed: '.$e->getMessage(), 0, $e);
        }
    }

    // ------------------------------------------------------------------ stages

    private function call(SummaryPipelineRun $run, string $stage, string $system, string $prompt, Lecture $lecture, bool $json, string &$model): array
    {
        if ($run->calls >= (int) config('ai_pipeline.max_calls', 60)) {
            throw new AiRequestFailedException('Summary pipeline stopped: the per-lecture call limit was reached (resumable).');
        }
        if ($run->tokens >= (int) config('ai_pipeline.max_tokens', 600000)) {
            throw new AiRequestFailedException('Summary pipeline stopped: the per-lecture token limit was reached (resumable).');
        }
        $r = $this->ai->generateStageText($stage, $system, $prompt, $lecture, $json);
        $model = $r['model'];
        $usage = $run->stage_usage ?? [];
        $name = str_starts_with($stage, 'section') ? 'section' : $stage;
        $usage[$name] = ['calls' => ($usage[$name]['calls'] ?? 0) + 1, 'tokens' => ($usage[$name]['tokens'] ?? 0) + $r['tokens_used']];
        $run->forceFill(['calls' => $run->calls + 1, 'tokens' => $run->tokens + $r['tokens_used'], 'stage_usage' => $usage])->save();

        return $r;
    }

    /** @return array<int, array{id: string, title: string, segment_ids: array<int, string>, key_points: array<int, string>}> */
    private function plan(SummaryPipelineRun $run, Lecture $lecture, array $segments, string $mode, string &$model): array
    {
        $ids = array_column($segments, 'id');
        $window = (int) config('ai_pipeline.plan_window_chars', 60000);
        $topics = [];
        $batch = [];
        $len = 0;
        $batches = [];
        foreach ($segments as $s) {
            if ($len + mb_strlen($s['text']) > $window && $batch !== []) {
                $batches[] = $batch;
                $batch = [];
                $len = 0;
            }
            $batch[] = $s;
            $len += mb_strlen($s['text']);
        }
        if ($batch !== []) {
            $batches[] = $batch;
        }

        foreach ($batches as $bi => $b) {
            $numbered = implode("\n", array_map(fn ($s) => '['.$s['id'].'] '.$s['text'], $b));
            $prompt = "List EVERY distinct topic covered in this lecture material, in order.\n"
                .'Return ONLY JSON: {"topics":[{"title":"...","segment_ids":["s1","s2"],"key_points":["...","..."]}]}'."\n"
                ."Rules: every segment id must belong to exactly one topic; keep the titles in the lecture's own language; key_points are the lecturer's own points, examples and numbers (no outside facts).\n\nMaterial:\n".$numbered;
            $valid = null;
            $err = '';
            for ($attempt = 0; $attempt < 2 && $valid === null; $attempt++) {
                $r = $this->call($run, 'plan', 'You plan study summaries. Output valid JSON only.', $prompt.($err !== '' ? "\n\nYour previous answer was invalid: {$err}. Fix it." : ''), $lecture, true, $model);
                [$valid, $err] = $this->parsePlan($r['text'], array_column($b, 'id'));
            }
            $topics = array_merge($topics, $valid ?? $this->fallbackPlan($b, $bi));
        }

        // Coverage guarantee: any segment no topic claimed is attached to the nearest previous topic (never dropped).
        $claimed = [];
        foreach ($topics as $t) {
            foreach ($t['segment_ids'] as $sid) {
                $claimed[$sid] = true;
            }
        }
        foreach ($ids as $sid) {
            if (! isset($claimed[$sid])) {
                if ($topics === []) {
                    $topics[] = ['id' => 't1', 'title' => (string) $lecture->title, 'segment_ids' => [], 'key_points' => []];
                }
                // attach to the topic whose last segment precedes this one
                $target = count($topics) - 1;
                foreach ($topics as $i => $t) {
                    $last = end($t['segment_ids']);
                    if ($last !== false && (int) substr($last, 1) < (int) substr($sid, 1)) {
                        $target = $i;
                    }
                }
                $topics[$target]['segment_ids'][] = $sid;
            }
        }
        foreach ($topics as $i => &$t) {
            $t['id'] = 't'.($i + 1);
            usort($t['segment_ids'], fn ($a, $b) => (int) substr($a, 1) <=> (int) substr($b, 1));
            $t['segment_ids'] = array_values(array_unique($t['segment_ids']));
        }
        unset($t);
        $run->forceFill(['plan' => $topics])->save();

        return $topics;
    }

    /** @return array{0: ?array, 1: string} */
    private function parsePlan(string $text, array $validIds): array
    {
        $d = json_decode($text, true);
        if (! is_array($d) || ! is_array($d['topics'] ?? null) || $d['topics'] === []) {
            return [null, 'not JSON with a non-empty "topics" array'];
        }
        $out = [];
        $used = [];
        foreach ($d['topics'] as $t) {
            if (! is_array($t) || ! is_string($t['title'] ?? null) || trim($t['title']) === '') {
                return [null, 'a topic has no title'];
            }
            $segs = array_values(array_filter((array) ($t['segment_ids'] ?? []), fn ($x) => is_string($x) && in_array($x, $validIds, true) && ! isset($used[$x])));
            foreach ($segs as $x) {
                $used[$x] = true;
            }
            if ($segs === []) {
                continue; // a topic with no valid evidence is dropped, never invented
            }
            $out[] = [
                'id' => 't0', 'title' => trim($t['title']), 'segment_ids' => $segs,
                'key_points' => array_values(array_filter(array_map(fn ($k) => is_string($k) ? trim($k) : '', (array) ($t['key_points'] ?? [])))),
            ];
        }

        return $out === [] ? [null, 'no topic referenced valid segment ids'] : [$out, ''];
    }

    /** Deterministic plan used only when the model cannot produce a valid one twice. */
    private function fallbackPlan(array $segments, int $batchIndex): array
    {
        $topics = [];
        foreach (array_chunk($segments, 6) as $i => $chunk) {
            $topics[] = ['id' => 't0', 'title' => 'Part '.(count($topics) + 1 + $batchIndex * 100), 'segment_ids' => array_column($chunk, 'id'), 'key_points' => []];
        }

        return $topics;
    }

    private function section(SummaryPipelineRun $run, Lecture $lecture, array $topic, array $byId, QualityChecker $checker, string $mode, int $minChars, string $hash, string &$model): array
    {
        $source = implode("\n\n", array_map(fn ($sid) => '['.$sid.'] '.($byId[$sid]['text'] ?? ''), $topic['segment_ids']));
        $plainSource = implode("\n", array_map(fn ($sid) => $byId[$sid]['text'] ?? '', $topic['segment_ids']));
        $detail = match ($mode) {
            'review' => 'Write a SHORT revision section: the key ideas and any formulas or numbers, in a few sentences or bullets.',
            'full' => 'Write a COMPLETE section that keeps every explanation, example, calculation, caveat and aside the lecturer gave.',
            default => 'Write a DETAILED study section in full paragraphs that explains each concept, keeps the lecturer\'s examples and calculations, and uses bullets only for enumerations.',
        };
        $points = $topic['key_points'] === [] ? '' : "\nPoints to cover:\n- ".implode("\n- ", $topic['key_points']);
        $system = 'You write accurate study material strictly from the supplied lecture material. Never add facts, numbers, names or references that are not in it. Respond with Markdown only.';
        $base = "{$this->languageRule($lecture)}\nSection title: {$topic['title']}\n{$detail}{$points}\n"
            ."Rules:\n- Start with a '## {$topic['title']}' heading.\n- Preserve numbers, units, names and technical terms exactly; keep terms in their original script.\n"
            ."- Expand an abbreviation the first time it appears only if the material itself gives its meaning.\n"
            ."- After a statement taken from the material you may add its source marker like {{src:s3}} (use only the ids below).\n"
            ."- A comparison table is allowed only if the material really compares items; all rows must have the same number of cells.\n"
            ."- A flow diagram is optional: a fenced block ```diagram with JSON {\"type\":\"flow\",\"nodes\":[{\"id\":\"a\",\"label\":\"...\"}],\"edges\":[{\"from\":\"a\",\"to\":\"b\",\"label\":\"...\"}]} and 2-14 nodes.\n"
            ."- Mark anything you add that is NOT in the material as '(added example)'. Do not cite outside sources.\n\nMaterial:\n{$source}";

        $attempts = 0;
        $feedback = '';
        $best = null;
        $maxAttempts = max(1, (int) config('ai_pipeline.max_attempts', 2));
        while ($attempts < $maxAttempts) {
            $attempts++;
            $r = $this->call($run, 'section.'.$topic['id'], $system, $base.($feedback !== '' ? "\n\nYour previous answer had these problems, fix them:\n{$feedback}" : ''), $lecture, false, $model);
            $flags = $checker->checkSection($r['text'], $plainSource, $mode === 'review' ? min($minChars, 80) : $minChars);
            $blocking = array_values(array_filter($flags, fn ($f) => $f['severity'] === 'blocking'));
            if ($best === null || count($blocking) < $best['blocking']) {
                $best = ['markdown' => $r['text'], 'flags' => $flags, 'blocking' => count($blocking)];
            }
            if ($blocking === []) {
                break;
            }
            $feedback = implode("\n", array_map(fn ($f) => '- '.$f['detail'], $blocking));
        }

        return [
            'status' => $best['blocking'] === 0 ? 'done' : 'flagged',
            'hash' => $hash, 'attempts' => $attempts,
            'markdown' => $best['markdown'], 'flags' => $best['flags'],
        ];
    }

    private const REVIEW_TYPES = ['missing_concept', 'missing_example', 'terminology', 'unsupported_claim', 'wrong_number', 'lost_qualification', 'inconsistency', 'repetition'];

    /**
     * One review call compares the section with its source segments; if it reports real issues, ONE repair call rewrites only that
     * section. The repair is accepted only when the deterministic checks do not get worse; otherwise the original stays and the
     * issues are kept as flags. No loop: review at most once and repair at most once per section and input.
     *
     * @param  array<string, mixed>  $sec
     * @return array<string, mixed>
     */
    private function reviewAndRepair(SummaryPipelineRun $run, Lecture $lecture, array $topic, array $sec, array $byId, QualityChecker $checker, string $mode, int $minChars, string &$model): array
    {
        $source = implode("\n\n", array_map(fn ($sid) => '['.$sid.'] '.($byId[$sid]['text'] ?? ''), $topic['segment_ids']));
        $plain = implode("\n", array_map(fn ($sid) => $byId[$sid]['text'] ?? '', $topic['segment_ids']));
        $types = implode(', ', self::REVIEW_TYPES);
        $prompt = "Compare the SECTION with the SOURCE material. Report only real problems, each as JSON.\n"
            .'Return ONLY: {"issues":[{"type":"<one of: '.$types.'>","detail":"what is wrong, quoting the source","segment":"sN"}]}'."\n"
            .'Return {"issues":[]} when the section is faithful. Do not report style. Do not use outside knowledge: judge only against the SOURCE.'."\n\n"
            ."SOURCE:\n".$source."\n\nSECTION:\n".$sec['markdown'];

        $sec['reviewed_hash'] = $sec['hash']; // set first: whatever happens below, this input is never reviewed twice
        try {
            $r = $this->call($run, 'review.'.$topic['id'], 'You are a strict fact-checker of study material. Output valid JSON only.', $prompt, $lecture, true, $model);
        } catch (AiRequestFailedException $e) {
            if (str_contains($e->getMessage(), 'limit was reached')) {
                throw $e; // guardrail: stop the whole run, resumable
            }
            $sec['flags'][] = ['type' => 'review_unavailable', 'severity' => 'warning', 'detail' => 'The review call failed; this section was not reviewed.'];

            return $sec;
        }
        $d = json_decode($r['text'], true);
        if (! is_array($d) || ! is_array($d['issues'] ?? null)) {
            $sec['flags'][] = ['type' => 'review_unavailable', 'severity' => 'warning', 'detail' => 'The review answer was not valid JSON; this section was not reviewed.'];

            return $sec;
        }
        $issues = [];
        foreach ($d['issues'] as $i) {
            if (is_array($i) && in_array($i['type'] ?? '', self::REVIEW_TYPES, true) && is_string($i['detail'] ?? null) && trim($i['detail']) !== '') {
                $issues[] = ['type' => $i['type'], 'detail' => mb_substr(trim($i['detail']), 0, 400), 'segment' => is_string($i['segment'] ?? null) ? $i['segment'] : null];
            }
        }
        $sec['review'] = ['issues' => $issues];
        if ($issues === []) {
            return $sec;
        }

        $asFlags = fn () => array_map(fn ($i) => ['type' => 'review_'.$i['type'], 'severity' => 'warning', 'detail' => $i['detail']], $issues);
        $list = implode("\n", array_map(fn ($i) => '- ['.$i['type'].'] '.$i['detail'], $issues));
        $fix = "Rewrite ONLY this section so these problems are fixed. Keep everything that was correct, keep the same heading, the same language and the same format rules (valid tables, valid diagram blocks, {{src:sN}} markers only for the ids shown). Add nothing that is not in the SOURCE.\n\n"
            ."PROBLEMS:\n".$list."\n\nSOURCE:\n".$source."\n\nCURRENT SECTION:\n".$sec['markdown'];
        try {
            $r2 = $this->call($run, 'repair.'.$topic['id'], 'You repair study material strictly from the supplied source. Respond with Markdown only.', $fix, $lecture, false, $model);
        } catch (AiRequestFailedException $e) {
            if (str_contains($e->getMessage(), 'limit was reached')) {
                throw $e;
            }
            $sec['flags'] = array_merge($sec['flags'] ?? [], $asFlags());

            return $sec;
        }
        $min = $mode === 'review' ? min($minChars, 80) : $minChars;
        $before = $checker->checkSection($sec['markdown'], $plain, $min);
        $after = $checker->checkSection($r2['text'], $plain, $min);
        $blocking = fn (array $f) => count(array_filter($f, fn ($x) => ($x['severity'] ?? '') === 'blocking'));
        if ($blocking($after) > $blocking($before) || count($after) > count($before) + 1) {
            // Keep the validated original and report what the reviewer found.
            $sec['flags'] = array_merge($sec['flags'] ?? [], $asFlags());
            $sec['repair'] = 'rejected';

            return $sec;
        }
        $sec['markdown'] = $r2['text'];
        $sec['flags'] = $after;
        $sec['repair'] = 'applied';

        return $sec;
    }

    private const MATERIAL_TITLES = [
        'en' => ['Study materials', 'Glossary', 'Multiple-choice practice', 'Open questions with model answers', 'Revision checklist', 'Answer', 'Why'],
        'he' => ['חומרי לימוד', 'מילון מונחים', 'שאלות רב-ברירה לתרגול', 'שאלות פתוחות עם תשובות לדוגמה', 'רשימת חזרה', 'תשובה', 'הסבר'],
        'ar' => ['مواد الدراسة', 'مسرد المصطلحات', 'أسئلة اختيار من متعدد للتدريب', 'أسئلة مفتوحة مع إجابات نموذجية', 'قائمة المراجعة', 'الإجابة', 'التفسير'],
    ];

    /**
     * One grounded call over the already validated sections: glossary, multiple-choice questions, open questions with model answers and a
     * revision checklist, in the summary's language. Every item is validated deterministically (glossary terms must occur in the text,
     * exactly four options with a valid answer index, non-empty model answers); invalid items are dropped, never repaired by guessing.
     *
     * @param  array<string, array<string, mixed>>  $sections
     * @return array<string, mixed>|null  null when nothing valid came back
     */
    private function studyMaterials(SummaryPipelineRun $run, Lecture $lecture, array $plan, array $sections, string &$model): ?array
    {
        $text = implode("\n\n", array_map(fn ($t) => preg_replace('/\{\{src:s\d+\}\}/', '', $sections[$t['id']]['markdown'] ?? ''), $plan));
        $hash = md5($text.self::PROMPT_VERSION.'materials');
        $prev = $run->sections['_materials'] ?? null;
        if (is_array($prev) && ($prev['hash'] ?? null) === $hash) {
            return $prev;
        }

        $prompt = $this->languageRule($lecture)."\nUsing ONLY the study text below, return ONLY JSON:\n"
            .'{"glossary":[{"term":"","definition":""}],"mcq":[{"question":"","options":["","","",""],"answer_index":0,"explanation":""}],'
            .'"open_questions":[{"question":"","model_answer":""}],"revision":["..."]}'."\n"
            ."Rules: 6-12 glossary terms that appear in the text; 4-8 mcq with exactly 4 options; 3-6 open questions each with a complete model answer taken from the text; 5-10 revision checklist items. Never add facts that are not in the text.\n\nSTUDY TEXT:\n".$text;
        $r = $this->call($run, 'materials', 'You create exam-revision material strictly from supplied study text. Output valid JSON only.', $prompt, $lecture, true, $model);
        $d = json_decode($r['text'], true);
        if (! is_array($d)) {
            return null;
        }
        $hay = mb_strtolower($text);
        $str = fn ($v) => is_string($v) ? trim($v) : '';
        $glossary = [];
        foreach ((array) ($d['glossary'] ?? []) as $g) {
            $term = $str($g['term'] ?? null);
            $def = $str($g['definition'] ?? null);
            if ($term !== '' && $def !== '' && str_contains($hay, mb_strtolower($term))) {
                $glossary[] = ['term' => $term, 'definition' => $def];
            }
        }
        $mcq = [];
        foreach ((array) ($d['mcq'] ?? []) as $q) {
            $opts = is_array($q['options'] ?? null) ? array_values(array_map($str, $q['options'])) : [];
            $idx = $q['answer_index'] ?? null;
            if ($str($q['question'] ?? null) !== '' && count($opts) === 4 && ! in_array('', $opts, true) && count(array_unique($opts)) === 4 && is_int($idx) && $idx >= 0 && $idx < 4) {
                $mcq[] = ['question' => $str($q['question']), 'options' => $opts, 'answer_index' => $idx, 'explanation' => $str($q['explanation'] ?? null)];
            }
        }
        $open = [];
        foreach ((array) ($d['open_questions'] ?? []) as $q) {
            if ($str($q['question'] ?? null) !== '' && $str($q['model_answer'] ?? null) !== '') {
                $open[] = ['question' => $str($q['question']), 'model_answer' => $str($q['model_answer'])];
            }
        }
        $revision = array_values(array_filter(array_map($str, (array) ($d['revision'] ?? []))));
        if ($glossary === [] && $mcq === [] && $open === [] && $revision === []) {
            return null;
        }

        [$head, $gTitle, $mTitle, $oTitle, $rTitle, $aLabel, $wLabel] = self::MATERIAL_TITLES[$lecture->language] ?? self::MATERIAL_TITLES['en'];
        $md = ["## {$head}"];
        if ($glossary) {
            $md[] = "### {$gTitle}\n\n".implode("\n", array_map(fn ($g) => '- **'.$g['term'].'**: '.$g['definition'], $glossary));
        }
        if ($mcq) {
            $i = 0;
            $md[] = "### {$mTitle}\n\n".implode("\n\n", array_map(function ($q) use (&$i, $aLabel, $wLabel) {
                $i++;
                $letters = ['A', 'B', 'C', 'D'];
                $o = implode("\n", array_map(fn ($t, $k) => '   - '.$letters[$k].'. '.$t, $q['options'], array_keys($q['options'])));

                return "{$i}. {$q['question']}\n{$o}\n   - **{$aLabel}:** ".$letters[$q['answer_index']].($q['explanation'] !== '' ? ". **{$wLabel}:** {$q['explanation']}" : '');
            }, $mcq));
        }
        if ($open) {
            $i = 0;
            $md[] = "### {$oTitle}\n\n".implode("\n\n", array_map(function ($q) use (&$i, $aLabel) {
                $i++;

                return "{$i}. {$q['question']}\n   - **{$aLabel}:** {$q['model_answer']}";
            }, $open));
        }
        if ($revision) {
            $md[] = "### {$rTitle}\n\n".implode("\n", array_map(fn ($x) => '- '.$x, $revision));
        }

        return ['hash' => $hash, 'markdown' => implode("\n\n", $md), 'counts' => ['glossary' => count($glossary), 'mcq' => count($mcq), 'open' => count($open), 'revision' => count($revision)]];
    }

    private function languageRule(Lecture $lecture): string
    {
        $names = ['en' => 'English', 'he' => 'Hebrew', 'ar' => 'Arabic', 'fr' => 'French', 'es' => 'Spanish'];

        return isset($names[$lecture->language])
            ? "Write in {$names[$lecture->language]}."
            : "Write in the language of the lecture material (do not translate it).";
    }

    /** @param array<string, array<string, mixed>> $sections */
    private function assemble(Lecture $lecture, array $plan, array $sections, array $byId): string
    {
        $parts = ['# '.$lecture->title];
        $readingMap = [];
        foreach ($plan as $t) {
            $md = $sections[$t['id']]['markdown'] ?? '';
            if ($md === '') {
                continue;
            }
            $md = preg_replace_callback('/\{\{src:(s\d+)\}\}/', function ($m) use ($byId) {
                $start = $byId[$m[1]]['start'] ?? null;

                return $start === null ? '' : ' ['.gmdate($start >= 3600 ? 'H:i:s' : 'i:s', $start).'](#t='.$start.')';
            }, $md) ?? $md;
            $parts[] = trim($md);
            $first = $byId[$t['segment_ids'][0] ?? ''] ?? null;
            $readingMap[] = [$t['title'], $first['start'] ?? null];
        }
        // Reading map: topics in order; a time link only when a real offset exists.
        $map = array_map(fn ($r) => '- '.$r[0].($r[1] === null ? '' : ' ['.gmdate($r[1] >= 3600 ? 'H:i:s' : 'i:s', $r[1]).'](#t='.$r[1].')'), $readingMap);
        $mapTitle = ['he' => 'מפת קריאה', 'ar' => 'خريطة القراءة'][$lecture->language] ?? 'Reading map';
        array_splice($parts, 1, 0, ["## {$mapTitle}\n\n".implode("\n", $map)]);
        if (! empty($sections['_materials']['markdown'])) {
            $parts[] = $sections['_materials']['markdown'];
        }

        return implode("\n\n", $parts);
    }
}
