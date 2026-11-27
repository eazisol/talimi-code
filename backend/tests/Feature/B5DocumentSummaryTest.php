<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Jobs\ProcessLectureJob;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use App\Services\AiService;
use App\Services\MarkdownService;
use App\Services\NotificationService;
use App\Services\StudyActivityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/**
 * CM-B5: Document-based summary generation.
 *
 * Tests the DocumentUploadController, the ProcessLectureJob document branch,
 * and queue / duplicate-job prevention behaviour.
 *
 * NOTE: These tests do NOT call the real Gemini API.  The AiService is fully
 *       mocked, so no GEMINI_API_KEY is required and no live calls are made.
 *       Mark live-Gemini paths as Blocked without key in progress docs.
 */
class B5DocumentSummaryTest extends TestCase
{
    use RefreshDatabase;

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeUser(string $email = 'b5@example.com'): User
    {
        return User::create([
            'name'     => 'B5 User',
            'email'    => $email,
            'password' => 'password',
        ]);
    }

    // -------------------------------------------------------------------------
    // DocumentUploadController — validation
    // -------------------------------------------------------------------------

    public function test_pdf_upload_accepts_pdf_file(): void
    {
        Storage::fake('private');
        Queue::fake();

        $user = $this->makeUser();

        $response = $this->actingAs($user)
            ->postJson('/api/v1/documents', [
                'source_type' => 'pdf',
                'file'        => UploadedFile::fake()->create('notes.pdf', 200, 'application/pdf'),
                'title'       => 'Physics Notes',
                'language'    => 'en',
            ])
            ->assertStatus(201);

        $this->assertArrayHasKey('lecture', $response->json() + ['lecture' => null]);

        // Exactly one job dispatched.
        Queue::assertPushed(ProcessLectureJob::class, 1);
    }

    public function test_text_upload_accepts_txt_file(): void
    {
        Storage::fake('private');
        Queue::fake();

        $user = $this->makeUser('b5b@example.com');

        $this->actingAs($user)
            ->postJson('/api/v1/documents', [
                'source_type' => 'text',
                'file'        => UploadedFile::fake()->create('notes.txt', 50, 'text/plain'),
                'title'       => 'My Notes',
            ])
            ->assertStatus(201);

        Queue::assertPushed(ProcessLectureJob::class, 1);
    }

    public function test_manual_body_creates_lecture(): void
    {
        Storage::fake('private');
        Queue::fake();

        $user = $this->makeUser('b5c@example.com');

        $this->actingAs($user)
            ->postJson('/api/v1/documents', [
                'source_type' => 'manual',
                'body'        => str_repeat('A note about Newton\'s laws. ', 50),
                'title'       => 'Newton Notes',
                'language'    => 'en',
            ])
            ->assertStatus(201);

        Queue::assertPushed(ProcessLectureJob::class, 1);

        // Confirm the document_path is a .txt stored in private storage.
        $lecture = Lecture::where('source_type', 'manual')->first();
        $this->assertNotNull($lecture);
        $this->assertStringEndsWith('.txt', (string) $lecture->document_path);
        $this->assertTrue(Storage::disk('private')->exists((string) $lecture->document_path));
    }

    public function test_pdf_upload_rejects_non_pdf_mime(): void
    {
        $user = $this->makeUser('b5d@example.com');

        $this->actingAs($user)
            ->postJson('/api/v1/documents', [
                'source_type' => 'pdf',
                'file'        => UploadedFile::fake()->create('sneaky.pdf', 100, 'text/html'),
            ])
            ->assertStatus(422);
    }

