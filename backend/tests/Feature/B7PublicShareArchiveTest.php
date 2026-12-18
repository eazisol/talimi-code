<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\SummaryShare;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A public share link dies with its recording; no expiry is added. */
class B7PublicShareArchiveTest extends TestCase
{
    use RefreshDatabase;

    private function makeShare(): array
    {
        $user = User::create(['name' => 'Student', 'email' => 'share@example.com', 'password' => 'password']);
        $course = Course::create(['user_id' => $user->id, 'name' => 'Anatomy']);
        $lecture = Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'Lecture 1', 'lecture_no' => 1,
            'language' => 'en', 'audio_path' => 'lectures/a.mp3', 'audio_mime' => 'audio/mpeg',
            'audio_size' => 10, 'status' => LectureStatus::Ready,
        ]);
        $summary = Summary::create([
            'lecture_id' => $lecture->id, 'title' => 'Shared notes', 'content_markdown' => '# Hi', 'model' => 'test',
            'content_html' => '<h1>Hi</h1>', 'language' => 'en',
        ]);
        $share = SummaryShare::create(['summary_id' => $summary->id, 'token' => str_repeat('a', 64)]);

        return [$lecture, $summary, $share];
    }

    public function test_share_links_work_while_the_recording_is_live(): void
    {
        [, $summary, $share] = $this->makeShare();

        $this->getJson("/api/v1/public/shared/{$share->token}")->assertOk()->assertJsonPath('title', 'Shared notes');
        $this->getJson("/api/v1/public/summaries/{$summary->id}?token={$share->token}")->assertOk();
    }

    public function test_both_public_endpoints_404_once_the_recording_is_archived(): void
    {
        [$lecture, $summary, $share] = $this->makeShare();

        $lecture->delete(); // archives

        $this->getJson("/api/v1/public/shared/{$share->token}")->assertNotFound();
        $this->getJson("/api/v1/public/summaries/{$summary->id}?token={$share->token}")->assertNotFound();

        // The row is kept and an unknown token answers identically.
        $this->assertNotNull(SummaryShare::find($share->id));
        $this->getJson('/api/v1/public/shared/'.str_repeat('z', 64))->assertNotFound();
    }

    public function test_restoring_the_recording_revives_the_link_and_no_expiry_is_added(): void
    {
        [$lecture, , $share] = $this->makeShare();

        $lecture->delete();
        $this->getJson("/api/v1/public/shared/{$share->token}")->assertNotFound();

        $lecture->restore();
        $this->getJson("/api/v1/public/shared/{$share->token}")->assertOk();
        $this->assertNull($share->fresh()->expires_at);
    }

    public function test_an_expired_share_is_still_refused(): void
    {
        [, , $share] = $this->makeShare();
        $share->update(['expires_at' => now()->subMinute()]);

        $this->getJson("/api/v1/public/shared/{$share->token}")->assertNotFound();
    }
}
