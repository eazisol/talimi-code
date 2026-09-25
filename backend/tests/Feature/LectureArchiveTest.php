<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Jobs\ProcessLectureJob;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use App\Services\AiService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/**
 * Removing a recording archives it. Nothing leaves the database, but the
 * lecture — and any summary attached to it — vanishes from every student view.
 */
class LectureArchiveTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email = 'student@example.com'): User
    {
        return User::create(['name' => 'Student', 'email' => $email, 'password' => 'password']);
    }

    private function makeLecture(User $user, array $attributes = []): Lecture
    {
        $course = Course::firstOrCreate(['user_id' => $user->id, 'name' => 'Anatomy']);

        return Lecture::create(array_merge([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => 'Lecture 1',
            'lecture_no' => 1,
            'language' => 'auto',
            'audio_path' => 'lectures/test.mp3',
            'audio_mime' => 'audio/mpeg',
            'audio_size' => 1024,
            'status' => LectureStatus::Queued,
        ], $attributes));
    }

    public function test_removing_a_recording_archives_the_row_and_keeps_the_audio(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('lectures/test.mp3', 'audio-bytes');

        $user = $this->makeUser();
        $lecture = $this->makeLecture($user);

        $this->actingAs($user)
            ->deleteJson("/api/v1/lectures/{$lecture->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Recording removed');

        // The row survives, carrying the moment it was archived.
        $this->assertDatabaseHas('lectures', ['id' => $lecture->id]);
        $this->assertNotNull(Lecture::withTrashed()->find($lecture->id)->archived_at);
        $this->assertNull(Lecture::find($lecture->id));

        // The audio is still recoverable.
        Storage::disk('private')->assertExists('lectures/test.mp3');
    }

    public function test_an_archived_lecture_disappears_from_the_student_views(): void
    {
        $user = $this->makeUser();
        $kept = $this->makeLecture($user, ['title' => 'Kept']);
        $archived = $this->makeLecture($user, ['title' => 'Archived', 'lecture_no' => 2]);

        foreach ([$kept, $archived] as $lecture) {
            Summary::create([
                'lecture_id' => $lecture->id,
                'title' => $lecture->title,
                'content_markdown' => '# Notes',
                'transcript' => 'words',
                'language' => 'en',
                'tokens_used' => 0,
                'model' => 'test',
            ]);
        }

        $this->actingAs($user)->deleteJson("/api/v1/lectures/{$archived->id}")->assertOk();

        $this->actingAs($user)->getJson('/api/v1/lectures')
            ->assertOk()
            ->assertJsonMissing(['title' => 'Archived']);

        // The summary hanging off it goes too, on the list and on the dashboard.
        $summaries = $this->actingAs($user)->getJson('/api/v1/summaries')->assertOk()->json('data');
        $this->assertSame(['Kept'], array_column($summaries, 'title'));

        $this->actingAs($user)->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('counts.summaries', 1)
            ->assertJsonCount(1, 'recent_summaries');

        // And it can no longer be opened directly.
        $this->actingAs($user)->getJson("/api/v1/lectures/{$archived->id}")->assertNotFound();
    }

    public function test_a_student_cannot_archive_someone_elses_recording(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser('other@example.com');
        $lecture = $this->makeLecture($owner);

        $this->actingAs($other)->deleteJson("/api/v1/lectures/{$lecture->id}")->assertNotFound();

        $this->assertNull(Lecture::withTrashed()->find($lecture->id)->archived_at);
    }

    public function test_a_queued_job_stops_when_the_lecture_was_archived(): void
    {
        $user = $this->makeUser();
        $lecture = $this->makeLecture($user);

        $this->actingAs($user)->deleteJson("/api/v1/lectures/{$lecture->id}")->assertOk();

        $ai = Mockery::mock(AiService::class);
        $ai->shouldNotReceive('transcribe');

        (new ProcessLectureJob($lecture))->handle($ai, Mockery::mock(NotificationService::class));

        $this->assertSame(0, Summary::count());
    }
}
