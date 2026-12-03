<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\SessionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PendingRatingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_side_is_prompted_only_for_their_own_unrated_completed_meetings(): void
    {
        $m = User::create(['name' => 'M', 'email' => 'm@example.com', 'password' => 'password', 'role' => 'mentor']);
        $s = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password']);
        $p = MentorProfile::create(['user_id' => $m->id, 'slug' => 'm-r', 'profession' => 'Tutor', 'field' => 'Math', 'verification_status' => 'approved', 'is_listed' => true]);
        $mk = fn ($status) => MentorSession::create(['mentor_profile_id' => $p->id, 'mentor_id' => $m->id, 'student_id' => $s->id, 'type' => 'zoom', 'status' => $status,
            'scheduled_at' => now()->subDay(), 'completed_at' => now(), 'duration_minutes' => 30, 'timezone' => 'Asia/Jerusalem', 'price_cents' => 0, 'payment_status' => 'unpaid']);
        $done = $mk('completed');
        $mk('cancelled');

        $this->actingAs($s)->getJson('/api/v1/ratings/pending')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.rate', 'provider');
        $this->actingAs($m)->getJson('/api/v1/ratings/pending')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.rate', 'student');

        SessionReview::create(['mentor_session_id' => $done->id, 'mentor_profile_id' => $p->id, 'student_id' => $s->id, 'rating' => 5, 'status' => 'published']);
        $this->actingAs($s)->getJson('/api/v1/ratings/pending')->assertOk()->assertJsonCount(0, 'data'); // no duplicate prompt after rating
        $this->actingAs($m)->getJson('/api/v1/ratings/pending')->assertOk()->assertJsonCount(1, 'data'); // provider side independent
    }
}
