<?php

namespace Tests\Feature;

use App\Exceptions\AiProviderUnavailableException;
use App\Exceptions\AiRateLimitedException;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Batch 12: Ask AI, quiz, glossary and the assistant answer three DISTINCT outcomes.
 * Http::fake only; no real provider call or key.
 */
class B12AiErrorMappingTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'SECRET-PROVIDER-TEXT-gemini.invalid-projects/123';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.summary_model', 'gemini');
        config()->set('services.gemini.api_key', 'placeholder-key');
        config()->set('services.gemini.base_url', 'https://gemini.invalid');
        config()->set('services.gemini.summary_model', 'cfg-model');
        config()->set('services.gemini.summary_fallback_models', 'cfg-model');
    }

    /** @return array{0: User, 1: Summary} */
    private function setUpSummary(): array
    {
        $user = User::create(['name' => 'U', 'email' => uniqid('u').'@example.com', 'password' => 'password']);
        $course = Course::create(['user_id' => $user->id, 'name' => 'Anatomy']);
        $lecture = Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'L', 'lecture_no' => 1, 'language' => 'en',
            'audio_path' => 'audio/one.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 10,
        ]);
        $summary = Summary::create([
            'lecture_id' => $lecture->id, 'title' => 'Cells', 'content_markdown' => "# Notes\nMitochondria make ATP.",
            'language' => 'en', 'model' => 'gemini',
        ]);

        return [$user, $summary];
    }

    /** @return array<string, array{0: string, 1: string}> label => [method path..., kind] */
    public static function endpoints(): array
    {
        return [
            'ask' => ['/api/v1/ask', 'The assistant'],
            'assistant' => ['/api/v1/assistant/chat', 'The assistant'],
            'quiz' => ['/api/v1/quizzes', 'Questions'],
            'glossary' => ['/api/v1/glossary/generate', 'The glossary'],
        ];
    }

    /** @return array<string, string> */
    private function payload(string $url, Summary $summary): array
    {
        return match ($url) {
            '/api/v1/ask' => ['summary_id' => $summary->id, 'question' => 'Explain'],
            '/api/v1/assistant/chat' => ['message' => 'Hello'],
            default => ['summary_id' => $summary->id],
        };
    }

    private function hit(string $url, mixed $fake): \Illuminate\Testing\TestResponse
    {
        [$user, $summary] = $this->setUpSummary();
        Http::fake(['*' => $fake]);

        return $this->actingAs($user)->postJson($url, $this->payload($url, $summary));
    }

    private function assertSafe(\Illuminate\Testing\TestResponse $response): void
    {
        $body = $response->getContent();
        $this->assertStringNotContainsString('SECRET', $body);
        $this->assertStringNotContainsString('gemini', strtolower($body));
        $this->assertStringNotContainsString('invalid', strtolower($body));
        $this->assertStringNotContainsString('RESOURCE_EXHAUSTED', $body);
    }

    #[DataProvider('endpoints')]
    public function test_daily_quota_is_429_ai_quota_exhausted(string $url, string $prefix): void
    {
        $response = $this->hit($url, Http::response(['error' => [
            'code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'message' => self::SECRET,
            'details' => [['violations' => [['quotaId' => 'GenerateRequestsPerDayPerProjectPerModel']]]],
        ]], 429));

        $response->assertStatus(429)
            ->assertJsonPath('code', 'AI_QUOTA_EXHAUSTED')
            ->assertJsonPath('message', 'AI daily quota reached. Please try again later.');
        $this->assertStringNotContainsString('seconds', $response->json('message'));
        $this->assertSafe($response);
    }

    #[DataProvider('endpoints')]
    public function test_per_minute_429_is_429_ai_rate_limited(string $url, string $prefix): void
    {
        $response = $this->hit($url, Http::response(['error' => [
            'code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'message' => self::SECRET,
            'details' => [['violations' => [['quotaId' => 'GenerateRequestsPerMinutePerProjectPerModel']]]],
        ]], 429));

        $response->assertStatus(429)->assertJsonPath('code', 'AI_RATE_LIMITED');
        $this->assertStringContainsString('busy right now', $response->json('message'));
        $this->assertSafe($response);
    }

    #[DataProvider('endpoints')]
    public function test_provider_5xx_is_502_generation_failed_not_rate_limited(string $url, string $prefix): void
    {
        foreach ([500, 502, 503, 504] as $status) {
            $response = $this->hit($url, Http::response(['error' => ['message' => self::SECRET]], $status));

            $response->assertStatus(502)->assertJsonPath('code', 'AI_GENERATION_FAILED');
            $this->assertStringStartsWith($prefix, $response->json('message'));
            $this->assertStringNotContainsString('busy', $response->json('message'));
            $this->assertSafe($response);
        }
    }

    #[DataProvider('endpoints')]
    public function test_network_failure_is_502_generation_failed(string $url, string $prefix): void
    {
        $response = $this->hit($url, fn () => throw new ConnectionException('cURL error 28: '.self::SECRET));

        $response->assertStatus(502)->assertJsonPath('code', 'AI_GENERATION_FAILED');
        $this->assertStringStartsWith($prefix, $response->json('message'));
        $this->assertSafe($response);
    }

    public function test_ask_message_for_unavailable_is_the_agreed_text(): void
    {
        $this->hit('/api/v1/ask', Http::response(['error' => ['message' => 'x']], 500))
            ->assertStatus(502)
            ->assertJsonPath('message', 'The assistant could not answer. Please try again.');
    }

    public function test_unavailable_stays_retryable_for_the_lecture_pipeline(): void
    {
        $this->assertTrue(is_subclass_of(AiProviderUnavailableException::class, AiRateLimitedException::class));
    }
}
