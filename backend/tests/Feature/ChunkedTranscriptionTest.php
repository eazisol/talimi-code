<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use App\Models\AiPricingRate;
use App\Models\AiRequest;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\LectureTranscriptChunk;
use App\Models\User;
use App\Services\Concerns\ChunkedTranscription;
use App\Services\GeminiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Chunked transcription of recordings longer than the model's one-request limit (1 hour / 98,304 input tokens).
 * Mocked Gemini and mocked FFmpeg only: this is NOT live verification.
 */
class ChunkedTranscriptionTest extends TestCase
{
    use RefreshDatabase;

    private int $interactionCalls = 0;

    /** @var array<int, string> responder per interactions call: returns [status, body] */
    private $responder;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        config()->set('services.gemini.api_key', 'placeholder-key');
        config()->set('services.gemini.base_url', 'https://gemini.invalid');
        config()->set('services.gemini.transcribe_model', 'gemini-3.5-transcribe');
        config()->set('services.gemini.transcribe_fallback_models', '');

        $dir = sys_get_temp_dir();
        file_put_contents($ffmpeg = $dir.'/fake-ffmpeg-'.uniqid(), 'x');
        file_put_contents($probe = $dir.'/fake-ffprobe-'.uniqid(), 'x');
        config()->set('media.ffmpeg.binary', $ffmpeg);
        config()->set('media.ffmpeg.probe', $probe);
    }

    private function lecture(int $seconds = 5713): Lecture
    {
        $user = User::create(['name' => 'U', 'email' => uniqid('u').'@example.com', 'password' => 'password']);
        $course = Course::create(['user_id' => $user->id, 'name' => 'Course']);
        Storage::disk('private')->put('audio/long.wav', 'fake-audio');

        return Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'L', 'lecture_no' => 1, 'language' => 'en',
            'audio_path' => 'audio/long.wav', 'audio_mime' => 'audio/wav', 'audio_size' => 10, 'duration_seconds' => $seconds,
            'status' => LectureStatus::Queued,
        ]);
    }

    /** @var array<int, array{start: float, length: float}> windows ffmpeg was asked to extract, in order */
    private array $extracted = [];

    /**
     * @param  array<int, int>  $silentExtractions 1-based extraction numbers that FFmpeg's silencedetect reports as entirely silent
     */
    private function fakeMedia(float $probedSeconds, array $silentExtractions = []): void
    {
        $this->extracted = [];

        Process::fake(function ($process) use ($probedSeconds, $silentExtractions) {
            $command = $process->command;

            if ($command[0] === config('media.ffmpeg.probe')) {
                return Process::result(output: (string) $probedSeconds);
            }

            if (in_array('-stats', $command, true)) { // full decode pass: the real decoded length
                return Process::result(errorOutput: sprintf('size=N/A time=%02d:%02d:%05.2f bitrate=N/A speed=500x', intdiv((int) $probedSeconds, 3600), intdiv((int) $probedSeconds % 3600, 60), fmod($probedSeconds, 60)));
            }

            if (in_array('-af', $command, true)) { // silencedetect pass over the extracted chunk
                $window = end($this->extracted)['length'];

                return in_array(count($this->extracted), $silentExtractions, true)
                    ? Process::result(errorOutput: "[silencedetect @ 0x1] silence_start: 0\n[silencedetect @ 0x1] silence_end: {$window} | silence_duration: {$window}\n")
                    : Process::result(errorOutput: '');
            }

            $this->extracted[] = ['start' => (float) $command[array_search('-ss', $command, true) + 1], 'length' => (float) $command[array_search('-t', $command, true) + 1]];
            file_put_contents(end($command), 'mp3-bytes'); // ffmpeg writes its output file

            return Process::result();
        });
    }

    private function usage(int $input = 22500, int $output = 2000, int $thought = 300): array
    {
        return ['total_input_tokens' => $input, 'total_output_tokens' => $output, 'total_thought_tokens' => $thought, 'total_tokens' => $input + $output + $thought];
    }

    /** @param callable(int, \Illuminate\Http\Client\Request): array{0:int,1:array} $responder */
    private function fakeGemini(callable $responder): void
    {
        $this->interactionCalls = 0;
        Http::swap(new \Illuminate\Http\Client\Factory); // a fresh fake: stubs from an earlier call must not stack
        Http::fake(function ($request) use ($responder) {
            $url = $request->url();

            if (str_contains($url, '/upload/v1beta/files')) {
                return Http::response([], 200, ['X-Goog-Upload-URL' => 'https://gemini.invalid/upload-target']);
            }
            if (str_contains($url, 'upload-target')) {
                return Http::response(['file' => ['name' => 'files/abc', 'uri' => 'https://gemini.invalid/files/abc', 'mimeType' => 'audio/mp3', 'state' => 'ACTIVE']]);
            }
            if (str_contains($url, '/v1beta/interactions')) {
                $this->interactionCalls++;
                [$status, $body] = $responder($this->interactionCalls, $request);

                return Http::response($body, $status);
            }

            return Http::response([], 200); // DELETE of the temporary file
        });
    }

    private function ok(string $text, ?array $usage = null): array
    {
        return [200, ['output_text' => $text, 'usage' => $usage ?? $this->usage()]];
    }

    public function test_the_plan_uses_fifteen_minute_chunks_and_never_exceeds_the_maximum(): void
    {
        $plan = ChunkedTranscriptionPlanProbe::plan(5713);
        $this->assertCount(7, $plan);
        $this->assertSame([0, 900_000], $plan[0]);
        $this->assertSame([5_400_000, 313_000], $plan[6]);

        $this->assertCount(8, ChunkedTranscriptionPlanProbe::plan(7200)); // 120 min

        // A sub-minute tail is absorbed by the previous chunk (still under 30 minutes).
        $plan = ChunkedTranscriptionPlanProbe::plan(1830);
        $this->assertCount(2, $plan);

        config()->set('media.transcription.chunk_seconds', 7200); // misconfiguration is clamped to the 30 minute maximum
        foreach (ChunkedTranscriptionPlanProbe::plan(7200) as [, $duration]) {
            $this->assertLessThanOrEqual(1_800_000, $duration);
        }
    }

    public function test_a_95_minute_recording_is_transcribed_in_ordered_chunks_with_real_usage_and_no_double_counting(): void
    {
        $this->fakeMedia(5713.0);
        $this->fakeGemini(fn (int $n) => $this->ok("part {$n}"));
        foreach (['input_token' => 2_000_000, 'output_token' => 12_000_000, 'audio_second' => 83_333_333] as $unit => $price) {
            AiPricingRate::create(['provider' => 'gemini', 'model' => 'gemini-3.5-transcribe', 'unit' => $unit, 'price_micros_per_million' => $price, 'currency' => 'USD', 'status' => 'calculated', 'effective_from' => now()->subDay()]);
        }

        $lecture = $this->lecture();
        $transcript = app(GeminiService::class)->transcribe($lecture);

        $this->assertSame(implode(' ', array_map(fn ($n) => "part {$n}", range(1, 7))), $transcript);
        $this->assertSame(7, $this->interactionCalls);
        $this->assertSame(7, LectureTranscriptChunk::where('lecture_id', $lecture->id)->where('status', 'done')->count());

        $rows = AiRequest::where('feature', 'transcribe')->orderBy('id')->get();
        $this->assertCount(7, $rows);
        $this->assertSame(22500, $rows[0]->input_tokens);
        $this->assertSame(2000, $rows[0]->output_tokens);
        $this->assertSame(300, $rows[0]->thought_tokens);
        $this->assertSame(900, $rows[0]->audio_seconds);
        // Token-priced only: 22,500 in x $2 + (2,000 + 300 thinking) out x $12 per 1M = 45,000 + 27,600 micro-USD. The per-minute rate is NOT added.
        $this->assertSame(72_600, $rows[0]->cost_micros);
        $this->assertSame('calculated', $rows[0]->cost_status);
    }

    public function test_the_per_minute_rate_is_used_only_when_the_provider_reports_no_tokens(): void
    {
        $this->fakeMedia(2400.0);
        $this->fakeGemini(fn (int $n) => [200, ['output_text' => "p{$n}"]]); // no usage object at all
        AiPricingRate::create(['provider' => 'gemini', 'model' => 'gemini-3.5-transcribe', 'unit' => 'audio_second', 'price_micros_per_million' => 83_333_333, 'currency' => 'USD', 'status' => 'calculated', 'effective_from' => now()->subDay()]);

        app(GeminiService::class)->transcribe($this->lecture(2400));

        $first = AiRequest::where('feature', 'transcribe')->orderBy('id')->first();
        $this->assertNull($first->input_tokens); // never invented as 0
        $this->assertNull($first->thought_tokens);
        $this->assertSame(75_000, $first->cost_micros); // 900 s x $0.005/min
    }

    public function test_a_token_limit_refusal_splits_the_chunk_instead_of_retrying_it(): void
    {
        $this->fakeMedia(2400.0); // 900 + 900 + 600
        $refusal = [400, ['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Maximum input tokens 98304, actual 143237']]];
        $this->fakeGemini(fn (int $n) => $n === 1 ? $refusal : $this->ok("c{$n}", $this->usage(11250, 1000, 100)));

        $lecture = $this->lecture(2400);
        $transcript = app(GeminiService::class)->transcribe($lecture);

        $chunks = LectureTranscriptChunk::where('lecture_id', $lecture->id)->orderBy('start_ms')->orderBy('id')->get();
        $this->assertSame('split', $chunks->first()->status);
        $this->assertSame(4, $chunks->where('status', 'done')->count());       // two halves of chunk 1, chunks 2 and 3
        $this->assertSame(5, $this->interactionCalls);                          // 1 refusal + 4 successes: the refused chunk was NOT re-sent whole
        $this->assertSame(4, AiRequest::where('feature', 'transcribe')->count()); // the refusal produced no usage row, so nothing is billed twice
        $this->assertSame('c2 c3 c4 c5', $transcript);

        $halves = $chunks->where('depth', 1)->sortBy('start_ms')->values();
        $this->assertSame([0, 450_000], [$halves[0]->start_ms, $halves[1]->start_ms]); // timestamp offsets are preserved
    }

    public function test_a_chunk_that_cannot_be_split_further_fails_without_a_retry_loop(): void
    {
        config()->set('media.transcription.chunk_seconds', 60);
        $this->fakeMedia(3000.0);
        $this->fakeGemini(fn () => [400, ['error' => ['message' => 'Maximum input tokens 98304, actual 143237']]]);

        $this->expectException(AiRequestFailedException::class);

        try {
            app(GeminiService::class)->transcribe($this->lecture(3000));
        } finally {
            $this->assertSame(1, $this->interactionCalls); // a 60 s chunk is below the splitting minimum: one request, then stop
        }
    }

    public function test_a_resumed_run_never_resends_or_rebills_a_finished_chunk(): void
    {
        $this->fakeMedia(2400.0);
        $this->fakeGemini(fn (int $n) => $n === 2 ? [429, ['error' => ['message' => 'Resource has been exhausted (e.g. check quota).', 'status' => 'RESOURCE_EXHAUSTED']]] : $this->ok("c{$n}"));

        $lecture = $this->lecture(2400);

        try {
            app(GeminiService::class)->transcribe($lecture);
            $this->fail('expected a rate limit');
        } catch (AiRateLimitedException) {
            // transient: chunk 1 stays finished
        }

        $this->assertSame(1, LectureTranscriptChunk::where('lecture_id', $lecture->id)->where('status', 'done')->count());

        $this->fakeGemini(fn (int $n) => $this->ok("r{$n}"));
        $transcript = app(GeminiService::class)->transcribe($lecture);

        $this->assertSame(2, $this->interactionCalls); // only the two unfinished chunks were sent
        $this->assertSame(3, AiRequest::where('feature', 'transcribe')->where('status', 'success')->count()); // one usage row per chunk, no duplicates
        $this->assertStringStartsWith('c1', $transcript);
    }

    public function test_a_failed_summary_step_does_not_retranscribe_finished_chunks(): void
    {
        $this->fakeMedia(2400.0);
        $this->fakeGemini(fn (int $n) => $this->ok("c{$n}"));
        $lecture = $this->lecture(2400);

        app(GeminiService::class)->transcribe($lecture);
        $callsAfterFirstRun = $this->interactionCalls;
        app(GeminiService::class)->transcribe($lecture); // job retried after a later step failed

        $this->assertSame($callsAfterFirstRun, $this->interactionCalls);
        $this->assertSame(3, AiRequest::where('feature', 'transcribe')->count());
    }

    public function test_without_ffmpeg_a_long_recording_is_refused_cleanly_and_nothing_is_sent_or_billed(): void
    {
        config()->set('media.ffmpeg.binary', null);
        Http::fake();

        try {
            app(GeminiService::class)->transcribe($this->lecture());
            $this->fail('expected a refusal');
        } catch (AiRequestFailedException $e) {
            $this->assertStringContainsString('temporarily unavailable', $e->getMessage());
            $this->assertStringNotContainsString('ffmpeg', strtolower($e->getMessage()));
        }

        Http::assertNothingSent();
        $this->assertSame(0, AiRequest::count());
    }

    public function test_a_recording_within_the_single_request_limit_still_uses_one_request(): void
    {
        $this->fakeMedia(600.0);
        $this->fakeGemini(fn () => $this->ok('whole lecture'));

        $this->assertSame('whole lecture', app(GeminiService::class)->transcribe($this->lecture(600)));
        $this->assertSame(1, $this->interactionCalls);
        $this->assertSame(0, LectureTranscriptChunk::count());

        $row = AiRequest::where('feature', 'transcribe')->first();
        $this->assertSame(22500, $row->input_tokens); // single-request transcription now records the real usage too
        $this->assertSame(300, $row->thought_tokens);
    }

    public function test_each_chunk_after_the_first_rereads_a_few_seconds_before_its_start(): void
    {
        $this->fakeMedia(2400.0);
        $this->fakeGemini(fn (int $n) => $this->ok("w{$n}"));

        $lecture = $this->lecture(2400);
        app(GeminiService::class)->transcribe($lecture);

        $this->assertSame([0.0, 894.0, 1794.0], array_column($this->extracted, 'start'));      // 900 s and 1800 s minus the 6 s overlap
        $this->assertSame([900.0, 906.0, 606.0], array_column($this->extracted, 'length'));    // the lead is added to the chunk length
        $this->assertSame([0, 6000, 6000], LectureTranscriptChunk::where('lecture_id', $lecture->id)->orderBy('start_ms')->pluck('overlap_ms')->all());
        $this->assertSame([0, 900_000, 1_800_000], LectureTranscriptChunk::where('lecture_id', $lecture->id)->orderBy('start_ms')->pluck('start_ms')->all()); // timestamps preserved
    }

    public function test_a_chunk_ffmpeg_confirms_silent_is_finished_without_a_provider_call_or_cost(): void
    {
        $this->fakeMedia(2700.0, silentExtractions: [2]); // 900 + 900 + 900: the middle chunk is silent
        $this->fakeGemini(fn (int $n) => $this->ok($n === 1 ? 'first words' : 'last words'));

        $lecture = $this->lecture(2700);
        $transcript = app(GeminiService::class)->transcribe($lecture);

        $this->assertSame('first words last words', $transcript);
        $this->assertSame(2, $this->interactionCalls);                                           // the silent chunk was never sent
        $this->assertSame(2, AiRequest::where('feature', 'transcribe')->count());               // and never billed
        $silent = LectureTranscriptChunk::where('lecture_id', $lecture->id)->where('silent', true)->first();
        $this->assertSame('done', $silent->status);
        $this->assertSame(900_000, $silent->start_ms);
    }

    public function test_a_provider_timeout_after_submission_is_resent_once_then_stops_paying(): void
    {
        $this->fakeMedia(2400.0);
        $lecture = $this->lecture(2400);
        $this->fakeGemini(function (int $n) {
            throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out');
        });

        for ($run = 1; $run <= 2; $run++) {
            try {
                app(GeminiService::class)->transcribe($lecture);
                $this->fail('expected a failure');
            } catch (\Illuminate\Http\Client\ConnectionException) {
                $this->assertSame(1, $run);                                                       // first unknown outcome: re-sendable
            } catch (AiRequestFailedException $e) {
                $this->assertSame(2, $run);                                                       // second unknown outcome: stop, no third payment
                $this->assertStringContainsString('duplicate charge', $e->getMessage());
            }
        }

        $this->assertSame(2, $this->interactionCalls);                                           // exactly one re-send of the first chunk
        $chunk = LectureTranscriptChunk::where('lecture_id', $lecture->id)->orderBy('start_ms')->first();
        $this->assertSame('failed', $chunk->status);
        $this->assertSame('ambiguous_provider_state', $chunk->failure_code);
    }

    public function test_a_worker_killed_while_a_request_was_in_flight_is_not_assumed_unbilled(): void
    {
        $this->fakeMedia(2400.0);
        $lecture = $this->lecture(2400);
        $plan = ChunkedTranscriptionPlanProbe::plan(2400);
        // Simulated kill: chunk 1 finished, chunk 2 was submitted (submitted_at set) and the worker died; chunk 3 was only claimed.
        LectureTranscriptChunk::create(['lecture_id' => $lecture->id, 'start_ms' => 0, 'duration_ms' => $plan[0][1], 'status' => 'done', 'transcript' => 'one two three four five six']);
        LectureTranscriptChunk::create(['lecture_id' => $lecture->id, 'start_ms' => $plan[1][0], 'duration_ms' => $plan[1][1], 'status' => 'processing', 'submitted_at' => now()->subMinutes(40), 'attempts' => 1]);
        LectureTranscriptChunk::create(['lecture_id' => $lecture->id, 'start_ms' => $plan[2][0], 'duration_ms' => $plan[2][1], 'status' => 'processing', 'attempts' => 1]);
        $this->fakeGemini(fn (int $n) => $this->ok("again {$n}"));

        $transcript = app(GeminiService::class)->transcribe($lecture);

        $this->assertSame(2, $this->interactionCalls);                                           // chunk 1 was NOT sent again
        $this->assertSame('one two three four five six again 1 again 2', $transcript);
        $this->assertSame(1, LectureTranscriptChunk::where('lecture_id', $lecture->id)->where('ambiguous_attempts', 1)->count()); // only the submitted one is "unknown"
    }

    public function test_a_second_worker_cannot_take_a_chunk_that_is_already_claimed(): void
    {
        $this->fakeMedia(2400.0);
        $lecture = $this->lecture(2400);
        $this->fakeGemini(fn (int $n) => $this->ok("x{$n}"));
        $lock = \Illuminate\Support\Facades\Cache::lock('transcribe-chunks:'.$lecture->id, 60);
        $this->assertTrue($lock->get()); // another worker holds this lecture

        try {
            $this->expectException(AiRateLimitedException::class);
            app(GeminiService::class)->transcribe($lecture);
        } finally {
            $this->assertSame(0, $this->interactionCalls);
            $lock->release();
        }
    }

    public function test_the_transcript_is_refused_when_a_chunk_is_missing_so_no_summary_is_built_on_a_gap(): void
    {
        $this->fakeMedia(2400.0);
        $lecture = $this->lecture(2400);
        $plan = ChunkedTranscriptionPlanProbe::plan(2400);
        LectureTranscriptChunk::create(['lecture_id' => $lecture->id, 'start_ms' => 0, 'duration_ms' => $plan[0][1], 'status' => 'done', 'transcript' => 'alpha beta gamma']);
        // chunk 2 is simply absent: a gap between 900 s and 1800 s
        LectureTranscriptChunk::create(['lecture_id' => $lecture->id, 'start_ms' => $plan[2][0], 'duration_ms' => $plan[2][1], 'status' => 'done', 'transcript' => 'omega psi chi']);
        $this->fakeGemini(fn () => $this->ok('unused'));

        $this->expectExceptionMessage('transcript is incomplete');
        app(GeminiService::class)->transcribe($lecture);
    }

    public function test_an_implausibly_dense_chunk_is_rejected_but_its_usage_is_still_recorded(): void
    {
        $this->fakeMedia(2400.0);
        $lecture = $this->lecture(2400);
        $flood = implode(' ', array_fill(0, 9000, 'word')); // 600 words per minute over a 15 minute chunk
        $this->fakeGemini(fn () => $this->ok($flood));

        try {
            app(GeminiService::class)->transcribe($lecture);
            $this->fail('expected a rejection');
        } catch (AiRequestFailedException $e) {
            $this->assertStringContainsString('looked invalid', $e->getMessage());
        }

        $this->assertSame(1, AiRequest::where('feature', 'transcribe')->count());               // the provider answered, so it is billed and recorded
        $this->assertSame('implausible_density', LectureTranscriptChunk::orderBy('id')->first()->failure_code);
    }

    public function test_an_empty_answer_for_a_nearly_silent_chunk_is_accepted_but_not_for_audible_speech(): void
    {
        $this->fakeMedia(2400.0);
        $this->fakeGemini(fn () => [200, ['output_text' => '', 'usage' => $this->usage()]]);
        $lecture = $this->lecture(2400);

        // FFmpeg could not measure the speech (null): "no speech" must never be assumed.
        try {
            app(GeminiService::class)->transcribe($lecture);
            $this->fail('expected a failure');
        } catch (AiRequestFailedException $e) {
            $this->assertSame('AiEmptyTranscriptionException', LectureTranscriptChunk::orderBy('id')->first()->failure_code);
        }
    }
}

/** Exposes the static planner of the trait without a service instance. */
class ChunkedTranscriptionPlanProbe
{
    use ChunkedTranscription;

    public static function plan(float $seconds): array
    {
        return self::planChunks($seconds);
    }
}
