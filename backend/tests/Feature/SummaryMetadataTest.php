<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Models\Course;
use App\Models\Folder;
use App\Models\FolderItem;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The summaries list and the summary page render lecture status, duration and
 * course from the summary payload. Without them every summary read "Processing"
 * and "0 min", even though the lecture was Ready.
 */
class SummaryMetadataTest extends TestCase
{
    use RefreshDatabase;

    private function makeSummary(User $user, array $lecture = []): Summary
    {
        $course = Course::create(['user_id' => $user->id, 'name' => 'Biology']);
        $lecture = Lecture::create(array_merge([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => 'Photosynthesis',
            'lecture_no' => 3,
            'language' => 'en',
            'audio_path' => 'audio/a.mp3',
            'audio_mime' => 'audio/mpeg',
            'audio_size' => 10,
            'duration_seconds' => 1620,
            'status' => LectureStatus::Ready,
        ], $lecture));

        return Summary::create([
            'lecture_id' => $lecture->id,
            'title' => 'Photosynthesis',
            'content_markdown' => '# Hi',
            'content_html' => '<h1>Hi</h1>',
            'transcript' => 'text',
            'language' => 'en',
            'model' => 'test-model',
        ]);
    }

    private function user(): User
    {
        return User::create(['name' => 'S', 'email' => uniqid('s', true).'@example.com', 'password' => 'password']);
    }

    public function test_the_list_carries_lecture_status_duration_and_course(): void
    {
        $user = $this->user();
        $this->makeSummary($user);

        $row = $this->actingAs($user)->getJson('/api/v1/summaries')->assertOk()->json('data.0');

        $this->assertSame('ready', $row['lecture']['status']);
        $this->assertSame(1620, $row['lecture']['duration_seconds']);
        $this->assertSame(3, $row['lecture']['lecture_no']);
        $this->assertSame('Biology', $row['course']['name']);
    }

    public function test_the_summary_page_payload_carries_metadata_and_folders(): void
    {
        $user = $this->user();
        $summary = $this->makeSummary($user);
        $folder = Folder::create(['user_id' => $user->id, 'name' => 'Exam prep']);
        FolderItem::create(['folder_id' => $folder->id, 'summary_id' => $summary->id, 'text' => 'x', 'source' => 'course']);

        $this->actingAs($user)->getJson("/api/v1/summaries/{$summary->id}")
            ->assertOk()
            ->assertJsonPath('summary.lecture.status', 'ready')
            ->assertJsonPath('summary.lecture.duration_seconds', 1620)
            ->assertJsonPath('summary.course.name', 'Biology')
            ->assertJsonPath('summary.folders.0.name', 'Exam prep');
    }

    public function test_another_user_still_cannot_read_the_summary(): void
    {
        $summary = $this->makeSummary($this->user());

        $this->actingAs($this->user())->getJson("/api/v1/summaries/{$summary->id}")->assertNotFound();
    }
}
