<?php

namespace Tests\Feature;

use App\Exceptions\AiRequestFailedException;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\SummaryPipelineRun;
use App\Models\User;
use App\Services\Contracts\AiSummaryProvider;
use App\Services\SummaryPipeline\QualityChecker;
use App\Services\SummaryPipeline\SummaryPipeline;
use App\Services\SummaryPipeline\TranscriptSegmenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/** Deterministic local tests: a mocked provider only. Never a live-quality claim. */
class SummaryPipelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai_pipeline.review' => false, 'ai_pipeline.study_materials' => false]); // each has its own tests
    }

    private function lecture(string $lang = 'en', string $title = 'Lecture'): Lecture
    {
        $u = User::factory()->create(['role' => 'student']);
        $c = Course::create(['user_id' => $u->id, 'name' => 'Course']);

        return Lecture::create(['user_id' => $u->id, 'course_id' => $c->id, 'title' => $title, 'lecture_no' => 1, 'language' => $lang, 'audio_path' => 'x', 'audio_mime' => 'a/b', 'audio_size' => 1, 'status' => 'summarizing']);
    }

    /** @param  callable(string $stage, string $prompt): string  $answer */
    private function provider(callable $answer, array &$log = []): AiSummaryProvider
    {
        $m = Mockery::mock(AiSummaryProvider::class);
        $m->shouldReceive('generateStageText')->andReturnUsing(function (string $stage, string $system, string $prompt) use ($answer, &$log) {
            $log[] = ['stage' => $stage, 'prompt' => $prompt];

            return ['text' => $answer($stage, $prompt), 'tokens_used' => 100, 'model' => 'fake-model'];
        });

        return $m;
    }

    private const CHEM = "[00:00] Atoms consist of protons, neutrons and electrons. A carbon atom has 6 protons.\n\n[01:30] Water boils at 100 degrees Celsius at sea level. We mix 50 ml of acid with 150 ml of water.\n\n[05:10] The pH scale runs from 0 to 14.";

    private function goodSection(string $stage, string $prompt): string
    {
        preg_match('/Section title: (.+)/', $prompt, $t);
        preg_match('/\[(s\d+)\]/', $prompt, $s);

        return "## {$t[1]}\n\n".str_repeat('This paragraph explains the idea in full detail with the lecturer example. ', 8)." {{src:{$s[1]}}}\n";
    }

    private function plan2(): string
    {
        return json_encode(['topics' => [
            ['title' => 'Atoms', 'segment_ids' => ['s1'], 'key_points' => ['6 protons']],
            ['title' => 'Water and acids', 'segment_ids' => ['s2', 's3'], 'key_points' => ['100 degrees']],
        ]]);
    }

    public function test_segmenter_keeps_real_offsets_only_and_splits_long_text(): void
    {
        $seg = (new TranscriptSegmenter)->segment(self::CHEM);
        $this->assertSame(['s1', 's2', 's3'], array_column($seg, 'id'));
        $this->assertSame([0, 90, 310], array_column($seg, 'start'));

        $plain = (new TranscriptSegmenter)->segment("First paragraph.\n\nSecond paragraph.");
        $this->assertSame([null, null], array_column($plain, 'start')); // never invented

        $long = (new TranscriptSegmenter)->segment(str_repeat('שלום עולם. ', 400), 300);
        $this->assertGreaterThan(5, count($long));
        foreach ($long as $s) {
            $this->assertLessThanOrEqual(300, mb_strlen($s['text']));
        }
    }

    public function test_full_run_plans_writes_sections_assembles_with_real_seek_links(): void
    {
        $log = [];
        $p = new SummaryPipeline($this->provider(fn ($st, $pr) => $st === 'plan' ? $this->plan2() : $this->goodSection($st, $pr), $log));
        $r = $p->run($this->lecture(), self::CHEM, 'study');

        $this->assertCount(3, $log); // 1 plan + 2 sections
        $this->assertStringContainsString('# Lecture', $r['content']);
        $this->assertStringContainsString('## Reading map', $r['content']);
        $this->assertStringContainsString('## Atoms', $r['content']);
        $this->assertStringContainsString('(#t=90)', $r['content']);   // s2 has a real offset
        $this->assertStringNotContainsString('{{src:', $r['content']);
        $this->assertSame('fake-model', $r['model']);
        $this->assertSame(300, $r['tokens_used']);
        $run = SummaryPipelineRun::first();
        $this->assertSame('complete', $run->status);
        $this->assertSame(['calls' => 1, 'tokens' => 100], $run->stage_usage['plan']);
        $this->assertSame(2, $run->stage_usage['section']['calls']);
    }

    public function test_citations_without_a_real_offset_become_nothing_not_a_fake_time(): void
    {
        $p = new SummaryPipeline($this->provider(fn ($st, $pr) => $st === 'plan'
            ? json_encode(['topics' => [['title' => 'T', 'segment_ids' => ['s1', 's2'], 'key_points' => []]]])
            : $this->goodSection($st, $pr)));
        $r = $p->run($this->lecture(), "Plain paragraph one.\n\nPlain paragraph two.", 'study');
        $this->assertStringNotContainsString('#t=', $r['content']);
        $this->assertStringNotContainsString('{{src:', $r['content']);
    }

    public function test_failed_stage_resumes_without_resending_finished_work(): void
    {
        $fail = true;
        $log = [];
        $answer = function ($st, $pr) use (&$fail) {
            if ($st === 'plan') {
                return $this->plan2();
            }
            if ($st === 'section.t2' && $fail) {
                throw new AiRequestFailedException('boom');
            }

            return $this->goodSection($st, $pr);
        };
        $lec = $this->lecture();
        $p = new SummaryPipeline($this->provider($answer, $log));
        try {
            $p->run($lec, self::CHEM, 'study');
            $this->fail('expected failure');
        } catch (AiRequestFailedException) {
        }
        $this->assertSame('failed', SummaryPipelineRun::first()->status);
        $this->assertCount(3, $log); // plan + t1 + failed t2

        $fail = false;
        $log2 = [];
        $p2 = new SummaryPipeline($this->provider($answer, $log2));
        $r = $p2->run($lec, self::CHEM, 'study');
        $this->assertCount(1, $log2);                     // only t2 is paid again
        $this->assertSame('section.t2', $log2[0]['stage']);
        $this->assertStringContainsString('## Water and acids', $r['content']);
    }

    public function test_changed_transcript_starts_over(): void
    {
        $lec = $this->lecture();
        $log = [];
        $p = new SummaryPipeline($this->provider(fn ($st, $pr) => $st === 'plan' ? $this->plan2() : $this->goodSection($st, $pr), $log));
        $p->run($lec, self::CHEM, 'study');
        $p->run($lec, self::CHEM."\n\n[06:00] A new paragraph about bases.", 'study');
        $this->assertGreaterThan(3, count($log));
        $this->assertSame(1, SummaryPipelineRun::count());
    }

    public function test_invalid_plan_twice_falls_back_and_still_covers_every_segment(): void
    {
        $log = [];
        $p = new SummaryPipeline($this->provider(fn ($st, $pr) => $st === 'plan' ? 'not json at all' : $this->goodSection($st, $pr), $log));
        $p->run($this->lecture(), self::CHEM, 'study');
        $plan = SummaryPipelineRun::first()->plan;
        $covered = collect($plan)->pluck('segment_ids')->flatten()->sort()->values()->all();
        $this->assertSame(['s1', 's2', 's3'], $covered);
        $this->assertCount(2, array_filter($log, fn ($l) => $l['stage'] === 'plan')); // retried once, then deterministic
    }

    public function test_unclaimed_segments_are_attached_never_dropped(): void
    {
        $p = new SummaryPipeline($this->provider(fn ($st, $pr) => $st === 'plan'
            ? json_encode(['topics' => [['title' => 'Only first', 'segment_ids' => ['s1'], 'key_points' => []]]])
            : $this->goodSection($st, $pr)));
        $p->run($this->lecture(), self::CHEM, 'study');
        $this->assertSame(['s1', 's2', 's3'], SummaryPipelineRun::first()->plan[0]['segment_ids']);
    }

    public function test_blocking_flags_trigger_one_retry_and_unfixable_sections_stay_flagged(): void
    {
        $log = [];
        $bad = "## Atoms\n\n| a | b |\n|---|---|\n| 1 | 2 | 3 |\n";
        $p = new SummaryPipeline($this->provider(fn ($st, $pr) => $st === 'plan' ? $this->plan2() : $bad, $log));
        $r = $p->run($this->lecture(), self::CHEM, 'study');
        $this->assertCount(1 + 2 * 2, $log); // plan + (2 attempts each x 2 sections)
        $types = array_column($r['flags'], 'type');
        $this->assertContains('invalid_table', $types);
        $this->assertContains('too_short', $types);
        $this->assertSame('flagged', SummaryPipelineRun::first()->sections['t1']['status']);
        $this->assertStringContainsString('table row has', $log[2]['prompt']); // feedback was sent on the retry
    }

    public function test_call_limit_stops_the_run_and_publishes_nothing(): void
    {
        config(['ai_pipeline.max_calls' => 2]);
        $p = new SummaryPipeline($this->provider(fn ($st, $pr) => $st === 'plan' ? $this->plan2() : $this->goodSection($st, $pr)));
        $this->expectException(AiRequestFailedException::class);
        try {
            $p->run($this->lecture(), self::CHEM, 'study');
        } finally {
            $this->assertSame('failed', SummaryPipelineRun::first()->status);
            $this->assertStringContainsString('call limit', SummaryPipelineRun::first()->failure_reason);
        }
    }

    public function test_language_rule_for_hebrew_arabic_and_mixed_material(): void
    {
        foreach ([['he', 'Hebrew'], ['ar', 'Arabic'], ['en', 'English']] as [$code, $name]) {
            $log = [];
            $p = new SummaryPipeline($this->provider(fn ($st, $pr) => $st === 'plan' ? json_encode(['topics' => [['title' => 'נושא', 'segment_ids' => ['s1'], 'key_points' => []]]]) : "## נושא\n\n".str_repeat('הסבר מלא של הרעיון. ', 30), $log));
            $p->run($this->lecture($code, 'T'.$code), "זה משפט בעברית עם המונח API ו-SQL כפי שנאמר.\n\nمرحبا بالعالم 100.", 'study');
            $section = collect($log)->first(fn ($l) => str_starts_with($l['stage'], 'section'));
            $this->assertStringContainsString("Write in {$name}.", $section['prompt']);
            $this->assertStringContainsString('API', $section['prompt']); // original-script terms reach the model untouched
        }
        $log = [];
        $p = new SummaryPipeline($this->provider(fn ($st, $pr) => $st === 'plan' ? json_encode(['topics' => [['title' => 'x', 'segment_ids' => ['s1'], 'key_points' => []]]]) : "## x\n\n".str_repeat('text here. ', 60), $log));
        $p->run($this->lecture('auto', 'Auto'), 'Mixed lecture text', 'study');
        $this->assertStringContainsString('language of the lecture material', collect($log)->last()['prompt']);
    }

    public function test_modes_change_the_instruction_and_review_has_a_lower_length_bar(): void
    {
        $prompts = [];
        foreach (['review', 'full'] as $mode) {
            $log = [];
            $p = new SummaryPipeline($this->provider(fn ($st, $pr) => $st === 'plan' ? json_encode(['topics' => [['title' => 'T', 'segment_ids' => ['s1'], 'key_points' => []]]]) : "## T\n\n".str_repeat('word ', 40), $log));
            $p->run($this->lecture('en', "L{$mode}"), 'One paragraph only.', $mode);
            $prompts[$mode] = collect($log)->last()['prompt'];
        }
        $this->assertStringContainsString('SHORT revision', $prompts['review']);
        $this->assertStringContainsString('COMPLETE section', $prompts['full']);
    }

    public function test_quality_checker_numbers_diagrams_duplicates_abbreviations(): void
    {
        $c = new QualityChecker([['id' => 's1', 'start' => null, 'text' => 'x']]);
        $source = 'We pay 1,000 dollars and 8% interest. SPA means share purchase agreement.';
        $this->assertSame(['80'], $c->unsupportedNumbers('Interest 1000 and 8% and 80 now. Step 2.', $source));
        $this->assertSame([], $c->unsupportedNumbers('٨٪ and ١٬٠٠٠', '8 and 1000'));

        $okDiagram = "```diagram\n{\"type\":\"flow\",\"nodes\":[{\"id\":\"a\",\"label\":\"Start\"},{\"id\":\"b\",\"label\":\"End\"}],\"edges\":[{\"from\":\"a\",\"to\":\"b\"}]}\n```";
        $this->assertSame([], $c->diagramProblems($okDiagram));
        $badEdge = str_replace('"to":"b"', '"to":"zzz"', $okDiagram);
        $this->assertNotEmpty($c->diagramProblems($badEdge));
        $this->assertNotEmpty($c->diagramProblems("```diagram\nnot json\n```"));
        $this->assertNotEmpty($c->diagramProblems("```diagram\n{}"));

        $dup = str_repeat('This is a long repeated paragraph about discounts and share prices. ', 3);
        $flags = $c->checkDocument(['t1' => $dup, 't2' => $dup]);
        $this->assertSame('duplicated_content', $flags[0]['type']);

        $f = $c->checkSection('The SBA clause and the SPA (Share Purchase Agreement) apply. '.str_repeat('x', 500), $source, 100);
        $this->assertContains('abbreviation_not_in_source', array_column($f, 'type'));
        $details = implode(' ', array_column($f, 'detail'));
        $this->assertStringContainsString('SBA', $details);
        $this->assertStringNotContainsString('SPA is not', $details); // SPA is in the source
        $bad = $c->checkSection(str_repeat('word ', 200).' {{src:s9}}', $source, 100);
        $this->assertContains('invalid_citation', array_column($bad, 'type'));
    }

    public function test_recording_is_served_only_through_an_owner_issued_signed_link(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private');
        $lec = $this->lecture();
        \Illuminate\Support\Facades\Storage::disk('private')->put('audio/t.mp3', 'ID3-fake-audio');
        $lec->forceFill(['audio_path' => 'audio/t.mp3', 'audio_mime' => 'audio/mpeg'])->save();

        $owner = User::find($lec->user_id);
        \Laravel\Sanctum\Sanctum::actingAs($owner);
        $url = $this->getJson("/api/v1/lectures/{$lec->id}/audio-link")->assertOk()->json('url');
        $this->get($url)->assertOk();
        $this->get(preg_replace('/signature=[^&]+/', 'signature=bad', $url))->assertForbidden();

        \Laravel\Sanctum\Sanctum::actingAs(User::factory()->create(['role' => 'student']));
        $this->getJson("/api/v1/lectures/{$lec->id}/audio-link")->assertNotFound(); // someone else's recording
    }

    public function test_review_repairs_only_the_flagged_section_and_never_reviews_twice(): void
    {
        config(['ai_pipeline.review' => true]);
        $log = [];
        $answer = function ($st, $pr) {
            if ($st === 'plan') {
                return $this->plan2();
            }
            if ($st === 'review.t1') {
                return json_encode(['issues' => [['type' => 'wrong_number', 'detail' => 'Source says 6 protons', 'segment' => 's1']]]);
            }
            if ($st === 'review.t2') {
                return json_encode(['issues' => []]);
            }
            if ($st === 'repair.t1') {
                return "## Atoms\n\n".str_repeat('Repaired text keeps the 6 protons of carbon and the lecturer example. ', 8)." {{src:s1}}\n";
            }

            return $this->goodSection($st, $pr);
        };
        $p = new SummaryPipeline($this->provider($answer, $log));
        $lec = $this->lecture();
        $r = $p->run($lec, self::CHEM, 'study');

        $stages = array_column($log, 'stage');
        $this->assertContains('repair.t1', $stages);
        $this->assertNotContains('repair.t2', $stages); // untouched section is never rewritten
        $this->assertStringContainsString('Repaired text', $r['content']);
        $this->assertSame('applied', SummaryPipelineRun::first()->sections['t1']['repair']);

        $n = count($log);
        $p->run($lec, self::CHEM, 'study'); // same input: nothing is re-sent or re-billed
        $this->assertSame($n, count($log));
    }

    public function test_bad_repair_is_rejected_and_invalid_review_json_is_flagged_not_fatal(): void
    {
        config(['ai_pipeline.review' => true]);
        $answer = function ($st, $pr) {
            if ($st === 'plan') {
                return $this->plan2();
            }
            if ($st === 'review.t1') {
                return json_encode(['issues' => [['type' => 'unsupported_claim', 'detail' => 'Claim not in source']]]);
            }
            if ($st === 'review.t2') {
                return 'not json at all';
            }
            if ($st === 'repair.t1') {
                return 'too short'; // fails the deterministic checks
            }

            return $this->goodSection($st, $pr);
        };
        $r = (new SummaryPipeline($this->provider($answer)))->run($this->lecture(), self::CHEM, 'study');

        $sec = SummaryPipelineRun::first()->sections;
        $this->assertSame('rejected', $sec['t1']['repair']);
        $this->assertStringNotContainsString('too short', $r['content']);
        $this->assertContains('review_unsupported_claim', array_column($sec['t1']['flags'], 'type'));
        $this->assertContains('review_unavailable', array_column($sec['t2']['flags'], 'type'));
        $this->assertSame('complete', SummaryPipelineRun::first()->status);
    }

    public function test_study_materials_are_grounded_validated_localized_and_resume_safe(): void
    {
        config(['ai_pipeline.study_materials' => true]);
        $log = [];
        $answer = function ($st, $pr) {
            if ($st === 'plan') {
                return $this->plan2();
            }
            if ($st === 'materials') {
                return json_encode([
                    'glossary' => [['term' => 'Atoms', 'definition' => 'Basic units.'], ['term' => 'Quasar', 'definition' => 'Not in text.']],
                    'mcq' => [
                        ['question' => 'Q1?', 'options' => ['a', 'b', 'c', 'd'], 'answer_index' => 2, 'explanation' => 'because'],
                        ['question' => 'Bad?', 'options' => ['a', 'b'], 'answer_index' => 0],
                        ['question' => 'Bad2?', 'options' => ['a', 'b', 'c', 'd'], 'answer_index' => 9],
                    ],
                    'open_questions' => [['question' => 'Explain atoms', 'model_answer' => 'They consist of ...'], ['question' => 'No answer', 'model_answer' => '']],
                    'revision' => ['Know the pH scale'],
                ]);
            }

            return $this->goodSection($st, $pr);
        };
        $p = new SummaryPipeline($this->provider($answer, $log));
        $lec = $this->lecture('he');
        $r = $p->run($lec, self::CHEM, 'study');

        $this->assertStringContainsString('## חומרי לימוד', $r['content']);
        $this->assertStringContainsString('**Atoms**', $r['content']);
        $this->assertStringNotContainsString('Quasar', $r['content']);       // ungrounded term dropped
        $this->assertStringContainsString('Q1?', $r['content']);
        $this->assertStringNotContainsString('Bad?', $r['content']);          // not exactly 4 options
        $this->assertStringNotContainsString('Bad2?', $r['content']);         // invalid answer index
        $this->assertStringContainsString('Explain atoms', $r['content']);
        $this->assertStringNotContainsString('No answer', $r['content']);     // no model answer
        $this->assertEqualsCanonicalizing(['glossary' => 1, 'mcq' => 1, 'open' => 1, 'revision' => 1], SummaryPipelineRun::first()->sections['_materials']['counts']); // MySQL JSON reorders keys

        $n = count($log);
        $p->run($lec, self::CHEM, 'study');
        $this->assertSame($n, count($log)); // resumed: not re-sent

        $log2 = [];
        (new SummaryPipeline($this->provider($answer, $log2)))->run($this->lecture(), self::CHEM, 'review');
        $this->assertNotContains('materials', array_column($log2, 'stage')); // review mode stays short
    }

    public function test_failed_materials_call_keeps_the_complete_summary(): void
    {
        config(['ai_pipeline.study_materials' => true]);
        $answer = function ($st, $pr) {
            if ($st === 'plan') {
                return $this->plan2();
            }
            if ($st === 'materials') {
                throw new AiRequestFailedException('boom');
            }

            return $this->goodSection($st, $pr);
        };
        $r = (new SummaryPipeline($this->provider($answer)))->run($this->lecture(), self::CHEM, 'study');
        $this->assertStringContainsString('## Atoms', $r['content']);
        $this->assertContains('study_materials_unavailable', array_column($r['flags'], 'type'));
        $this->assertSame('complete', SummaryPipelineRun::first()->status);
    }
}
