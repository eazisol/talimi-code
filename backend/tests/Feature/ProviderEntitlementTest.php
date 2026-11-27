<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\Plan;
use App\Models\User;
use App\Services\ProviderAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A provider is only "active" once an admin approved their certificate AND
 * switched on their provider plan. Until then provider features are closed,
 * the marketplace hides them and students cannot book them.
 */
class ProviderEntitlementTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email, string $role = 'mentor', bool $planActive = false): User
    {
        $user = User::create([
            'name' => ucfirst(explode('@', $email)[0]),
            'email' => $email,
            'password' => 'password',
            'role' => $role,
        ]);

        if ($planActive) {
            $user->forceFill(['provider_plan_active' => true, 'provider_plan_activated_at' => now()])->save();
        }

        return $user->fresh();
    }

    private function profile(User $user, string $status = 'pending', array $extra = []): MentorProfile
    {
        return MentorProfile::create(array_merge([
            'user_id' => $user->id,
            'slug' => 'mentor-'.$user->id,
            'profession' => 'Tutor',
            'verification_status' => $status,
            'is_listed' => $status === 'approved',
        ], $extra));
    }

    public function test_pending_mentor_is_told_they_are_not_verified(): void
    {
        $mentor = $this->user('pending@example.com');
        $this->profile($mentor, 'pending');

        $this->actingAs($mentor)->getJson('/api/v1/mentor/earnings')
            ->assertStatus(403)
            ->assertJsonPath('code', ProviderAccess::NOT_VERIFIED);
    }

    public function test_rejected_mentor_gets_the_rejection_reason(): void
    {
        $mentor = $this->user('rejected@example.com');
        $this->profile($mentor, 'rejected', ['rejection_reason' => 'Certificate is expired']);

        $response = $this->actingAs($mentor)->getJson('/api/v1/mentor/earnings/summary')
            ->assertStatus(403)
            ->assertJsonPath('code', ProviderAccess::REJECTED);

        $this->assertStringContainsString('Certificate is expired', $response->json('message'));
    }

    public function test_approved_mentor_without_a_plan_is_blocked(): void
    {
        $mentor = $this->user('approved@example.com');
        $this->profile($mentor, 'approved');

        $this->actingAs($mentor)->getJson('/api/v1/mentor/earnings')
            ->assertStatus(403)
            ->assertJsonPath('code', ProviderAccess::PLAN_INACTIVE);

        $this->actingAs($mentor)->getJson('/api/v1/mentor/students')
            ->assertStatus(403)
            ->assertJsonPath('code', ProviderAccess::PLAN_INACTIVE);

        $this->actingAs($mentor)->putJson('/api/v1/mentor/availability', ['rules' => []])
            ->assertStatus(403)
            ->assertJsonPath('code', ProviderAccess::PLAN_INACTIVE);
    }

    public function test_approved_mentor_with_an_active_plan_gets_through(): void
    {
        $mentor = $this->user('active@example.com', planActive: true);
        $this->profile($mentor, 'approved');

        $this->actingAs($mentor)->getJson('/api/v1/mentor/earnings')->assertOk();
        $this->actingAs($mentor)->getJson('/api/v1/mentor/students')->assertOk();
        $this->actingAs($mentor)->getJson('/api/v1/mentor/availability')->assertOk();
    }

    public function test_profile_and_certificate_endpoints_stay_open_to_a_pending_mentor(): void
    {
        $mentor = $this->user('editing@example.com');
        $this->profile($mentor, 'pending');

        $this->actingAs($mentor)->getJson('/api/v1/mentor/profile')->assertOk();
        $this->actingAs($mentor)->putJson('/api/v1/mentor/profile', ['bio' => 'Hello'])->assertOk();
    }

    public function test_admins_do_not_enter_the_provider_area_at_all(): void
    {
        // Roles are strictly separated: an admin manages providers from /admin, it never opens
        // the provider's own earnings, students or availability screens.
        $admin = $this->user('admin@example.com', 'admin');

        $this->actingAs($admin)->getJson('/api/v1/mentor/earnings')->assertForbidden();
    }

    public function test_auth_me_reports_the_provider_status(): void
    {
        // /auth/me reads the free plan for its usage block.
        Plan::create(['code' => 'free', 'name' => 'Free', 'price_cents' => 0, 'interval' => 'month', 'features' => ['uploads_per_month' => 3]]);
        $mentor = $this->user('me@example.com');
        $this->profile($mentor, 'rejected', ['rejection_reason' => 'Blurry scan']);

        $this->actingAs($mentor)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.provider_plan_active', false)
            ->assertJsonPath('user.provider.verification_status', 'rejected')
            ->assertJsonPath('user.provider.rejection_reason', 'Blurry scan')
            ->assertJsonPath('user.provider.plan_active', false)
            ->assertJsonPath('user.provider.active', false);
    }

    public function test_marketplace_hides_providers_whose_plan_is_off(): void
    {
        $active = $this->user('visible@example.com', planActive: true);
        $this->profile($active, 'approved');

        $inactive = $this->user('hidden@example.com');
        $this->profile($inactive, 'approved');

        $response = $this->getJson('/api/v1/mentors')->assertOk();
        $slugs = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains('mentor-'.$active->id, $slugs);
        $this->assertNotContains('mentor-'.$inactive->id, $slugs);

        $this->getJson('/api/v1/mentors/mentor-'.$inactive->id)->assertNotFound();
        $this->getJson('/api/v1/mentors/mentor-'.$inactive->id.'/slots')->assertNotFound();
        $this->getJson('/api/v1/mentors/mentor-'.$active->id)->assertOk();
    }

    public function test_booking_an_inactive_provider_is_refused(): void
    {
        $mentor = $this->user('booked@example.com');
        $this->profile($mentor, 'approved');
        $student = $this->user('student@example.com', 'student');

        $this->actingAs($student)->postJson('/api/v1/sessions', [
            'mentor' => 'mentor-'.$mentor->id,
            'date' => now()->addDays(3)->toDateString(),
            'time' => '10:00',
            'type' => 'zoom',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PROVIDER_UNAVAILABLE');

        $this->assertDatabaseCount('mentor_sessions', 0);
    }

    public function test_inactive_mentor_cannot_accept_a_session_but_can_still_cancel(): void
    {
        $mentor = $this->user('accepting@example.com');
        $profile = $this->profile($mentor, 'approved');
        $student = $this->user('learner@example.com', 'student');

        $session = MentorSession::create([
            'mentor_profile_id' => $profile->id,
            'mentor_id' => $mentor->id,
            'student_id' => $student->id,
            'type' => 'zoom',
            'status' => 'pending',
            'scheduled_at' => now()->addDay(),
        ]);

        $this->actingAs($mentor)->postJson("/api/v1/sessions/{$session->id}", ['action' => 'accept'])
            ->assertStatus(403)
            ->assertJsonPath('code', ProviderAccess::PLAN_INACTIVE);

        $this->actingAs($mentor)->postJson("/api/v1/sessions/{$session->id}", ['action' => 'cancel'])
            ->assertOk();
    }

    public function test_admin_toggle_activates_the_plan_and_notifies_the_mentor(): void
    {
        $admin = $this->user('boss@example.com', 'admin');
        $mentor = $this->user('newbie@example.com');
        $this->profile($mentor, 'approved');

        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$mentor->id}", ['provider_plan_active' => true])
            ->assertOk()
            ->assertJsonPath('data.provider_plan_active', true);

        $mentor->refresh();
        $this->assertTrue($mentor->provider_plan_active);
        $this->assertNotNull($mentor->provider_plan_activated_at);

        $notification = AppNotification::where('user_id', $mentor->id)->where('type', 'provider.plan_activated')->first();
        $this->assertNotNull($notification);
        $this->assertSame($admin->id, $notification->actor_id);

        // Toggling on again is a no-op: no duplicate notification.
        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$mentor->id}", ['provider_plan_active' => true])->assertOk();
        $this->assertSame(1, AppNotification::where('user_id', $mentor->id)->where('type', 'provider.plan_activated')->count());

        // Switching it off clears the entitlement.
        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$mentor->id}", ['provider_plan_active' => false])
            ->assertOk()
            ->assertJsonPath('data.provider_plan_active', false);
        $this->assertFalse($mentor->fresh()->provider_plan_active);
        $this->actingAs($mentor->fresh())->getJson('/api/v1/mentor/earnings')->assertStatus(403);
    }

    public function test_non_admins_cannot_flip_the_plan(): void
    {
        $mentor = $this->user('sneaky@example.com');
        $this->profile($mentor, 'approved');

        $this->actingAs($mentor)->putJson("/api/v1/admin/users/{$mentor->id}", ['provider_plan_active' => true])
            ->assertStatus(403);
        $this->assertFalse($mentor->fresh()->provider_plan_active);
    }

    public function test_a_rejected_provider_who_edits_their_profile_goes_back_to_pending(): void
    {
        $mentor = $this->user('retry@example.com');
        $profile = $this->profile($mentor, 'rejected', ['rejection_reason' => 'Missing degree', 'is_listed' => false]);

        $this->actingAs($mentor)->putJson('/api/v1/mentor/profile', ['degree' => 'MSc'])
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'pending');

        $profile->refresh();
        $this->assertSame('pending', $profile->verification_status);
        $this->assertNull($profile->rejection_reason);
        $this->assertSame('MSc', $profile->degree);
    }

    public function test_an_approved_provider_who_edits_their_profile_stays_approved(): void
    {
        $mentor = $this->user('steady@example.com', planActive: true);
        $this->profile($mentor, 'approved');

        $this->actingAs($mentor)->putJson('/api/v1/mentor/profile', ['degree' => 'PhD'])
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'approved')
            ->assertJsonPath('data.is_listed', true);
    }

    public function test_grandfathering_switches_on_every_already_approved_provider(): void
    {
        $approved = $this->user('legacy@example.com');
        $this->profile($approved, 'approved');
        $pending = $this->user('waiting@example.com');
        $this->profile($pending, 'pending');
        $alreadyOn = $this->user('already@example.com', planActive: true);
        $this->profile($alreadyOn, 'approved');

        $this->assertSame(1, ProviderAccess::grandfatherApprovedProviders());

        $this->assertTrue($approved->fresh()->provider_plan_active);
        $this->assertNotNull($approved->fresh()->provider_plan_activated_at);
        $this->assertFalse($pending->fresh()->provider_plan_active);
        $this->assertTrue($alreadyOn->fresh()->provider_plan_active);
    }
}