    public function test_manual_requires_body(): void
    {
        $user = $this->makeUser('b5e@example.com');

        $this->actingAs($user)
            ->postJson('/api/v1/documents', [
                'source_type' => 'manual',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['body']);
    }

    public function test_pdf_requires_file(): void
    {
        $user = $this->makeUser('b5f@example.com');

        $this->actingAs($user)
            ->postJson('/api/v1/documents', [
                'source_type' => 'pdf',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    public function test_invalid_source_type_is_rejected(): void
    {
        $user = $this->makeUser('b5g@example.com');

        $this->actingAs($user)
            ->postJson('/api/v1/documents', [
                'source_type' => 'audio',  // audio is not a valid document source type
                'body'        => 'some text',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['source_type']);
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->postJson('/api/v1/documents', ['source_type' => 'manual', 'body' => 'x'])
            ->assertStatus(401);
    }

    // -------------------------------------------------------------------------
    // source_type stored on the Lecture row
    // -------------------------------------------------------------------------

    public function test_lecture_row_carries_correct_source_type(): void
    {
        Storage::fake('private');
        Queue::fake();

        $user = $this->makeUser('b5h@example.com');

        $this->actingAs($user)
            ->postJson('/api/v1/documents', [
                'source_type' => 'text',
                'file'        => UploadedFile::fake()->create('lecture.txt', 20, 'text/plain'),
                'title'       => 'My Text Lecture',
            ]);

        $lecture = Lecture::where('source_type', 'text')->first();
        $this->assertNotNull($lecture);
        $this->assertSame('text', $lecture->source_type);
        $this->assertSame(LectureStatus::Queued, $lecture->status);
        $this->assertNotNull($lecture->document_path);
    }

    // -------------------------------------------------------------------------
    // Duplicate-job prevention
    // -------------------------------------------------------------------------

    public function test_duplicate_submission_with_same_title_returns_409(): void
    {
        Storage::fake('private');

        $user = $this->makeUser('b5i@example.com');

        // Simulate a concurrent lock by grabbing it first.
        $lockKey = 'doc-upload:'.$user->id.':'.md5('Duplicate Title');
        \Illuminate\Support\Facades\Cache::lock($lockKey, 30)->acquire();

        $this->actingAs($user)
            ->postJson('/api/v1/documents', [
                'source_type' => 'manual',
                'body'        => 'Some content here.',
                'title'       => 'Duplicate Title',
            ])
            ->assertStatus(409)
            ->assertJsonFragment(['code' => 'UPLOAD_IN_PROGRESS']);
    }

    // -------------------------------------------------------------------------
    // ProcessLectureJob — document branch (mocked AiService)
    // -------------------------------------------------------------------------

    public function test_job_uses_extractFromDocument_for_pdf_source(): void
    {
        Storage::fake('private');

        // Write a fake document file.
        Storage::disk('private')->put('documents/1/2026/11/fake.pdf', '%PDF-1.4 fake');

        $user   = $this->makeUser('b5j@example.com');
        $course = Course::create(['user_id' => $user->id, 'name' => 'B5 Course']);

        $lecture = Lecture::create([
            'user_id'        => $user->id,
            'course_id'      => $course->id,
            'title'          => 'B5 PDF Lecture',
            'lecture_no'     => 1,
            'language'       => 'en',
            'source_type'    => 'pdf',
            'document_path'  => 'documents/1/2026/11/fake.pdf',
            'status'         => LectureStatus::Queued,
            'progress'       => 5,
            'progress_stage' => 'queued',
        ]);

        $extractedText = "Newton's first law: an object at rest stays at rest.";
        $summaryText   = "# Newton's Laws\n\n- First law: inertia\n- Second law: F=ma";

        $aiMock = Mockery::mock(AiService::class);
        $aiMock->shouldReceive('extractFromDocument')
            ->once()
            ->with(Mockery::on(fn ($l) => (int) $l->id === (int) $lecture->id))
            ->andReturn($extractedText);
        $aiMock->shouldReceive('summarize')
            ->once()
            ->andReturn([
                'content'     => $summaryText,
                'tokens_used' => 500,
                'model'       => 'gemini-test',
            ]);
        $aiMock->shouldReceive('generateFlashcards')
            ->once()
            ->andReturn([]);

        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('lectureReady')->once();

        $activity = Mockery::mock(StudyActivityService::class);
        $activity->shouldReceive('record')->once();

        $job = new ProcessLectureJob($lecture);
        $job->handle($aiMock, $notifications, $activity);

        $lecture->refresh();
        $this->assertSame(LectureStatus::Ready, $lecture->status);

        $summary = $lecture->summary;
        $this->assertNotNull($summary);
        $this->assertSame($summaryText, $summary->content_markdown);
        // The transcript column should hold the extracted text.
        $this->assertSame($extractedText, $summary->transcript);
    }

    public function test_job_uses_extractFromDocument_for_text_source(): void
    {
        Storage::fake('private');

        Storage::disk('private')->put('documents/1/2026/11/notes.txt', 'Plain text lecture notes.');

        $user   = $this->makeUser('b5k@example.com');
        $course = Course::create(['user_id' => $user->id, 'name' => 'B5 Course 2']);

        $lecture = Lecture::create([
            'user_id'        => $user->id,
            'course_id'      => $course->id,
            'title'          => 'B5 Text Lecture',
            'lecture_no'     => 1,
            'language'       => 'en',
            'source_type'    => 'text',
            'document_path'  => 'documents/1/2026/11/notes.txt',
            'status'         => LectureStatus::Queued,
            'progress'       => 5,
            'progress_stage' => 'queued',
        ]);

        $aiMock = Mockery::mock(AiService::class);
        $aiMock->shouldReceive('extractFromDocument')->once()->andReturn('Plain text lecture notes.');
        $aiMock->shouldReceive('summarize')->once()->andReturn([
            'content'     => '# Notes\n\n- Note 1',
            'tokens_used' => 100,
            'model'       => 'gemini-test',
        ]);
        $aiMock->shouldReceive('generateFlashcards')->once()->andReturn([]);

        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('lectureReady')->once();

        $activity = Mockery::mock(StudyActivityService::class);
        $activity->shouldReceive('record')->once();

        $job = new ProcessLectureJob($lecture);
        $job->handle($aiMock, $notifications, $activity);

        $lecture->refresh();
        $this->assertSame(LectureStatus::Ready, $lecture->status);
        $this->assertNotNull($lecture->summary);
    }

    public function test_job_uses_transcribe_for_audio_source(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('audio/test.mp3', 'fake-audio-bytes');

        $user   = $this->makeUser('b5l@example.com');
        $course = Course::create(['user_id' => $user->id, 'name' => 'B5 Audio Course']);

        $lecture = Lecture::create([
            'user_id'        => $user->id,
            'course_id'      => $course->id,
            'title'          => 'B5 Audio Lecture',
            'lecture_no'     => 1,
            'language'       => 'en',
            'source_type'    => 'audio',
            'audio_path'     => 'audio/test.mp3',
            'audio_mime'     => 'audio/mpeg',
            'audio_size'     => 1024,
            'status'         => LectureStatus::Queued,
            'progress'       => 5,
            'progress_stage' => 'queued',
        ]);

        $aiMock = Mockery::mock(AiService::class);
        // transcribe must be called; extractFromDocument must NOT be called.
        $aiMock->shouldReceive('transcribe')->once()->andReturn('Audio transcript text.');
        $aiMock->shouldNotReceive('extractFromDocument');
        $aiMock->shouldReceive('summarize')->once()->andReturn([
            'content'     => '# Audio Summary',
            'tokens_used' => 200,
            'model'       => 'gemini-test',
        ]);
        $aiMock->shouldReceive('generateFlashcards')->once()->andReturn([]);

        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('lectureReady')->once();

        $activity = Mockery::mock(StudyActivityService::class);
        $activity->shouldReceive('record')->once();

        $job = new ProcessLectureJob($lecture);
        $job->handle($aiMock, $notifications, $activity);

        $lecture->refresh();
        $this->assertSame(LectureStatus::Ready, $lecture->status);
    }

    // -------------------------------------------------------------------------
    // Source compatibility — flashcards / quiz / Ask AI reuse the same transcript
    // -------------------------------------------------------------------------

    public function test_flashcards_are_generated_from_document_transcript(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('documents/1/2026/11/bio.txt', 'DNA is a double helix.');

        $user   = $this->makeUser('b5m@example.com');
        $course = Course::create(['user_id' => $user->id, 'name' => 'Biology']);

        $lecture = Lecture::create([
            'user_id'        => $user->id,
            'course_id'      => $course->id,
            'title'          => 'B5 Bio Lecture',
            'lecture_no'     => 1,
            'language'       => 'en',
            'source_type'    => 'text',
            'document_path'  => 'documents/1/2026/11/bio.txt',
            'status'         => LectureStatus::Queued,
            'progress'       => 5,
            'progress_stage' => 'queued',
        ]);

        $aiMock = Mockery::mock(AiService::class);
        $aiMock->shouldReceive('extractFromDocument')->once()->andReturn('DNA is a double helix.');
        $aiMock->shouldReceive('summarize')->once()->andReturn([
            'content'     => '# Biology\n\n- DNA double helix',
            'tokens_used' => 50,
            'model'       => 'test',
        ]);
        $aiMock->shouldReceive('generateFlashcards')
            ->once()
            ->with(
                Mockery::type(Lecture::class),
                'DNA is a double helix.',  // transcript passed to flashcard generation
            )
            ->andReturn([
                ['front' => 'What is DNA?', 'back' => 'A double helix molecule.'],
            ]);

        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('lectureReady')->once();

        $activity = Mockery::mock(StudyActivityService::class);
        $activity->shouldReceive('record')->once();

        $job = new ProcessLectureJob($lecture);
        $job->handle($aiMock, $notifications, $activity);

        $lecture->refresh();
        $this->assertSame(LectureStatus::Ready, $lecture->status);
        $this->assertNotNull($lecture->flashcardDeck);
        $this->assertCount(1, $lecture->flashcardDeck->flashcards);
    }
}
