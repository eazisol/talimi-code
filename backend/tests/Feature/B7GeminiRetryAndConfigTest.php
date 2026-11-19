<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Exceptions\AiNotConfiguredException;
use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use App\Jobs\ProcessLectureJob;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use App\Services\AiService;
use App\Services\GeminiService;
use App\Services\NotificationService;
use App\Services\OpenAiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * B7 items 1 and 2: transient Gemini 5xx are retryable like 503, and a missing
 * GEMINI_API_KEY fails before any HTTP call with a friendly, mappable error.
 *
 * Everything runs against Http::fake; nothing here proves a real provider works.
 */
class B7GeminiRetryAndConfigTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        config()->set('services.gemini.api_key', 'test-key');
        config()->set('services.gemini.summary_model', 'gemini-a');
        config()->set('services.gemini.summary_fallback_models', 'gemini-a');
        config()->set('services.summary_model', 'gemini');
    }

    private function user(string $role = 'student'): User
    {
        return User::create([
            'name' => 'U', 'email' => uniqid('u').'@example.com', 'password' => 'password', 'role' => $role,
        ]);
    }

    private function lecture(?User $user = null, array $attributes = []): Lecture
    {
        $user ??= $this->user();
        $course = Course::create(['user_id' => $user->id, 'name' => 'Course']);
        Storage::disk('private')->put('audio/one.mp3', 'fake-audio');

        return Lecture::create(array_merge([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'L', 'lecture_no' => 1, 'language' => 'en',
            'audio_path' => 'audio/one.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 10,
        ], $attributes));
    }

    private function summary(User $user): Summary
    {
        return Summary::create([
            'lecture_id' => $this->lecture($user)->id,
            'title' => 'S',
            'content_markdown' => 'Cells are the unit of life.',
            'content_html' => '<p>Cells are the unit of life.</p>',
            'transcript' => 'Cells.',
            'language' => 'en',
            'tokens_used' => 1,
            'model' => 'gemini-a',
        ]);
    }

    // ---- item 1: retryable status mapping -----------------------------------------------

    /** @return array<string, array{int}> */
    public static function retryableStatuses(): array
    {
        return ['429' => [429], '500' => [500], '502' => [502], '503' => [503], '504' => [504]];
    }

    #[DataProvider('retryableStatuses')]
    public function test_transient_statuses_take_the_retryable_path(int $status): void
    {
        Http::fake(['*:generateContent' => Http::response(['error' => ['message' => 'try later']], $status)]);

        try {
            app(GeminiService::class)->summarize($this->lecture(), 'transcript');
            $this->fail('Expected the summary to fail.');
        } catch (AiRateLimitedException $e) {
            $this->assertStringContainsString("HTTP {$status}", $e->getMessage());
        }
    }

    /** @return array<string, array{int}> */
    public static function permanentStatuses(): array
    {
        return ['400' => [400], '401' => [401], '403' => [403], '404 plain' => [404], '422' => [422]];
    }

    #[DataProvider('permanentStatuses')]
    public function test_other_statuses_stay_permanent(int $status): void
    {
        Http::fake(['*:generateContent' => Http::response(['error' => ['message' => 'nope']], $status)]);

        try {
            app(GeminiService::class)->summarize($this->lecture(), 'transcript');
            $this->fail('Expected the summary to fail.');
        } catch (AiRequestFailedException $e) {
            $this->assertNotInstanceOf(AiRateLimitedException::class, $e);
        }
    }

    public function test_a_transient_500_falls_back_to_the_next_configured_model(): void
    {
        config()->set('services.gemini.summary_fallback_models', 'gemini-a,gemini-b');
        Http::fake([
            '*models/gemini-a:generateContent' => Http::response(['error' => ['message' => 'internal']], 500),
            '*models/gemini-b:generateContent' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => '# Summary']]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['totalTokenCount' => 3],
            ]),
        ]);

        $result = app(GeminiService::class)->summarize($this->lecture(), 'transcript');

        $this->assertSame('# Summary', $result['content']);
        $this->assertSame('gemini-b', $result['model']);
    }

    public function test_the_lecture_job_treats_a_transient_500_as_a_retryable_outage_not_a_permanent_failure(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'internal']], 500)]);
        $lecture = $this->lecture(null, ['status' => LectureStatus::Queued]);
        $job = new ProcessLectureJob($lecture);

        try {
            $job->handle(app(AiService::class), app(NotificationService::class));
            $this->fail('Expected the retryable exception to propagate to the queue.');
        } catch (AiRateLimitedException) {
            // Rethrown so the queue retries it.
        }

        $lecture->refresh();
        $this->assertSame(LectureStatus::Queued, $lecture->status);
        $this->assertSame(Lecture::RETRYING_AFTER_PROVIDER_OUTAGE, $lecture->failure_reason);
    }

    // ---- item 2: missing key ------------------------------------------------------------

    public function test_a_missing_gemini_key_fails_before_any_http_call(): void
    {
        config()->set('services.gemini.api_key', '');
        Http::fake();
        $user = $this->user();
        $lecture = $this->lecture($user);
        $gemini = app(GeminiService::class);

        $calls = [
            fn () => $gemini->transcribe($lecture),
            fn () => $gemini->summarize($lecture, 't'),
            fn () => $gemini->generateFlashcards($lecture, 't'),
            fn () => $gemini->generateQuizQuestions('material'),
            fn () => $gemini->generateGlossary('material'),
            fn () => $gemini->answerQuestion('material', 'why?'),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('Expected AiNotConfiguredException.');
            } catch (AiNotConfiguredException $e) {
                $this->assertSame('AI provider not configured. Please contact support.', $e->getMessage());
                $this->assertStringNotContainsStringIgnoringCase('GEMINI_API_KEY', $e->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_a_whitespace_only_key_counts_as_missing(): void
    {
        config()->set('services.gemini.api_key', '   ');
        Http::fake();

        $this->expectException(AiNotConfiguredException::class);

        try {
            app(GeminiService::class)->summarize($this->lecture(), 't');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_a_configured_key_still_reaches_the_provider(): void
    {
        Http::fake(['*:generateContent' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'Hello']]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['totalTokenCount' => 3],
        ])]);

        $this->assertSame('Hello', app(GeminiService::class)->answerQuestion('material', 'hi?'));
        Http::assertSentCount(1);
    }

    public function test_the_missing_key_exception_is_not_a_retryable_outage(): void
    {
        $this->assertTrue(is_subclass_of(AiNotConfiguredException::class, AiRequestFailedException::class));
        $this->assertFalse(is_subclass_of(AiNotConfiguredException::class, AiRateLimitedException::class));
    }

    public function test_a_missing_openai_key_uses_the_same_error(): void
    {
        config()->set('services.openai.api_key', '');
        Http::fake();

        try {
            app(OpenAiService::class)->answerQuestion('material', 'why?');
            $this->fail('Expected AiNotConfiguredException.');
        } catch (AiNotConfiguredException $e) {
            $this->assertSame(AiNotConfiguredException::USER_MESSAGE, $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_the_lecture_pipeline_fails_fast_with_a_friendly_message(): void
    {
        config()->set('services.gemini.api_key', '');
        Http::fake();
        $lecture = $this->lecture(null, ['status' => LectureStatus::Queued]);

        (new ProcessLectureJob($lecture))->handle(app(AiService::class), app(NotificationService::class));

        $lecture->refresh();
        $this->assertSame(LectureStatus::Failed, $lecture->status);
        $this->assertSame('AI provider not configured. Please contact support.', $lecture->failure_reason);
        Http::assertNothingSent();
    }

    /** @return array<string, array{string, string, array<string, mixed>}> */
    public static function aiEndpoints(): array
    {
        return [
            'ask' => ['POST', '/api/v1/ask', ['question' => 'Why?', 'selection' => 'Cells are the unit of life.']],
            'assistant' => ['POST', '/api/v1/assistant/chat', ['message' => 'How do I upload a lecture?']],
            'quiz' => ['POST', '/api/v1/quizzes', []],
            'glossary' => ['POST', '/api/v1/glossary/generate', []],
        ];
    }

    #[DataProvider('aiEndpoints')]
    public function test_controllers_map_a_missing_key_to_503_ai_not_configured(string $method, string $uri, array $payload): void
    {
        config()->set('services.gemini.api_key', '');
        Http::fake();
        $user = $this->user();
        $summary = $this->summary($user);

        if (in_array($uri, ['/api/v1/quizzes', '/api/v1/glossary/generate', '/api/v1/ask'], true)) {
            $payload['summary_id'] = $summary->id;
        }

        $this->actingAs($user)
            ->json($method, $uri, $payload)
            ->assertStatus(503)
            ->assertJsonPath('code', 'AI_NOT_CONFIGURED')
            ->assertJsonPath('message', AiNotConfiguredException::USER_MESSAGE);

        Http::assertNothingSent();
        $this->assertDatabaseCount('quizzes', 0);
    }
}
