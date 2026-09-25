<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Jobs\ProcessLectureJob;
use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ChunkedLectureUploadTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Chunk Student',
            'email' => 'chunks@example.com',
            'password' => 'password',
        ]);
    }

    private function makeCourse(User $user): Course
    {
        return Course::create(['user_id' => $user->id, 'name' => 'Physiology']);
    }

    /** A minimal WAV so finfo reports audio/wav and the audio validator is satisfied. */
    private function wavBytes(int $payloadSize): string
    {
        $data = str_repeat("\x00\x01", (int) ceil($payloadSize / 2));
        $data = substr($data, 0, $payloadSize);

        return 'RIFF'
            . pack('V', 36 + strlen($data))
            . 'WAVEfmt '
            . pack('V', 16)
            . pack('v', 1)      // PCM
            . pack('v', 1)      // mono
            . pack('V', 8000)   // sample rate
            . pack('V', 16000)  // byte rate
            . pack('v', 2)
            . pack('v', 16)
            . 'data'
            . pack('V', strlen($data))
            . $data;
    }

    public function test_a_large_lecture_uploads_in_parts_and_is_queued(): void
    {
        Queue::fake();
        Storage::fake('private');
        config()->set('services.lectures.upload_chunk_size', 1024);

        $user = $this->makeUser();
        $course = $this->makeCourse($user);
        $audio = $this->wavBytes(5000);

        $session = $this->actingAs($user)
            ->postJson('/api/v1/lectures/uploads', [
                'file_name' => 'lecture-1.wav',
                'size' => strlen($audio),
                'mime' => 'audio/wav',
            ])
            ->assertCreated()
            ->json();

        $this->assertSame(1024, $session['chunk_size']);
        $this->assertSame((int) ceil(strlen($audio) / 1024), $session['total_chunks']);

        for ($index = 0; $index < $session['total_chunks']; $index++) {
            $part = substr($audio, $index * 1024, 1024);

            $this->actingAs($user)
                ->post("/api/v1/lectures/uploads/{$session['upload_id']}/chunks", [
                    'index' => $index,
                    'chunk' => UploadedFile::fake()->createWithContent("part{$index}", $part),
                ])
                ->assertOk()
                ->assertJsonPath('received', $index + 1);
        }

        $this->actingAs($user)
            ->postJson("/api/v1/lectures/uploads/{$session['upload_id']}/complete", [
                'course_id' => $course->id,
                'lecture_no' => 4,
                'title' => 'Renal physiology',
                'language' => 'en',
                'use_course_context' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('lecture.title', 'Renal physiology')
            ->assertJsonPath('lecture.status', LectureStatus::Queued->value);

        $this->assertDatabaseHas('lectures', [
            'user_id' => $user->id,
            'course_id' => $course->id,
            'lecture_no' => 4,
            'audio_size' => strlen($audio),
        ]);

        Queue::assertPushed(ProcessLectureJob::class);

        // The staged parts are cleaned up once the lecture exists.
        $this->assertEmpty(Storage::disk('private')->allFiles("chunked-uploads/{$user->id}"));
    }

    public function test_a_small_lecture_completes_as_a_single_part(): void
    {
        // Every upload now takes the chunked path, so a short recording must work
        // when it fits in one part.
        Queue::fake();
        Storage::fake('private');

        $user = $this->makeUser();
        $course = $this->makeCourse($user);
        $audio = $this->wavBytes(2000);

        $session = $this->actingAs($user)
            ->postJson('/api/v1/lectures/uploads', [
                'file_name' => 'short.wav',
                'size' => strlen($audio),
                'mime' => 'audio/wav',
            ])
            ->assertCreated()
            ->json();

        $this->assertSame(1, $session['total_chunks']);

        $this->actingAs($user)
            ->post("/api/v1/lectures/uploads/{$session['upload_id']}/chunks", [
                'index' => 0,
                'chunk' => UploadedFile::fake()->createWithContent('part0', $audio),
            ])
            ->assertOk()
            ->assertJsonPath('complete', true);

        $this->actingAs($user)
            ->postJson("/api/v1/lectures/uploads/{$session['upload_id']}/complete", [
                'course_id' => $course->id,
                'lecture_no' => 1,
            ])
            ->assertCreated()
            ->assertJsonPath('lecture.status', LectureStatus::Queued->value);

        Queue::assertPushed(ProcessLectureJob::class);
    }

    public function test_completing_before_every_part_arrives_is_rejected(): void
    {
        Queue::fake();
        Storage::fake('private');
        config()->set('services.lectures.upload_chunk_size', 1024);

        $user = $this->makeUser();
        $course = $this->makeCourse($user);
        $audio = $this->wavBytes(5000);

        $session = $this->actingAs($user)
            ->postJson('/api/v1/lectures/uploads', [
                'file_name' => 'lecture-1.wav',
                'size' => strlen($audio),
            ])
            ->assertCreated()
            ->json();

        $this->actingAs($user)
            ->post("/api/v1/lectures/uploads/{$session['upload_id']}/chunks", [
                'index' => 0,
                'chunk' => UploadedFile::fake()->createWithContent('part0', substr($audio, 0, 1024)),
            ])
            ->assertOk();

        $this->actingAs($user)
            ->postJson("/api/v1/lectures/uploads/{$session['upload_id']}/complete", [
                'course_id' => $course->id,
                'lecture_no' => 1,
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INCOMPLETE_UPLOAD');

        $this->assertDatabaseCount('lectures', 0);
    }

    public function test_another_student_cannot_touch_an_upload(): void
    {
        Storage::fake('private');

        $owner = $this->makeUser();
        $intruder = User::create([
            'name' => 'Intruder',
            'email' => 'intruder@example.com',
            'password' => 'password',
        ]);

        $session = $this->actingAs($owner)
            ->postJson('/api/v1/lectures/uploads', ['file_name' => 'lecture.wav', 'size' => 2048])
            ->assertCreated()
            ->json();

        $this->actingAs($intruder)
            ->getJson("/api/v1/lectures/uploads/{$session['upload_id']}")
            ->assertNotFound();

        $this->actingAs($intruder)
            ->post("/api/v1/lectures/uploads/{$session['upload_id']}/chunks", [
                'index' => 0,
                'chunk' => UploadedFile::fake()->createWithContent('part0', 'nope'),
            ])
            ->assertNotFound();
    }

    public function test_chunk_traffic_is_not_capped_by_the_general_api_allowance(): void
    {
        Storage::fake('private');
        config()->set('services.lectures.upload_chunk_size', 1024);

        $user = $this->makeUser();
        // More parts than the 60-requests-per-minute API allowance, which a real
        // multi-hundred-megabyte lecture would also exceed.
        $audio = $this->wavBytes(70 * 1024);

        $session = $this->actingAs($user)
            ->postJson('/api/v1/lectures/uploads', [
                'file_name' => 'long-lecture.wav',
                'size' => strlen($audio),
            ])
            ->assertCreated()
            ->json();

        $this->assertGreaterThan(60, $session['total_chunks']);

        for ($index = 0; $index < $session['total_chunks']; $index++) {
            $this->actingAs($user)
                ->post("/api/v1/lectures/uploads/{$session['upload_id']}/chunks", [
                    'index' => $index,
                    'chunk' => UploadedFile::fake()->createWithContent(
                        "part{$index}",
                        substr($audio, $index * 1024, 1024),
                    ),
                ])
                ->assertOk();
        }
    }

    public function test_the_chunk_size_never_exceeds_what_php_will_accept(): void
    {
        Storage::fake('private');
        // Ask for parts far larger than a stock php.ini would ever accept.
        config()->set('services.lectures.upload_chunk_size', 64 * 1024 * 1024);

        $user = $this->makeUser();

        $session = $this->actingAs($user)
            ->postJson('/api/v1/lectures/uploads', [
                'file_name' => 'lecture.wav',
                'size' => 100 * 1024 * 1024,
            ])
            ->assertCreated()
            ->json();

        $limit = min(
            $this->iniBytes('upload_max_filesize'),
            $this->iniBytes('post_max_size'),
        );

        $this->assertGreaterThan(0, $session['chunk_size']);
        $this->assertLessThanOrEqual($limit, $session['chunk_size']);
    }

    private function iniBytes(string $directive): int
    {
        $value = trim((string) ini_get($directive));
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    public function test_openai_rejects_an_oversized_lecture_before_the_transfer(): void
    {
        Storage::fake('private');
        // OpenAI refuses audio over 25MB, so the upload must never even open.
        config()->set('services.summary_model', 'openai');
        config()->set('services.openai.transcribe_max_file_size', 25 * 1024 * 1024);

        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/v1/lectures/uploads', [
                'file_name' => 'long-lecture.wav',
                'size' => 60 * 1024 * 1024,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'FILE_TOO_LARGE');

        // The same file is fine on Gemini, which has no such ceiling.
        config()->set('services.summary_model', 'gemini');

        $this->actingAs($user)
            ->postJson('/api/v1/lectures/uploads', [
                'file_name' => 'long-lecture.wav',
                'size' => 60 * 1024 * 1024,
            ])
            ->assertCreated();
    }

    public function test_opening_an_upload_larger_than_the_cap_is_rejected(): void
    {
        Storage::fake('private');
        config()->set('services.lectures.max_upload_size', 150 * 1024 * 1024);

        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/v1/lectures/uploads', [
                'file_name' => 'huge.wav',
                'size' => 151 * 1024 * 1024,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['size']);
    }
}
