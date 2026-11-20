<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\User;
use App\Services\GeminiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GeminiTranscriptionMimeTest extends TestCase
{
    use RefreshDatabase;

    private function makeLecture(string $mime): Lecture
    {
        $user = User::create([
            'name' => 'Student',
            'email' => uniqid('s-', true) . '@example.com',
            'password' => 'password',
        ]);
        $course = Course::create(['user_id' => $user->id, 'name' => 'Biology']);

        Storage::disk('private')->put('lectures/one.webm', 'fake-audio-bytes');

        return Lecture::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => 'Lecture 1',
            'lecture_no' => 1,
            'language' => 'en',
            'audio_path' => 'lectures/one.webm',
            'audio_mime' => $mime,
            'audio_size' => 16,
            'status' => LectureStatus::Queued,
        ]);
    }

    /**
     * finfo reports a browser recording as video/webm, and declaring that makes Gemini
     * bill the upload as VIDEO (~290 tokens/second) instead of audio (~32).
     *
     * @return string[] the MIME types announced to the Files API
     */
    private function announcedMimeTypes(string $storedMime): array
    {
        config()->set('services.gemini.api_key', 'test-key');
        // These cases exercise the general-model path, which is opt-in since Batch 11.
        config()->set('services.gemini.transcribe_allow_general_fallback', true);
        Storage::fake('private');

        $lecture = $this->makeLecture($storedMime);
        $seen = [];

        Http::fake(function (Request $request) use (&$seen) {
            $url = $request->url();

            if (str_contains($url, '/upload/v1beta/files')) {
                if ($type = $request->header('X-Goog-Upload-Header-Content-Type')) {
                    $seen[] = $type[0];
                }

                return Http::response(
                    ['file' => ['name' => 'files/abc', 'uri' => 'https://files/abc', 'state' => 'ACTIVE']],
                    200,
                    ['X-Goog-Upload-URL' => 'https://upload.test/session'],
                );
            }

            if (str_contains($url, 'upload.test/session')) {
                return Http::response([
                    'file' => ['name' => 'files/abc', 'uri' => 'https://files/abc', 'state' => 'ACTIVE'],
                ]);
            }

            if (str_contains($url, ':generateContent')) {
                $body = $request->data();
                foreach ($body['contents'][0]['parts'] ?? [] as $part) {
                    if (isset($part['file_data']['mime_type'])) {
                        $seen[] = $part['file_data']['mime_type'];
                    }
                }

                return Http::response([
                    'candidates' => [['content' => ['parts' => [['text' => 'the transcript']]]]],
                    'usageMetadata' => ['totalTokenCount' => 10],
                ]);
            }

            return Http::response(['file' => ['name' => 'files/abc', 'uri' => 'https://files/abc', 'state' => 'ACTIVE']]);
        });

        app(GeminiService::class)->transcribe($lecture);

        return $seen;
    }

    public function test_a_webm_recording_is_announced_to_gemini_as_audio(): void
    {
        $announced = $this->announcedMimeTypes('video/webm');

        $this->assertNotEmpty($announced);
        $this->assertNotContains('video/webm', $announced);
        foreach ($announced as $mime) {
            $this->assertSame('audio/webm', $mime);
        }
    }

    public function test_an_mp4_recording_is_announced_to_gemini_as_audio(): void
    {
        $announced = $this->announcedMimeTypes('video/mp4');

        $this->assertNotEmpty($announced);
        $this->assertNotContains('video/mp4', $announced);
        foreach ($announced as $mime) {
            $this->assertSame('audio/mp4', $mime);
        }
    }

    public function test_an_already_audio_mime_is_left_alone(): void
    {
        foreach ($this->announcedMimeTypes('audio/mpeg') as $mime) {
            $this->assertSame('audio/mpeg', $mime);
        }
    }
}
