<?php

namespace Tests\Feature;

use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\User;
use App\Services\GeminiService;
use App\Services\OpenAiService;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Mocked-provider checks for response parsing, failure mapping and configurable base URLs.
 * Nothing here talks to a real provider (Http::fake + preventStrayRequests).
 */
class AiProviderResilienceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.gemini.api_key', 'k');
        config()->set('services.gemini.summary_model', 'gemini-a');
        config()->set('services.gemini.summary_fallback_models', 'gemini-a');
        config()->set('services.openai.api_key', 'k');
    }

    private function lecture(): Lecture
    {
        $user = User::create(['name' => 'U', 'email' => uniqid('u').'@example.com', 'password' => 'password']);
        $course = Course::create(['user_id' => $user->id, 'name' => 'Course']);

        return Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'L', 'lecture_no' => 1, 'language' => 'ar',
            'audio_path' => 'a.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 1,
        ]);
    }

    private function gemini(array $parts, array $extra = []): PromiseInterface
    {
        return Http::response(['candidates' => [array_merge(['content' => ['parts' => $parts], 'finishReason' => 'STOP'], $extra)], 'usageMetadata' => ['totalTokenCount' => 10]]);
    }

    private function openai(?string $content, array $choice = []): PromiseInterface
    {
        return Http::response(['choices' => [array_merge(['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop'], $choice)], 'usage' => ['total_tokens' => 5]]);
    }

    // ---- base URLs ------------------------------------------------------------------

    public function test_gemini_base_url_is_configurable_and_defaults_to_google(): void
    {
        // The local .env may point at a stub; drop the key so the built-in default is what is tested.
        config()->set('services.gemini', array_diff_key(config('services.gemini'), ['base_url' => 1]));
        Http::fake(['*' => $this->gemini([['text' => 'summary']])]);
        app(GeminiService::class)->summarize($this->lecture(), 't');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-a:generateContent');

        config()->set('services.gemini.base_url', 'http://127.0.0.1:9999/');
        Http::fake(['*' => $this->gemini([['text' => 'x']])]);
        app(GeminiService::class)->summarize($this->lecture(), 't');
        Http::assertSent(fn (Request $r) => $r->url() === 'http://127.0.0.1:9999/v1beta/models/gemini-a:generateContent');
    }

    public function test_openai_base_url_is_configurable_and_defaults_to_openai(): void
    {
        config()->set('services.openai', array_diff_key(config('services.openai'), ['base_url' => 1]));
        Http::fake(['*' => $this->openai('summary')]);
        app(OpenAiService::class)->summarize($this->lecture(), 't');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.openai.com/v1/chat/completions');

        config()->set('services.openai.base_url', 'http://127.0.0.1:9998/v1');
        Http::fake(['*' => $this->openai('summary')]);
        app(OpenAiService::class)->summarize($this->lecture(), 't');
        Http::assertSent(fn (Request $r) => $r->url() === 'http://127.0.0.1:9998/v1/chat/completions');
    }

    // ---- empty / blocked / malformed output -------------------------------------------

    public function test_gemini_empty_summary_fails_instead_of_saving_a_blank_page(): void
    {
        Http::fake(['*' => $this->gemini([['text' => '   ']])]);

        $this->expectException(AiRequestFailedException::class);
        $this->expectExceptionMessage('empty summary');
        app(GeminiService::class)->summarize($this->lecture(), 't');
    }

    public function test_gemini_response_with_no_candidates_fails_cleanly(): void
    {
        Http::fake(['*' => Http::response(['usageMetadata' => ['totalTokenCount' => 0]])]);

        $this->expectException(AiRequestFailedException::class);
        app(GeminiService::class)->summarize($this->lecture(), 't');
    }

    public function test_gemini_safety_finish_reason_is_reported_as_a_block(): void
    {
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'SAFETY']]])]);

        $this->expectException(AiRequestFailedException::class);
        $this->expectExceptionMessage('blocked (SAFETY)');
        app(GeminiService::class)->summarize($this->lecture(), 't');
    }

    public function test_gemini_truncated_summary_is_kept(): void
    {
        Http::fake(['*' => $this->gemini([['text' => "# Title\n\ncut off te"]], ['finishReason' => 'MAX_TOKENS'])]);

        $out = app(GeminiService::class)->summarize($this->lecture(), 't');

        $this->assertSame("# Title\n\ncut off te", $out['content']);
    }

    public function test_gemini_truncated_quiz_json_fails_with_a_provider_error_not_a_crash(): void
    {
        Http::fake(['*' => $this->gemini([['text' => '[{"question":"Q","options":["a","b']], ['finishReason' => 'MAX_TOKENS'])]);

        $this->expectException(AiRequestFailedException::class);
        app(GeminiService::class)->generateQuizQuestions('material');
    }

    public function test_gemini_error_message_does_not_leak_the_raw_provider_body(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 500, 'message' => 'Internal error encountered.', 'details' => [['projectNumber' => '123456789']]]], 500)]);

        try {
            app(GeminiService::class)->summarize($this->lecture(), 't');
            $this->fail('expected exception');
        } catch (AiRequestFailedException $e) {
            $this->assertStringContainsString('HTTP 500', $e->getMessage());
            $this->assertStringContainsString('Internal error encountered.', $e->getMessage());
            $this->assertStringNotContainsString('123456789', $e->getMessage());
        }
    }

    public function test_gemini_429_is_rate_limited_and_falls_back_to_the_next_model(): void
    {
        config()->set('services.gemini.summary_fallback_models', 'gemini-a,gemini-b');
        Http::fake([
            '*gemini-a:generateContent' => Http::response(['error' => ['message' => 'quota']], 429),
            '*gemini-b:generateContent' => $this->gemini([['text' => 'from b']]),
        ]);

        $out = app(GeminiService::class)->summarize($this->lecture(), 't');

        $this->assertSame('from b', $out['content']);
        $this->assertSame('gemini-b', $out['model']);
    }

    public function test_gemini_429_on_every_model_surfaces_as_rate_limited(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'quota']], 429)]);

        $this->expectException(AiRateLimitedException::class);
        app(GeminiService::class)->summarize($this->lecture(), 't');
    }

    public function test_gemini_timeout_surfaces_as_a_connection_exception(): void
    {
        config()->set('services.gemini.generate_timeout', 7);
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));

        $this->expectException(ConnectionException::class);
        app(GeminiService::class)->answerQuestion('c', 'q');
    }

    public function test_gemini_quiz_is_capped_to_the_requested_count_and_accepts_string_indexes(): void
    {
        $q = fn (int $i) => ['question' => "Q{$i}", 'options' => ['a', 'b', 'c', 'd'], 'correct_index' => (string) ($i % 4), 'explanation' => 'e'];
        Http::fake(['*' => $this->gemini([['text' => json_encode([$q(1), $q(2), $q(3), $q(4)])]])]);

        $out = app(GeminiService::class)->generateQuizQuestions('material', 3);

        $this->assertCount(3, $out);
        $this->assertSame(1, $out[0]['correct_index']);
    }

    public function test_openai_empty_summary_fails(): void
    {
        Http::fake(['*' => $this->openai('')]);

        $this->expectException(AiRequestFailedException::class);
        $this->expectExceptionMessage('empty summary');
        app(OpenAiService::class)->summarize($this->lecture(), 't');
    }

    public function test_openai_503_is_retryable_like_429(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'The engine is currently overloaded']], 503)]);

        $this->expectException(AiRateLimitedException::class);
        app(OpenAiService::class)->answerQuestion('c', 'q');
    }

    public function test_openai_refusal_is_a_failure(): void
    {
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => null, 'refusal' => 'I cannot help with that.'], 'finish_reason' => 'stop']]])]);

        $this->expectException(AiRequestFailedException::class);
        $this->expectExceptionMessage('refused');
        app(OpenAiService::class)->answerQuestion('c', 'q');
    }

    public function test_openai_malformed_json_for_glossary_fails_cleanly(): void
    {
        Http::fake(['*' => $this->openai('{"terms": [{"term": "x"')]);

        $this->expectException(AiRequestFailedException::class);
        app(OpenAiService::class)->generateGlossary('material');
    }

    public function test_openai_error_status_is_in_the_message(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Incorrect API key provided', 'type' => 'invalid_request_error']], 401)]);

        try {
            app(OpenAiService::class)->answerQuestion('c', 'q');
            $this->fail('expected exception');
        } catch (AiRequestFailedException $e) {
            $this->assertStringContainsString('HTTP 401', $e->getMessage());
        }
    }
}
