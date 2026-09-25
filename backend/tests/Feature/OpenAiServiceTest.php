<?php

namespace Tests\Feature;

use App\Exceptions\AiRequestFailedException;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\User;
use App\Services\OpenAiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OpenAiServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        config()->set('services.openai.api_key', 'test-openai-key');
        config()->set('services.openai.transcribe_model', 'gpt-transcribe');
        config()->set('services.openai.transcribe_max_file_size', 25 * 1024 * 1024);
    }

    public function test_it_transcribes_audio_with_openai(): void
    {
        $capturedRequest = null;
        $capturedData = null;

        Http::fake(function (Request $request) use (&$capturedRequest, &$capturedData) {
            $capturedRequest = $request;
            $capturedData = $request->data();

            return Http::response([
                'text' => 'OpenAI transcript text.',
                'usage' => ['total_tokens' => 123],
            ]);
        });

        $lecture = $this->makeLecture();

        $this->assertSame('OpenAI transcript text.', app(OpenAiService::class)->transcribe($lecture));

        $this->assertNotNull($capturedRequest);
        $this->assertSame('https://api.openai.com/v1/audio/transcriptions', $capturedRequest->url());
        $this->assertTrue($capturedRequest->hasHeader('Authorization', 'Bearer test-openai-key'));
        $this->assertSame('gpt-transcribe', $this->multipartValue($capturedData, 'model'));
        $this->assertSame('json', $this->multipartValue($capturedData, 'response_format'));
        $this->assertSame('en', $this->multipartValue($capturedData, 'language'));

        $this->assertDatabaseHas('ai_requests', [
            'model' => 'gpt-transcribe',
            'tokens_used' => 123,
        ]);
    }

    public function test_it_rejects_files_over_openai_transcription_limit(): void
    {
        $lecture = $this->makeLecture(['audio_size' => (25 * 1024 * 1024) + 1]);

        $this->expectException(AiRequestFailedException::class);
        $this->expectExceptionMessage('OpenAI transcription accepts files up to 25 MB');

        app(OpenAiService::class)->transcribe($lecture);

        Http::assertNothingSent();
    }

    public function test_it_tells_openai_to_write_the_summary_in_the_selected_language(): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => ['content' => '# Notes'],
                ]],
                'usage' => ['total_tokens' => 123],
            ]),
        ]);

        app(OpenAiService::class)->summarize(
            $this->makeLecture(['language' => 'he']),
            'Some transcript',
        );

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.openai.com/v1/chat/completions'
            && str_contains($r->data()['messages'][1]['content'], 'Write the entire summary in Hebrew.'));
    }

    public function test_auto_language_tells_openai_to_follow_the_transcript_language(): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => ['content' => '# Notes'],
                ]],
                'usage' => ['total_tokens' => 123],
            ]),
        ]);

        app(OpenAiService::class)->summarize(
            $this->makeLecture(['language' => 'auto']),
            'Some transcript',
        );

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.openai.com/v1/chat/completions'
            && str_contains($r->data()['messages'][1]['content'], 'Write the summary in the same language as the transcript.'));
    }

    private function makeLecture(array $attributes = []): Lecture
    {
        $user = User::create([
            'name' => 'Test User',
            'email' => uniqid('student-', true).'@example.com',
            'password' => 'password',
        ]);
        $course = Course::create(['user_id' => $user->id, 'name' => 'Biology']);

        Storage::disk('private')->put('audio/one.m4a', 'fake-audio-bytes');

        return Lecture::create(array_merge([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => 'Lecture 1',
            'lecture_no' => 1,
            'language' => 'en',
            'audio_path' => 'audio/one.m4a',
            'audio_mime' => 'audio/mp4',
            'audio_size' => 16,
        ], $attributes));
    }

    /**
     * @param  array<int, array<string, mixed>>  $parts
     */
    private function multipartValue(array $parts, string $name): ?string
    {
        foreach ($parts as $part) {
            if (($part['name'] ?? null) === $name) {
                return $part['contents'] ?? null;
            }
        }

        return null;
    }
}
