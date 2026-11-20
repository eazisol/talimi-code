<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Agent 4 hardening: directory per_page clamp and review visibility for unlisted providers. */
class MarketplaceHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function profile(bool $plan, bool $listed): MentorProfile
    {
        $u = User::create(['name' => 'M'.uniqid(), 'email' => uniqid().'@example.com', 'password' => 'password', 'role' => 'mentor']);
        $u->forceFill(['provider_plan_active' => $plan, 'provider_plan_activated_at' => $plan ? now() : null])->save();

        return MentorProfile::create([
            'user_id' => $u->id, 'slug' => 'm-'.$u->id, 'profession' => 'Tutor',
            'verification_status' => 'approved', 'is_listed' => $listed, 'timezone' => 'UTC',
        ]);
    }

    public function test_directory_accepts_zero_or_negative_per_page(): void
    {
        $this->profile(true, true);
        $this->getJson('/api/v1/mentors?per_page=0')->assertOk();
        $this->getJson('/api/v1/mentors?per_page=-5')->assertOk();
    }

    public function test_reviews_of_an_unlisted_provider_are_not_exposed(): void
    {
        $hidden = $this->profile(true, false);
        $student = User::create(['name' => 'S', 'email' => 's'.uniqid().'@example.com', 'password' => 'password', 'role' => 'student']);

        $this->actingAs($student)->getJson('/api/v1/reviews?mentor='.$hidden->slug)->assertNotFound();

        $visible = $this->profile(true, true);
        $this->actingAs($student)->getJson('/api/v1/reviews?mentor='.$visible->slug)->assertOk();
    }

    public function test_directory_per_page_extremes_and_numeric_search_do_not_fail(): void
    {
        $this->profile(true, true);
        $this->getJson('/api/v1/mentors?per_page=999999999999')->assertOk();
        $this->getJson('/api/v1/mentors?per_page=abc')->assertOk();
        $this->getJson('/api/v1/mentors?q=2024')->assertOk();
        $this->getJson('/api/v1/mentors?per_page=9999')->assertOk()->assertJsonStructure(['data', 'last_page']);
    }

    public function test_reviews_of_unapproved_or_plan_inactive_providers_are_not_exposed(): void
    {
        $student = User::create(['name' => 'S', 'email' => 's'.uniqid().'@example.com', 'password' => 'password', 'role' => 'student']);

        $inactive = $this->profile(false, true);
        $this->actingAs($student)->getJson('/api/v1/reviews?mentor='.$inactive->slug)->assertNotFound();
        $this->getJson('/api/v1/mentors/'.$inactive->slug.'/reviews')->assertNotFound();

        $pending = $this->profile(true, true);
        $pending->update(['verification_status' => 'pending']);
        $this->actingAs($student)->getJson('/api/v1/reviews?mentor='.$pending->slug)->assertNotFound();
        $this->getJson('/api/v1/mentors/'.$pending->slug.'/reviews')->assertNotFound();
    }

    public function test_review_listing_without_a_slug_skips_hidden_providers(): void
    {
        $student = User::create(['name' => 'S', 'email' => 's'.uniqid().'@example.com', 'password' => 'password', 'role' => 'student']);
        $hidden = $this->profile(true, false);
        $shown = $this->profile(true, true);
        foreach ([$hidden, $shown] as $p) {
            $sess = \App\Models\MentorSession::create([
                'mentor_profile_id' => $p->id, 'mentor_id' => $p->user_id, 'student_id' => $student->id,
                'type' => 'chat', 'status' => 'completed', 'scheduled_at' => now()->subDay(), 'duration_minutes' => 30,
                'timezone' => 'UTC', 'price_cents' => 0, 'payment_status' => 'paid',
            ]);
            \App\Models\SessionReview::forceCreate([
                'mentor_profile_id' => $p->id, 'student_id' => $student->id, 'mentor_session_id' => $sess->id,
                'rating' => 5, 'status' => 'published',
            ]);
        }
        $ids = collect($this->actingAs($student)->getJson('/api/v1/reviews')->assertOk()->json('data'))->count();
        $this->assertSame(1, $ids);
    }

    public function test_message_body_over_5000_chars_is_rejected_and_5000_is_accepted(): void
    {
        $a = User::create(['name' => 'A', 'email' => 'a'.uniqid().'@example.com', 'password' => 'password', 'role' => 'student']);
        $m = $this->profile(true, true);
        $conv = $this->actingAs($a)->postJson('/api/v1/conversations', ['mentor' => $m->slug, 'body' => 'hi']);
        $conv->assertSuccessful();
        $id = $conv->json('data.id') ?? $conv->json('conversation.id') ?? $conv->json('id');
        $this->postJson("/api/v1/conversations/{$id}/messages", ['body' => str_repeat('x', 5001)])->assertStatus(422);
        $this->postJson("/api/v1/conversations/{$id}/messages", ['body' => str_repeat('x', 5000)])->assertSuccessful();
    }

    public function test_a_conversation_cannot_be_started_with_a_hidden_provider_by_slug(): void
    {
        $student = User::create(['name' => 'S', 'email' => 's'.uniqid().'@example.com', 'password' => 'password', 'role' => 'student']);
        $unlisted = $this->profile(true, false);
        $inactive = $this->profile(false, true);
        $pending = $this->profile(true, true);
        $pending->update(['verification_status' => 'pending']);
        foreach ([$unlisted, $inactive, $pending] as $p) {
            $this->actingAs($student)->postJson('/api/v1/conversations', ['mentor' => $p->slug, 'body' => 'hi'])->assertNotFound();
        }
        $this->assertDatabaseCount('conversations', 0);

        $ok = $this->profile(true, true);
        $this->actingAs($student)->postJson('/api/v1/conversations', ['mentor' => $ok->slug, 'body' => 'hi'])->assertSuccessful();
    }
}
