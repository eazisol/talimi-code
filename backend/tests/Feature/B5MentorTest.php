<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Batch 5 / Agent B: timezone validation and review-existence privacy. */
class B5MentorTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function user(string $role = 'student'): User
    {
        $this->n++;

        return User::create([
            'name' => ucfirst($role).$this->n, 'email' => "b5{$role}{$this->n}@example.com",
            'password' => 'password', 'role' => $role,
        ]);
    }

    private function mentor(): MentorProfile
    {
        $u = $this->user('mentor');
        $u->forceFill(['provider_plan_active' => true, 'provider_plan_activated_at' => now()])->save();

        return MentorProfile::create([
            'user_id' => $u->id, 'slug' => 'b5-'.$u->id, 'profession' => 'Tutor',
            'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'Asia/Jerusalem',
        ]);
    }

    public function test_timezone_must_be_a_real_iana_zone(): void
    {
        $p = $this->mentor();
        $u = User::find($p->user_id);

        foreach (['Mars/Olympus', 'junk', '', '+25:00', '<script>'] as $bad) {
            $this->actingAs($u)->putJson('/api/v1/mentor/profile', ['timezone' => $bad])
                ->assertUnprocessable()->assertJsonValidationErrors('timezone');
        }
        $this->assertSame('Asia/Jerusalem', $p->fresh()->timezone);

        foreach (['Europe/London', 'America/New_York', 'UTC', 'Asia/Riyadh'] as $ok) {
            $this->actingAs($u)->putJson('/api/v1/mentor/profile', ['timezone' => $ok])->assertOk();
            $this->assertSame($ok, $p->fresh()->timezone);
        }
    }

    public function test_timezone_requires_auth_and_mentor_role(): void
    {
        $this->putJson('/api/v1/mentor/profile', ['timezone' => 'UTC'])->assertUnauthorized();
        $this->actingAs($this->user())->putJson('/api/v1/mentor/profile', ['timezone' => 'UTC'])->assertForbidden();
    }

    public function test_existing_profile_with_other_fields_still_saves_without_timezone(): void
    {
        $p = $this->mentor();
        $this->actingAs(User::find($p->user_id))->putJson('/api/v1/mentor/profile', ['bio' => 'Hello'])->assertOk();
        $this->assertSame('Asia/Jerusalem', $p->fresh()->timezone);
    }

    public function test_review_of_foreign_session_is_indistinguishable_from_missing(): void
    {
        $p = $this->mentor();
        $student = $this->user();
        $outsider = $this->user();
        $session = MentorSession::create([
            'mentor_profile_id' => $p->id, 'mentor_id' => $p->user_id, 'student_id' => $student->id,
            'type' => 'chat', 'status' => 'completed', 'scheduled_at' => '2026-11-01 10:00:00',
            'price_cents' => 0, 'payment_status' => 'unpaid', 'timezone' => 'UTC',
        ]);

        $foreign = $this->actingAs($outsider)->postJson("/api/v1/sessions/{$session->id}/review", ['rating' => 5]);
        $missing = $this->actingAs($outsider)->postJson('/api/v1/sessions/999999/review', ['rating' => 5]);
        $foreign->assertNotFound();
        $missing->assertNotFound();
        $this->assertSame($missing->json('message'), $foreign->json('message'));
        // an invalid body must not reveal existence either
        $this->actingAs($outsider)->postJson("/api/v1/sessions/{$session->id}/review", [])->assertNotFound();

        // the session's own mentor is a participant but may not review
        $this->actingAs(User::find($p->user_id))->postJson("/api/v1/sessions/{$session->id}/review", ['rating' => 5])->assertForbidden();
        $this->actingAs($student)->postJson("/api/v1/sessions/{$session->id}/review", ['rating' => 5])->assertCreated();
    }

    public function test_public_mentor_reviews_are_open_to_guests_published_only_and_hide_unlisted_mentors(): void
    {
        $p = $this->mentor();
        $student = $this->user();
        $mk = fn (string $status, string $comment) => \App\Models\SessionReview::create([
            'mentor_session_id' => MentorSession::create([
                'mentor_profile_id' => $p->id, 'mentor_id' => $p->user_id, 'student_id' => $student->id,
                'type' => 'chat', 'status' => 'completed', 'scheduled_at' => '2026-11-01 10:00:00',
                'price_cents' => 0, 'payment_status' => 'unpaid', 'timezone' => 'UTC',
            ])->id,
            'mentor_profile_id' => $p->id, 'student_id' => $student->id, 'rating' => 5,
            'comment' => $comment, 'status' => $status,
        ]);
        $mk('published', 'visible one');
        $mk('archived', 'hidden archived');

        $res = $this->getJson("/api/v1/mentors/{$p->slug}/reviews")->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertSame('visible one', $res->json('data.0.comment'));

        $this->getJson('/api/v1/mentors/nobody/reviews')->assertNotFound();
        $p->update(['is_listed' => false]);
        $this->getJson("/api/v1/mentors/{$p->slug}/reviews")->assertNotFound();
    }
}
