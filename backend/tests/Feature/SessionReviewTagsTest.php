<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SessionReviewTagsTest extends TestCase
{
    use RefreshDatabase;

    public function test_selected_tags_are_stored_and_returned_with_the_review(): void
    {
        $mentorUser = User::create(['name' => 'M', 'email' => 'm@example.com', 'password' => 'password', 'role' => 'mentor']);
        $student = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password']);
        $profile = MentorProfile::create([
            'user_id' => $mentorUser->id, 'slug' => 'm-tags', 'profession' => 'Tutor', 'field' => 'Math',
            'verification_status' => 'approved', 'is_listed' => true,
        ]);
        $session = MentorSession::create([
            'mentor_profile_id' => $profile->id, 'mentor_id' => $mentorUser->id, 'student_id' => $student->id,
            'type' => 'zoom', 'status' => 'completed', 'scheduled_at' => now()->subDay(), 'duration_minutes' => 30,
            'timezone' => 'Asia/Jerusalem', 'price_cents' => 1000, 'completed_at' => now()->subHours(23),
        ]);

        $this->actingAs($student)->postJson("/api/v1/sessions/{$session->id}/review", [
            'rating' => 5, 'comment' => 'Great', 'tags' => ['Clear explanations', 'Patient'],
        ])->assertCreated()->assertJsonPath('data.tags.0', 'Clear explanations');

        $this->actingAs($student)->getJson("/api/v1/sessions/{$session->id}")
            ->assertOk()
            ->assertJsonPath('data.review.tags.1', 'Patient');
    }
}
