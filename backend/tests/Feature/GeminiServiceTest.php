<?php

namespace Tests\Feature;

use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use App\Models\AiRequest;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\User;
use App\Services\GeminiService;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

class GeminiServiceTest extends TestCase
{
    use RefreshDatabase;

    private const UPLOAD_SESSION = 'https://upload.googleapis.test/session/abc';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Sleep::fake();

        config()->set('services.gemini.api_key', 'test-key');
        config()->set('services.gemini.summary_model', 'gemini-test');
        config()->set('services.gemini.transcribe_model', 'gemini-test');
        // General-model transcription fallback is opt-in since Batch 11; these tests cover it.
        config()->set('services.gemini.transcribe_allow_general_fallback', true);
    }

    private function makeLecture(array $attributes = []): Lecture
    {
        $user = User::create([
            'name' => 'Test User',
            'email' => 'owner@example.com',
            'password' => 'password',
        ]);

        $course = Course::create(['user_id' => $user->id, 'name' => 'Anatomy']);

        Storage::disk('private')->put('audio/one.mp3', 'fake-audio-bytes');

        return Lecture::create(array_merge([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => 'Lecture 1',
            'lecture_no' => 1,
            'language' => 'en',
            'audio_path' => 'audio/one.mp3',
            'audio_mime' => 'audio/mpeg',
            'audio_size' => 16,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function fakeGemini(array $overrides = [], string $fileState = 'ACTIVE'): void
    {
        Http::fake(array_merge([
            '*/upload/v1beta/files' => Http::response('', 200, [
                'X-Goog-Upload-URL' => self::UPLOAD_SESSION,
            ]),
            self::UPLOAD_SESSION => Http::response([
                'file' => [
                    'name' => 'files/abc123',
                    'uri' => 'https://generativelanguage.googleapis.com/v1beta/files/abc123',
                    'mimeType' => 'audio/mpeg',
                    'state' => $fileState,
                ],
            ]),
            '*/v1beta/files/*' => Http::response(['state' => 'ACTIVE']),
            '*/v1beta/interactions' => $this->interactionResponse('Transcribed lecture text.'),
            '*:generateContent' => $this->textResponse('Transcribed lecture text.'),
        ], $overrides));
    }

    private function textResponse(string $text, int $totalTokens = 1200): PromiseInterface
    {
        return Http::response([
            'candidates' => [[
                'content' => ['parts' => [['text' => $text]]],
            ]],
            'usageMetadata' => ['totalTokenCount' => $totalTokens],
        ]);
    }

    private function interactionResponse(string $text, int $totalTokens = 1200): PromiseInterface
    {
        return Http::response([
            'output_text' => $text,
            'usageMetadata' => ['totalTokenCount' => $totalTokens],
        ]);
    }

    public function test_it_transcribes_audio_through_the_files_api(): void
    {
        $this->fakeGemini();
        $lecture = $this->makeLecture();

        $transcript = app(GeminiService::class)->transcribe($lecture);

        $this->assertSame('Transcribed lecture text.', $transcript);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://generativelanguage.googleapis.com/upload/v1beta/files'
            && $r->hasHeader('X-Goog-Upload-Protocol', 'resumable')
            && $r->hasHeader('X-Goog-Upload-Header-Content-Type', 'audio/mpeg')
            && $r->hasHeader('x-goog-api-key', 'test-key'));

        Http::assertSent(fn (Request $r) => $r->url() === self::UPLOAD_SESSION
            && $r->hasHeader('X-Goog-Upload-Command', 'upload, finalize'));
    }

    public function test_it_sends_the_uploaded_file_reference_to_the_model(): void
    {
        $this->fakeGemini();
        $lecture = $this->makeLecture();

        app(GeminiService::class)->transcribe($lecture);

        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), ':generateContent')) {
                return false;
            }

            $parts = $r->data()['contents'][0]['parts'];

            return $parts[1]['file_data']['file_uri'] === 'https://generativelanguage.googleapis.com/v1beta/files/abc123'
                && $parts[1]['file_data']['mime_type'] === 'audio/mpeg';
        });
    }

    public function test_it_uses_the_dedicated_gemini_transcribe_model(): void
    {
        config()->set('services.gemini.transcribe_model', 'gemini-3.5-transcribe');
        config()->set('services.gemini.transcribe_fallback_models', '');

        $this->fakeGemini(['*/v1beta/interactions' => $this->interactionResponse('Dedicated transcript.', 456)]);
        $lecture = $this->makeLecture(['language' => 'he']);

        $this->assertSame('Dedicated transcript.', app(GeminiService::class)->transcribe($lecture));

        Http::assertSent(function (Request $r) {
            if ($r->url() !== 'https://generativelanguage.googleapis.com/v1beta/interactions') {
                return false;
            }

            $payload = $r->data();

            return $payload['model'] === 'gemini-3.5-transcribe'
                && $payload['input'][0]['uri'] === 'https://generativelanguage.googleapis.com/v1beta/files/abc123'
                && $payload['input'][0]['mime_type'] === 'audio/mpeg'
                && $payload['generation_config']['transcription_config']['language_codes'] === ['he-IL'];
        });

        $this->assertDatabaseHas('ai_requests', [
            'model' => 'gemini-3.5-transcribe',
            'tokens_used' => 456,
        ]);
    }

    public function test_transcription_tries_another_gemini_model_when_the_first_is_busy(): void
    {
        config()->set('services.gemini.transcribe_model', 'gemini-3.5-transcribe');
        config()->set('services.gemini.transcribe_fallback_models', 'gemini-3.5-flash');

        $this->fakeGemini([
            '*/v1beta/interactions' => Http::response([
                'error' => [
                    'code' => 503,
                    'message' => 'This model is currently experiencing high demand.',
                    'status' => 'UNAVAILABLE',
                ],
            ], 503),
            '*:generateContent' => $this->textResponse('Fallback transcript.', 789),
        ]);
        $lecture = $this->makeLecture();

        $this->assertSame('Fallback transcript.', app(GeminiService::class)->transcribe($lecture));

        Http::assertSent(fn (Request $r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/interactions');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash:generateContent');

        $this->assertDatabaseHas('ai_requests', [
            'model' => 'gemini-3.5-flash',
            'tokens_used' => 789,
        ]);
    }

    public function test_transcription_falls_back_to_a_general_model_when_the_transcribe_endpoint_rejects_the_input(): void
    {
        config()->set('services.gemini.transcribe_model', 'gemini-3.5-transcribe');
        config()->set('services.gemini.transcribe_fallback_models', 'gemini-3.6-flash');

        // The exact response seen in production: a bare 400 with no detail.
        $this->fakeGemini([
            '*/v1beta/interactions' => Http::response([
                'error' => ['message' => 'Invalid input received.', 'code' => 'invalid_request'],
            ], 400),
            '*:generateContent' => $this->textResponse('Transcript from the general model.', 321),
        ]);
        $lecture = $this->makeLecture();

        $this->assertSame('Transcript from the general model.', app(GeminiService::class)->transcribe($lecture));

        Http::assertSent(fn (Request $r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/interactions');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.6-flash:generateContent');
    }

    public function test_a_rejected_input_still_fails_clearly_when_no_other_model_is_configured(): void
    {
        config()->set('services.gemini.transcribe_model', 'gemini-3.5-transcribe');
        config()->set('services.gemini.transcribe_fallback_models', '');

        $this->fakeGemini([
            '*/v1beta/interactions' => Http::response([
                'error' => ['message' => 'Invalid input received.', 'code' => 'invalid_request'],
            ], 400),
        ]);
        $lecture = $this->makeLecture();

        $this->expectException(AiRequestFailedException::class);
        $this->expectExceptionMessage('Invalid input received.');

        app(GeminiService::class)->transcribe($lecture);
    }

    public function test_transcription_tries_another_gemini_model_when_the_first_returns_empty_text(): void
    {
        config()->set('services.gemini.transcribe_model', 'gemini-3.5-transcribe');
        config()->set('services.gemini.transcribe_fallback_models', 'gemini-3.5-flash');

        $this->fakeGemini([
            '*/v1beta/interactions' => $this->interactionResponse(''),
            '*:generateContent' => $this->textResponse('Fallback transcript.', 789),
        ]);
        $lecture = $this->makeLecture();

        $this->assertSame('Fallback transcript.', app(GeminiService::class)->transcribe($lecture));

        Http::assertSent(fn (Request $r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/interactions');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash:generateContent');

        $this->assertDatabaseHas('ai_requests', [
            'model' => 'gemini-3.5-flash',
            'tokens_used' => 789,
        ]);
    }

    public function test_transcription_empty_text_fails_cleanly_after_all_gemini_models_are_tried(): void
    {
        config()->set('services.gemini.transcribe_model', 'gemini-3.5-transcribe');
        config()->set('services.gemini.transcribe_fallback_models', 'gemini-3.5-flash');

        $this->fakeGemini([
            '*/v1beta/interactions' => $this->interactionResponse(''),
            '*:generateContent' => $this->textResponse(''),
        ]);
        $lecture = $this->makeLecture();

        $this->expectException(AiRequestFailedException::class);
        $this->expectExceptionMessage('could not transcribe this audio after trying all configured transcription models');

        app(GeminiService::class)->transcribe($lecture);
    }

    public function test_it_names_the_language_when_the_lecture_is_not_auto(): void
    {
        $this->fakeGemini();
        $lecture = $this->makeLecture(['language' => 'he']);

        app(GeminiService::class)->transcribe($lecture);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), ':generateContent')
            && str_contains($r->data()['contents'][0]['parts'][0]['text'], 'Hebrew'));
    }

    public function test_it_does_not_name_a_language_when_set_to_auto(): void
    {
        $this->fakeGemini();
        $lecture = $this->makeLecture(['language' => 'auto']);

        app(GeminiService::class)->transcribe($lecture);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), ':generateContent')
            && str_contains($r->data()['contents'][0]['parts'][0]['text'], 'original spoken language'));
    }

    public function test_it_deletes_the_upload_after_transcribing(): void
    {
        $this->fakeGemini();
        $lecture = $this->makeLecture();

        app(GeminiService::class)->transcribe($lecture);

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE'
            && $r->url() === 'https://generativelanguage.googleapis.com/v1beta/files/abc123');
    }

    public function test_it_deletes_the_upload_when_generation_fails_permanently(): void
    {
        // Batch 11: a transient failure keeps the upload for the retry (see B11GeminiWiringTest);
        // a permanent one deletes it. (B7: 500 is now a retryable outage like 503, so every configured transcription model
        // (including the interactions one) is tried before the failure surfaces. Both endpoints
        // therefore have to fail for the exception to be thrown; it was a permanent 500 before.)
        $this->fakeGemini([
            '*:generateContent' => Http::response(['error' => ['message' => 'boom']], 403),
            '*/v1beta/interactions' => Http::response(['error' => ['message' => 'boom']], 403),
        ]);
        $lecture = $this->makeLecture();

        try {
            app(GeminiService::class)->transcribe($lecture);
            $this->fail('Expected transcription to throw.');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(AiRateLimitedException::class, $e);
            $this->assertStringContainsString('transcription failed', $e->getMessage());
        }

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE'
            && $r->url() === 'https://generativelanguage.googleapis.com/v1beta/files/abc123');
    }

    public function test_it_waits_for_the_upload_to_finish_processing(): void
    {
        $this->fakeGemini([
            '*/v1beta/files/*' => Http::sequence()
                ->push(['state' => 'PROCESSING'])
                ->push(['state' => 'ACTIVE']),
        ], fileState: 'PROCESSING');

        $lecture = $this->makeLecture();

        $this->assertSame('Transcribed lecture text.', app(GeminiService::class)->transcribe($lecture));

        Sleep::assertSleptTimes(2);
    }

    public function test_it_fails_when_the_upload_never_becomes_active(): void
    {
        $this->fakeGemini([
            '*/v1beta/files/*' => Http::response(['state' => 'FAILED']),
        ], fileState: 'PROCESSING');

        $lecture = $this->makeLecture();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('was not processed in time');

        app(GeminiService::class)->transcribe($lecture);
    }

    public function test_it_fails_when_the_upload_cannot_be_started(): void
    {
        $this->fakeGemini(['*/upload/v1beta/files' => Http::response(['error' => 'nope'], 403)]);
        $lecture = $this->makeLecture();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('audio upload could not be started');

        app(GeminiService::class)->transcribe($lecture);
    }

    public function test_transcription_503_from_gemini_is_retryable(): void
    {
        config()->set('services.gemini.transcribe_fallback_models', '');

        $this->fakeGemini([
            '*:generateContent' => Http::response([
                'error' => [
                    'code' => 503,
                    'message' => 'This model is currently experiencing high demand.',
                    'status' => 'UNAVAILABLE',
                ],
            ], 503),
        ]);
        $lecture = $this->makeLecture();

        $this->expectException(AiRateLimitedException::class);
        $this->expectExceptionMessage('high demand');

        app(GeminiService::class)->transcribe($lecture);
    }

    public function test_audio_upload_503_from_gemini_is_retryable(): void
    {
        $this->fakeGemini([
            '*/upload/v1beta/files' => Http::response([
                'error' => [
                    'code' => 503,
                    'message' => 'This model is currently experiencing high demand.',
                    'status' => 'UNAVAILABLE',
                ],
            ], 503),
        ]);
        $lecture = $this->makeLecture();

        $this->expectException(AiRateLimitedException::class);
        $this->expectExceptionMessage('high demand');

        app(GeminiService::class)->transcribe($lecture);
    }

    public function test_it_summarizes_a_transcript(): void
    {
        $this->fakeGemini(['*:generateContent' => $this->textResponse('# Notes', 3400)]);
        $lecture = $this->makeLecture();

        $result = app(GeminiService::class)->summarize($lecture, 'Some transcript');

        $this->assertSame('# Notes', $result['content']);
        $this->assertSame(3400, $result['tokens_used']);
        $this->assertSame('gemini-test', $result['model']);
    }

    public function test_summary_tries_another_gemini_model_when_the_first_is_busy(): void
    {
        config()->set('services.gemini.summary_model', 'gemini-2.5-pro');
        config()->set('services.gemini.summary_fallback_models', 'gemini-3.5-flash');

        Http::fake(function (Request $request) {
            if ($request->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-pro:generateContent') {
                return Http::response([
                    'error' => [
                        'code' => 503,
                        'message' => 'This model is currently experiencing high demand.',
                        'status' => 'UNAVAILABLE',
                    ],
                ], 503);
            }

            if ($request->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash:generateContent') {
                return $this->textResponse('# Fallback notes', 987);
            }

            return Http::response([]);
        });

        $lecture = $this->makeLecture();

        $result = app(GeminiService::class)->summarize($lecture, 'Some transcript');

        $this->assertSame('# Fallback notes', $result['content']);
        $this->assertSame(987, $result['tokens_used']);
        $this->assertSame('gemini-3.5-flash', $result['model']);
    }

    public function test_it_strips_a_markdown_code_fence_from_the_summary(): void
    {
        $this->fakeGemini([
            '*:generateContent' => $this->textResponse("```markdown\n# Notes\n\nBody text\n```"),
        ]);

        $result = app(GeminiService::class)->summarize($this->makeLecture(), 'Some transcript');

        $this->assertSame("# Notes\n\nBody text", $result['content']);
    }

    public function test_it_includes_course_context_when_enabled(): void
    {
        $this->fakeGemini();
        $lecture = $this->makeLecture(['use_course_context' => true]);

        app(GeminiService::class)->summarize($lecture, 'Some transcript');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), ':generateContent')
            && str_contains($r->data()['contents'][0]['parts'][0]['text'], 'Course: Anatomy'));
    }

    public function test_it_tells_gemini_to_write_the_summary_in_the_selected_language(): void
    {
        $this->fakeGemini();
        $lecture = $this->makeLecture(['language' => 'he']);

        app(GeminiService::class)->summarize($lecture, 'Some transcript');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), ':generateContent')
            && str_contains($r->data()['contents'][0]['parts'][0]['text'], 'Write the entire summary in Hebrew.'));
    }

    public function test_auto_language_tells_gemini_to_follow_the_transcript_language(): void
    {
        $this->fakeGemini();
        $lecture = $this->makeLecture(['language' => 'auto']);

        app(GeminiService::class)->summarize($lecture, 'Some transcript');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), ':generateContent')
            && str_contains($r->data()['contents'][0]['parts'][0]['text'], 'Write the summary in the same language as the transcript.'));
    }

    public function test_it_ignores_thinking_parts_in_the_response(): void
    {
        $this->fakeGemini([
            '*:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [
                        ['text' => 'internal reasoning', 'thought' => true],
                        ['text' => '# Real answer'],
                    ]],
                ]],
                'usageMetadata' => ['totalTokenCount' => 10],
            ]),
        ]);

        $result = app(GeminiService::class)->summarize($this->makeLecture(), 'Some transcript');

        $this->assertSame('# Real answer', $result['content']);
    }

    public function test_it_throws_when_the_prompt_is_blocked(): void
    {
        $this->fakeGemini([
            '*:generateContent' => Http::response(['promptFeedback' => ['blockReason' => 'SAFETY']]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('summarization was blocked (SAFETY)');

        app(GeminiService::class)->summarize($this->makeLecture(), 'Some transcript');
    }

    public function test_it_logs_an_ai_request_per_call(): void
    {
        $this->fakeGemini(['*:generateContent' => $this->textResponse('# Notes', 2500)]);
        $lecture = $this->makeLecture();

        app(GeminiService::class)->summarize($lecture, 'Some transcript');

        $logged = AiRequest::where('lecture_id', $lecture->id)->sole();

        $this->assertSame('gemini-test', $logged->model);
        $this->assertSame(2500, $logged->tokens_used);
        $this->assertGreaterThanOrEqual(0, $logged->duration_ms);
    }

    public function test_it_generates_flashcards_using_a_response_schema(): void
    {
        $cards = [
            ['front' => 'What is the mitochondria?', 'back' => 'The powerhouse of the cell.'],
            ['front' => 'Define osmosis', 'back' => 'Movement of solvent across a membrane.'],
        ];

        $this->fakeGemini(['*:generateContent' => $this->textResponse(json_encode($cards))]);

        $result = app(GeminiService::class)->generateFlashcards($this->makeLecture(), 'Some transcript');

        $this->assertSame($cards, $result);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), ':generateContent')
            && $r->data()['generationConfig']['responseMimeType'] === 'application/json'
            && $r->data()['generationConfig']['responseSchema']['type'] === 'ARRAY');
    }

    public function test_it_drops_malformed_flashcards(): void
    {
        $this->fakeGemini([
            '*:generateContent' => $this->textResponse(json_encode([
                ['front' => 'Good', 'back' => 'Card'],
                ['front' => 'Missing back'],
                ['back' => 'Missing front'],
                'not an array',
            ])),
        ]);

        $result = app(GeminiService::class)->generateFlashcards($this->makeLecture(), 'Some transcript');

        $this->assertSame([['front' => 'Good', 'back' => 'Card']], $result);
    }

    public function test_it_returns_no_flashcards_instead_of_failing_the_lecture(): void
    {
        $this->fakeGemini(['*:generateContent' => Http::response(['error' => 'boom'], 500)]);

        $this->assertSame([], app(GeminiService::class)->generateFlashcards($this->makeLecture(), 'Some transcript'));
    }

    public function test_it_returns_no_flashcards_when_the_response_is_not_json(): void
    {
        $this->fakeGemini(['*:generateContent' => $this->textResponse('Sorry, I cannot help with that.')]);

        $this->assertSame([], app(GeminiService::class)->generateFlashcards($this->makeLecture(), 'Some transcript'));
    }

    public function test_it_returns_no_flashcards_when_the_connection_fails(): void
    {
        $this->fakeGemini([
            '*:generateContent' => fn () => throw new ConnectionException('Connection timed out'),
        ]);

        $this->assertSame([], app(GeminiService::class)->generateFlashcards($this->makeLecture(), 'Some transcript'));
    }
}
