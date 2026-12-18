<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Jobs\ProcessLectureJob;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\Plan;
use App\Models\Summary;
use App\Models\User;
use App\Services\LectureRetry;
use App\Services\QueueHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LectureRetryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['ok' => true])]);
        Storage::fake('private');
        Plan::create([
            'code' => 'free', 'name' => 'Free', 'price_cents' => 0,
            'interval' => 'monthly', 'features' => ['uploads_per_month' => 3],
        ]);
    }

    private function makeUser(string $role = 'student'): User
    {
        return User::create([
            'name' => 'Test '.$role,
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => 'password',
            'role' => $role,
        ]);
    }

    private function makeLecture(User $user, LectureStatus $status, array $attributes = []): Lecture
    {
        $course = Course::firstOrCreate(['user_id' => $user->id, 'name' => 'Biology 101']);

        return Lecture::create(array_merge([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => 'Lecture 1',
            'lecture_no' => 1,
            'language' => 'auto',
            'audio_path' => 'lectures/test.mp3',
            'audio_mime' => 'audio/mpeg',
            'audio_size' => 1024,
            'status' => $status,
        ], $attributes));
    }

    /* ------------------------- The claim-check regression --------------------- */

    /**
     * ProcessLectureJob only claims Uploaded/Queued lectures (or Failed when the
     * worker itself is retrying). A retry that left the status at Failed would be
     * dispatched and then silently skipped, which is the whole trap here.
     */
    public function test_a_retry_resets_the_status_so_the_job_will_claim_it(): void
    {
        Bus::fake();
        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, LectureStatus::Failed, ['failure_reason' => 'Gemini 500']);

        app(LectureRetry::class)->retry($lecture);

        $fresh = $lecture->fresh();
        $this->assertSame(LectureStatus::Queued, $fresh->status, 'Must be Queued for the job to claim it.');
        $this->assertNull($fresh->failure_reason, 'The stale error must be cleared.');
        Bus::assertDispatched(ProcessLectureJob::class);
    }

    public function test_the_requeued_lecture_is_actually_claimed_by_the_job(): void
    {
        Bus::fake(); // The sync queue would otherwise run the real AI pipeline here.
        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, LectureStatus::Failed, ['failure_reason' => 'boom']);

        app(LectureRetry::class)->retry($lecture);

        // Drive the real claim path rather than trusting the status alone.
        $job = new ProcessLectureJob($lecture->fresh());
        $claim = (new \ReflectionClass($job))->getMethod('claimLectureForProcessing');
        $claim->setAccessible(true);

        $this->assertTrue($claim->invoke($job), 'A re-queued lecture must be claimable on the first attempt.');
    }

    /* --------------------------------- Rules ---------------------------------- */

    public function test_a_finished_lecture_cannot_be_reprocessed(): void
    {
        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, LectureStatus::Ready);
        Summary::create([
            'lecture_id' => $lecture->id,
            'title' => 'Done',
            'content_markdown' => '# Done',
            'language' => 'en',
            'model' => 'test',
        ]);

        $this->assertFalse(app(LectureRetry::class)->canRetry($lecture->fresh()));
    }

    public function test_a_lecture_still_being_processed_is_left_alone(): void
    {
        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, LectureStatus::Transcribing);
        $lecture->reportProgress('transcribing'); // a live worker checking in

        $this->assertFalse(app(LectureRetry::class)->canRetry($lecture->fresh()),
            'A job that is still running must not be restarted underneath itself.');
    }

    public function test_a_stalled_lecture_can_be_continued(): void
    {
        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, LectureStatus::Transcribing);
        $lecture->forceFill(['heartbeat_at' => now()->subHours(2)])->saveQuietly();

        $this->assertTrue(app(LectureRetry::class)->canRetry($lecture->fresh()),
            'An abandoned job should be recoverable.');
    }

    public function test_a_lecture_without_audio_cannot_be_retried(): void
    {
        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, LectureStatus::Failed, ['audio_path' => '']);

        $this->assertFalse(app(LectureRetry::class)->canRetry($lecture));
    }

    /* -------------------------------- Endpoint -------------------------------- */

    public function test_an_owner_can_continue_their_own_lecture(): void
    {
        Bus::fake();
        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, LectureStatus::Failed, ['failure_reason' => 'boom']);

        $this->actingAs($user)
            ->postJson("/api/v1/lectures/{$lecture->id}/retry")
            ->assertOk()
            ->assertJsonPath('status', 'queued');

        Bus::assertDispatched(ProcessLectureJob::class);
    }

    public function test_a_stranger_cannot_touch_someone_elses_lecture(): void
    {
        Bus::fake();
        $lecture = $this->makeLecture($this->makeUser(), LectureStatus::Failed);

        $this->actingAs($this->makeUser())
            ->postJson("/api/v1/lectures/{$lecture->id}/retry")
            ->assertNotFound();

        $this->assertSame(LectureStatus::Failed, $lecture->fresh()->status);
        Bus::assertNotDispatched(ProcessLectureJob::class);
    }

    public function test_an_admin_can_continue_any_lecture(): void
    {
        Bus::fake();
        $lecture = $this->makeLecture($this->makeUser(), LectureStatus::Failed);

        $this->actingAs($this->makeUser('admin'))
            ->postJson("/api/v1/lectures/{$lecture->id}/retry")
            ->assertOk();

        $this->assertSame(LectureStatus::Queued, $lecture->fresh()->status);
    }

    public function test_guests_cannot_retry(): void
    {
        $lecture = $this->makeLecture($this->makeUser(), LectureStatus::Failed);

        $this->postJson("/api/v1/lectures/{$lecture->id}/retry")->assertUnauthorized();
    }

    public function test_retrying_a_finished_lecture_is_refused(): void
    {
        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, LectureStatus::Ready);
        Summary::create([
            'lecture_id' => $lecture->id, 'title' => 'Done',
            'content_markdown' => '# Done', 'language' => 'en', 'model' => 'test',
        ]);

        $this->actingAs($user)
            ->postJson("/api/v1/lectures/{$lecture->id}/retry")
            ->assertStatus(422)
            ->assertJsonPath('code', 'LECTURE_NOT_RETRYABLE');
    }

    /* ----------------------------- Admin listing ------------------------------ */

    public function test_the_admin_list_shows_only_unprocessed_lectures(): void
    {
        $student = $this->makeUser();
        $failed = $this->makeLecture($student, LectureStatus::Failed, ['failure_reason' => 'Gemini 429']);
        $stuck = $this->makeLecture($student, LectureStatus::Transcribing);
        $stuck->reportProgress('transcribing'); // still alive
        $done = $this->makeLecture($student, LectureStatus::Ready);
        Summary::create([
            'lecture_id' => $done->id, 'title' => 'Done',
            'content_markdown' => '# Done', 'language' => 'en', 'model' => 'test',
        ]);

        $rows = collect($this->actingAs($this->makeUser('admin'))
            ->getJson('/api/v1/admin/lectures/unprocessed')
            ->assertOk()
            ->json('data.rows'));

        $this->assertEqualsCanonicalizing([$failed->id, $stuck->id], $rows->pluck('id')->all());
        $this->assertSame('Gemini 429', $rows->firstWhere('id', $failed->id)['failure_reason']);
        $this->assertTrue($rows->firstWhere('id', $failed->id)['can_retry']);
        $this->assertFalse($rows->firstWhere('id', $stuck->id)['can_retry'], 'Still running.');

        $counts = $this->actingAs($this->makeUser('admin'))
            ->getJson('/api/v1/admin/lectures/unprocessed')
            ->json('data.counts');
        $this->assertSame(1, $counts['failed']);
        $this->assertSame(1, $counts['transcribing']);
    }

    /* --------------------- What the student's own list shows ------------------- */

    public function test_a_students_lecture_list_exposes_the_continue_affordance(): void
    {
        $user = $this->makeUser();
        $failed = $this->makeLecture($user, LectureStatus::Failed, ['failure_reason' => 'Gemini 429']);
        $running = $this->makeLecture($user, LectureStatus::Transcribing);
        $running->reportProgress('transcribing');

        $rows = collect($this->actingAs($user)->getJson('/api/v1/lectures')->assertOk()->json('data'));

        $failedRow = $rows->firstWhere('id', $failed->id);
        $this->assertTrue($failedRow['can_retry']);
        $this->assertSame('Gemini 429', $failedRow['failure_reason']);
        $this->assertNull($failedRow['summary_id'] ?? null, 'A failed lecture has no summary to open.');

        $runningRow = $rows->firstWhere('id', $running->id);
        $this->assertFalse($runningRow['can_retry'], 'A live job must not offer Continue.');
        $this->assertNotNull($runningRow['retry_blocked_reason']);
    }

    /** The summaries endpoint filters on whereHas('summary'), so these never appear there. */
    public function test_unfinished_lectures_are_absent_from_the_summaries_endpoint(): void
    {
        $user = $this->makeUser();
        $failed = $this->makeLecture($user, LectureStatus::Failed, ['failure_reason' => 'boom']);

        $summaries = $this->actingAs($user)->getJson('/api/v1/summaries')->assertOk()->json('data');

        $this->assertEmpty($summaries, 'Nothing to show — which is why PendingLectures exists.');
        $this->assertNotNull(Lecture::find($failed->id), 'The lecture itself is still there.');
    }

    /* ------------------------- Progress and liveness -------------------------- */

    public function test_a_fresh_worker_heartbeat_reads_as_running(): void
    {
        $lecture = $this->makeLecture($this->makeUser(), LectureStatus::Transcribing);
        $lecture->reportProgress('transcribing');

        $this->assertSame('running', $lecture->fresh()->processingState());
        $this->assertSame(20, $lecture->fresh()->progressPercent());
    }

    public function test_a_dead_worker_reads_as_stalled_not_running(): void
    {
        $lecture = $this->makeLecture($this->makeUser(), LectureStatus::Summarizing);
        $lecture->forceFill(['heartbeat_at' => now()->subMinutes(30)])->saveQuietly();

        $this->assertSame('stalled', $lecture->fresh()->processingState(),
            'A status of "summarizing" must not imply anything is actually running.');
    }

    public function test_a_queued_lecture_reads_as_waiting(): void
    {
        $lecture = $this->makeLecture($this->makeUser(), LectureStatus::Queued);

        $this->assertSame('waiting', $lecture->processingState());
    }

    public function test_progress_never_goes_backwards_with_the_status(): void
    {
        $lecture = $this->makeLecture($this->makeUser(), LectureStatus::Summarizing);
        $lecture->reportProgress('summarized'); // 85

        $this->assertSame(85, $lecture->fresh()->progressPercent());
    }

    public function test_the_student_list_reports_progress_and_state(): void
    {
        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, LectureStatus::Transcribing);
        $lecture->reportProgress('transcribed');

        $row = collect($this->actingAs($user)->getJson('/api/v1/lectures')->json('data'))
            ->firstWhere('id', $lecture->id);

        $this->assertSame(55, $row['progress']);
        $this->assertSame('transcribed', $row['progress_stage']);
        $this->assertSame('running', $row['processing_state']);
    }

    public function test_an_in_flight_lecture_with_no_heartbeat_is_treated_as_stalled(): void
    {
        // Rows predating heartbeat tracking, and lectures whose worker died before
        // ever checking in, both look like this — and both need to be recoverable.
        $lecture = $this->makeLecture($this->makeUser(), LectureStatus::Transcribing);

        $this->assertNull($lecture->heartbeat_at);
        $this->assertSame('stalled', $lecture->processingState());
        $this->assertTrue(app(LectureRetry::class)->canRetry($lecture));
    }

    /* ------------------------------ Queue health ------------------------------ */

    public function test_a_starved_queue_is_reported_as_unhealthy(): void
    {
        // Health is only measurable on the database driver; tests default to sync.
        config(['queue.default' => 'database']);

        DB::table('jobs')->insert([
            'queue' => 'default', 'payload' => '{}', 'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->getTimestamp(),
            'created_at' => now()->subMinutes(10)->getTimestamp(),
        ]);

        $snapshot = app(QueueHealth::class)->snapshot();

        $this->assertFalse($snapshot['healthy']);
        $this->assertStringContainsString('queue:work', $snapshot['message']);
    }

    public function test_a_reserved_job_means_a_worker_is_alive(): void
    {
        // Health is only measurable on the database driver; tests default to sync.
        config(['queue.default' => 'database']);

        DB::table('jobs')->insert([
            'queue' => 'default', 'payload' => '{}', 'attempts' => 1,
            'reserved_at' => now()->getTimestamp(),
            'available_at' => now()->getTimestamp(),
            'created_at' => now()->subMinutes(10)->getTimestamp(),
        ]);

        $this->assertTrue(app(QueueHealth::class)->snapshot()['healthy']);
    }

    public function test_the_admin_view_carries_queue_health(): void
    {
        // Health is only measurable on the database driver; tests default to sync.
        config(['queue.default' => 'database']);

        $data = $this->actingAs($this->makeUser('admin'))
            ->getJson('/api/v1/admin/lectures/unprocessed')
            ->assertOk()
            ->json('data');

        $this->assertArrayHasKey('queue', $data);
        $this->assertSame('database', $data['queue']['driver']);
    }

    public function test_only_admins_can_see_the_unprocessed_list(): void
    {
        foreach (['student', 'mentor'] as $role) {
            $this->actingAs($this->makeUser($role))
                ->getJson('/api/v1/admin/lectures/unprocessed')
                ->assertForbidden();
        }
    }

    public function test_failed_document_lecture_without_audio_can_be_retried(): void
    {
        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, LectureStatus::Failed, [
            'audio_path' => null,
            'source_type' => 'pdf',
            'document_path' => 'documents/notes.pdf',
        ]);

        $this->assertNull(app(LectureRetry::class)->blockReason($lecture));
    }

    public function test_failed_lecture_with_no_source_at_all_is_still_refused(): void
    {
        $user = $this->makeUser();
        $lecture = $this->makeLecture($user, LectureStatus::Failed, ['audio_path' => null, 'document_path' => null]);

        $this->assertSame('The original recording is no longer available.', app(LectureRetry::class)->blockReason($lecture));
    }
}
