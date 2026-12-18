<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Exceptions\AiNotConfiguredException;
use App\Exceptions\AiQuotaExhaustedException;
use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use App\Jobs\ProcessLectureJob;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\User;
use App\Services\AiService;
use App\Services\GeminiService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Support\LectureFailure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Batch 11 Gemini wiring audit. Http::fake only: no real provider call, no real key.
 *
 * Complements B7GeminiRetryAndConfigTest (which already covers missing key per
 * service method and per controller) with: config-only routing, queued-job safety
 * for a missing key, 5xx on the upload path, and malformed 200 responses.
 */
class B11GeminiWiringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        config()->set('services.summary_model', 'gemini');
        config()->set('services.gemini.api_key', 'placeholder-key');
        config()->set('services.gemini.base_url', 'https://gemini.invalid');
        config()->set('services.gemini.summary_model', 'cfg-model');
        config()->set('services.gemini.summary_fallback_models', 'cfg-model');
    }

    private function lecture(array $attributes = []): Lecture
    {
        $user = User::create(['name' => 'U', 'email' => uniqid('u').'@example.com', 'password' => 'password']);
        $course = Course::create(['user_id' => $user->id, 'name' => 'Course']);
        Storage::disk('private')->put('audio/one.mp3', 'fake-audio');

        return Lecture::create(array_merge([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'L', 'lecture_no' => 1, 'language' => 'en',
            'audio_path' => 'audio/one.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 10,
        ], $attributes));
    }

    private function ok(string $text): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response([
            'candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['totalTokenCount' => 1],
        ]);
    }

    public function test_every_text_feature_reaches_the_provider_through_config_only(): void
    {
        Http::fake(['*' => $this->ok('[{"term":"a","definition":"b"}]')]);
        $gemini = app(GeminiService::class);

        $gemini->answerQuestion('material', 'why?');

        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://gemini.invalid/v1beta/models/cfg-model:generateContent')
            && $request->header('x-goog-api-key') === ['placeholder-key']
            && ! str_contains($request->url(), 'placeholder-key'));
    }

    public function test_the_driver_follows_summary_model_config(): void
    {
        Http::fake(['*' => $this->ok('answer')]);

        $this->assertSame('answer', app(AiService::class)->answerQuestion('m', 'q'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'gemini.invalid'));
    }

    public function test_a_queued_lecture_job_with_no_key_fails_safely_without_a_stack_trace_or_key(): void
    {
        config()->set('services.gemini.api_key', null);
        Http::fake();
        $lecture = $this->lecture(['status' => LectureStatus::Queued]);

        (new ProcessLectureJob($lecture))->handle(app(AiService::class), app(NotificationService::class));

        $lecture->refresh();
        $this->assertSame(LectureStatus::Failed, $lecture->status);
        $this->assertSame(AiNotConfiguredException::USER_MESSAGE, $lecture->failure_reason);
        $this->assertStringNotContainsString('GEMINI', (string) $lecture->failure_reason);
        $this->assertStringNotContainsString('.php', (string) $lecture->failure_reason);
        Http::assertNothingSent();
    }

    public function test_a_5xx_on_the_audio_upload_start_is_retryable(): void
    {
        Http::fake(['*upload/v1beta/files' => Http::response(['error' => ['message' => 'unavailable']], 503)]);

        $this->expectException(AiRateLimitedException::class);

        app(GeminiService::class)->transcribe($this->lecture());
    }

    public function test_a_4xx_on_the_audio_upload_start_is_permanent(): void
    {
        Http::fake(['*upload/v1beta/files' => Http::response(['error' => ['message' => 'bad key']], 403)]);

        try {
            app(GeminiService::class)->transcribe($this->lecture());
            $this->fail('Expected a failure.');
        } catch (AiRequestFailedException $e) {
            $this->assertNotInstanceOf(AiRateLimitedException::class, $e);
            $this->assertStringNotContainsString('placeholder-key', $e->getMessage());
        }
    }

    public function test_a_non_json_200_body_fails_cleanly_instead_of_crashing(): void
    {
        Http::fake(['*' => Http::response('<html>gateway</html>', 200)]);

        $this->expectException(AiRequestFailedException::class);

        app(GeminiService::class)->answerQuestion('m', 'q');
    }

    public function test_malformed_parts_are_skipped_not_fatal(): void
    {
        Http::fake(['*' => Http::response([
            'candidates' => [['content' => ['parts' => ['stray', ['text' => ['nested']], ['text' => 'real answer']]], 'finishReason' => 'STOP']],
        ])]);

        $this->assertSame('real answer', app(GeminiService::class)->answerQuestion('m', 'q'));
    }

    public function test_malformed_glossary_and_quiz_payloads_fail_with_a_provider_error(): void
    {
        Http::fake(['*' => $this->ok('{"not":"a list of terms"}')]);
        $gemini = app(GeminiService::class);

        foreach ([fn () => $gemini->generateGlossary('m'), fn () => $gemini->generateQuizQuestions('m')] as $call) {
            try {
                $call();
                $this->fail('Expected a failure.');
            } catch (AiRequestFailedException $e) {
                $this->assertNotInstanceOf(AiRateLimitedException::class, $e);
            }
        }
    }

    public function test_queue_timeouts_are_ordered_job_below_retry_after(): void
    {
        $job = new ProcessLectureJob($this->lecture());

        $this->assertGreaterThan($job->timeout, (int) config('queue.connections.database.retry_after'));
        $this->assertGreaterThanOrEqual(900, $job->timeout);
    }

    public function test_the_daily_cap_defaults_to_off(): void
    {
        $this->assertSame(0, (int) config('services.ai_limits.daily_interactive_calls'));
    }

    // ---- follow-up: bounded retries, quota, upload reuse, connection errors, model check ----

    private function quotaBody(string $quotaId): array
    {
        return ['error' => [
            'code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'You exceeded your current quota',
            'details' => [['@type' => 'type.googleapis.com/google.rpc.QuotaFailure', 'violations' => [['quotaId' => $quotaId]]]],
        ]];
    }

    /** @param  array{gen: int|string}  $state */
    private function fakeProvider(array &$state): void
    {
        Http::fake(function (Request $request) use (&$state) {
            $url = $request->url();

            if ($request->method() === 'POST' && str_ends_with($url, '/upload/v1beta/files')) {
                return Http::response('', 200, ['X-Goog-Upload-URL' => 'https://gemini.invalid/upload/session1']);
            }
            if (str_ends_with($url, '/upload/session1')) {
                return Http::response(['file' => ['name' => 'files/abc', 'uri' => 'https://gemini.invalid/files/abc', 'mimeType' => 'audio/mpeg', 'state' => 'ACTIVE']]);
            }
            if (str_ends_with($url, '/v1beta/files/abc')) {
                return $request->method() === 'GET'
                    ? Http::response(['state' => 'ACTIVE'])
                    : Http::response([]);
            }
            if (str_contains($url, '/v1beta/files/')) {
                return Http::response([], 404);
            }

            return match ($state['gen']) {
                'quota' => Http::response($this->quotaBody('GenerateRequestsPerDayPerProjectPerModel'), 429),
                503 => Http::response(['error' => ['message' => 'busy']], 503),
                default => $this->ok('Transcript text'),
            };
        });
    }

    private function uploadStarts(): int
    {
        return Http::recorded(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/upload/v1beta/files'))->count();
    }

    private function useSingleTranscribeModel(): void
    {
        config()->set('services.gemini.transcribe_model', 'cfg-model');
        config()->set('services.gemini.transcribe_fallback_models', 'cfg-model');
    }

    public function test_daily_quota_is_distinguished_from_a_temporary_rate_limit(): void
    {
        $gemini = app(GeminiService::class);

        Http::fake(['*' => Http::response($this->quotaBody('GenerateRequestsPerDayPerProjectPerModel'), 429)]);
        try {
            $gemini->answerQuestion('m', 'q');
            $this->fail('Expected quota exception.');
        } catch (AiQuotaExhaustedException $e) {
            $this->assertSame(AiQuotaExhaustedException::USER_MESSAGE, $e->getMessage());
            $this->assertNotInstanceOf(AiRateLimitedException::class, $e);
        }
    }

    public function test_per_minute_bare_and_unparseable_429s_stay_temporary(): void
    {
        $bodies = [
            $this->quotaBody('GenerateRequestsPerMinutePerProjectPerModel'),
            ['error' => ['message' => 'quota']],
            'not json',
        ];

        foreach ($bodies as $body) {
            Http::fake(['*' => Http::response($body, 429)]);

            try {
                app(GeminiService::class)->answerQuestion('m', 'q');
                $this->fail('Expected a rate limit.');
            } catch (AiQuotaExhaustedException) {
                $this->fail('A non-daily 429 must stay temporary.');
            } catch (AiRateLimitedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_quota_failure_fails_the_lecture_without_requeue_and_without_a_second_upload(): void
    {
        Queue::fake();
        $state = ['gen' => 'quota'];
        $this->fakeProvider($state);
        $this->useSingleTranscribeModel();
        $lecture = $this->lecture(['status' => LectureStatus::Queued]);

        (new ProcessLectureJob($lecture))->handle(app(AiService::class), app(NotificationService::class));

        $lecture->refresh();
        $this->assertSame(LectureStatus::Failed, $lecture->status);
        $this->assertSame(AiQuotaExhaustedException::USER_MESSAGE, $lecture->failure_reason);
        $this->assertSame('quota_exhausted', LectureFailure::code($lecture->failure_reason));
        $this->assertFalse($lecture->failedBecauseRetryableProviderOutage());
        Queue::assertNothingPushed();
        $this->assertSame(1, $this->uploadStarts());
    }

    public function test_a_retry_after_a_temporary_failure_reuses_the_uploaded_file(): void
    {
        $state = ['gen' => 503];
        $this->fakeProvider($state);
        $this->useSingleTranscribeModel();
        $lecture = $this->lecture();
        $gemini = app(GeminiService::class);

        try {
            $gemini->transcribe($lecture);
            $this->fail('Expected a temporary failure.');
        } catch (AiRateLimitedException) {
            $this->assertNotNull(Cache::get('gemini-upload:'.$lecture->id));
        }

        $state['gen'] = 200;
        $this->assertSame('Transcript text', $gemini->transcribe($lecture));

        $this->assertSame(1, $this->uploadStarts());
        $this->assertNull(Cache::get('gemini-upload:'.$lecture->id));
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/v1beta/files/abc'));
    }

    public function test_an_expired_cached_upload_is_replaced_by_a_fresh_upload(): void
    {
        $state = ['gen' => 200];
        $this->fakeProvider($state);
        $this->useSingleTranscribeModel();
        $lecture = $this->lecture();
        Cache::put('gemini-upload:'.$lecture->id, ['name' => 'files/gone', 'uri' => 'https://gemini.invalid/files/gone', 'mimeType' => 'audio/mpeg'], 60);

        $this->assertSame('Transcript text', app(GeminiService::class)->transcribe($lecture));
        $this->assertSame(1, $this->uploadStarts());
    }

    public function test_outage_requeues_are_bounded_and_then_fail_with_a_safe_reason(): void
    {
        Queue::fake();
        config()->set('services.ai_limits.provider_outage_max_reschedules', 2);

        $under = $this->lecture(['status' => LectureStatus::Queued]);
        (new ProcessLectureJob($under, 1))->failed(new AiRateLimitedException('Gemini x failed (HTTP 503)'));
        Queue::assertPushed(ProcessLectureJob::class, fn ($job) => $job->outageReschedules === 2);

        Queue::fake();
        $capped = $this->lecture(['status' => LectureStatus::Queued]);
        (new ProcessLectureJob($capped, 2))->failed(new AiRateLimitedException('Gemini x failed (HTTP 503)'));

        $capped->refresh();
        Queue::assertNotPushed(ProcessLectureJob::class);
        $this->assertSame(LectureStatus::Failed, $capped->status);
        $this->assertSame(ProcessLectureJob::PROVIDER_STILL_DOWN_REASON, $capped->failure_reason);
        $this->assertFalse($capped->failedBecauseRetryableProviderOutage());
        $this->assertSame('provider_unavailable', LectureFailure::code($capped->failure_reason));
    }

    public function test_a_connection_timeout_is_retryable_then_bounded_with_a_useful_reason(): void
    {
        Queue::fake();
        config()->set('services.ai_limits.provider_outage_max_reschedules', 0);
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out https://secret.example/?key=abc'));
        $lecture = $this->lecture(['status' => LectureStatus::Queued]);
        $job = new ProcessLectureJob($lecture);

        try {
            $job->handle(app(AiService::class), app(NotificationService::class));
            $this->fail('Expected a retryable exception.');
        } catch (AiRateLimitedException $e) {
            $this->assertSame(ProcessLectureJob::PROVIDER_UNREACHABLE_REASON, $e->getMessage());
        }

        $this->assertSame(LectureStatus::Queued, $lecture->fresh()->status);

        $job->failed(new AiRateLimitedException(ProcessLectureJob::PROVIDER_UNREACHABLE_REASON));

        $lecture->refresh();
        $this->assertSame(LectureStatus::Failed, $lecture->status);
        $this->assertSame(ProcessLectureJob::PROVIDER_UNREACHABLE_REASON, $lecture->failure_reason);
        $this->assertSame('provider_unreachable', LectureFailure::code($lecture->failure_reason));
        $this->assertStringNotContainsString('secret', (string) $lecture->failure_reason);
        Queue::assertNotPushed(ProcessLectureJob::class);
    }

    public function test_transcription_does_not_fall_back_to_a_general_model_unless_opted_in(): void
    {
        config()->set('services.gemini.transcribe_model', 'gemini-x-transcribe');
        config()->set('services.gemini.transcribe_fallback_models', 'gemini-x-transcribe,gemini-general-flash');
        Http::fake(function (Request $r) {
            $url = $r->url();
            if (str_ends_with($url, '/upload/v1beta/files')) {
                return Http::response('', 200, ['X-Goog-Upload-URL' => 'https://gemini.invalid/upload/session1']);
            }
            if (str_ends_with($url, '/upload/session1')) {
                return Http::response(['file' => ['name' => 'files/abc', 'uri' => 'https://gemini.invalid/files/abc', 'mimeType' => 'audio/mpeg', 'state' => 'ACTIVE']]);
            }
            if (str_contains($url, '/v1beta/files/')) {
                return Http::response([]);
            }

            return str_contains($url, '/interactions')
                ? Http::response(['error' => ['message' => 'bad audio']], 400)
                : $this->ok('general transcript');
        });

        try {
            app(GeminiService::class)->transcribe($this->lecture());
            $this->fail('Expected a rejection with no fallback.');
        } catch (AiRequestFailedException $e) {
            $this->assertStringContainsString('HTTP 400', $e->getMessage());
        }
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'gemini-general-flash'));

        config()->set('services.gemini.transcribe_allow_general_fallback', true);
        $this->assertSame('general transcript', app(GeminiService::class)->transcribe($this->lecture()));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'gemini-general-flash:generateContent'));
    }

    public function test_model_check_command_lists_offline_and_refuses_live_without_a_key(): void
    {
        Http::fake();

        $this->artisan('gemini:check-models')->expectsOutputToContain('cfg-model')->assertSuccessful();

        config()->set('services.gemini.api_key', '');
        $this->artisan('gemini:check-models --live')->expectsOutputToContain('refusing to call')->assertFailed();

        Http::assertNothingSent();
    }

    public function test_model_check_command_live_reports_missing_ids_from_a_faked_models_list(): void
    {
        config()->set('services.gemini.summary_model', 'present-model');
        config()->set('services.gemini.summary_fallback_models', 'present-model,retired-model');
        config()->set('services.gemini.transcribe_model', 'x-transcribe');
        config()->set('services.gemini.transcribe_fallback_models', '');
        Http::fake(['*v1beta/models*' => Http::response(['models' => [['name' => 'models/present-model']]])]);

        $this->artisan('gemini:check-models --live')
            ->expectsOutputToContain('OK       [summary] present-model')
            ->expectsOutputToContain('MISSING  [summary] retired-model')
            ->expectsOutputToContain('UNLISTED [transcribe] x-transcribe')
            ->assertFailed();

        Http::assertSent(fn ($r) => $r->method() === 'GET' && $r->header('x-goog-api-key') === ['placeholder-key'] && ! str_contains($r->url(), 'placeholder-key'));
    }
}
