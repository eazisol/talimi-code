<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\MentorProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Direct student-provider messaging (#34, client decision 2026-11-27): a student may start a conversation with any
 * eligible provider (approved, listed, active account, active provider plan) without a booking. Role rules, existing-thread
 * access and the "no unrestricted cross-role messaging" boundary stay in force.
 */
class DirectMessagingPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function student(string $email = 's@example.com'): User
    {
        return User::create(['name' => 'Student', 'email' => $email, 'password' => 'password', 'role' => 'student']);
    }

    /** @return array{0: User, 1: MentorProfile} */
    private function provider(string $slug = 'prov', array $over = []): array
    {
        $user = User::create(['name' => 'Provider '.$slug, 'email' => $slug.'@example.com', 'password' => 'password', 'role' => 'mentor']);
        $user->forceFill(['provider_plan_active' => true])->save();
        $profile = MentorProfile::create(array_merge([
            'user_id' => $user->id, 'slug' => $slug, 'headline' => 'H', 'bio' => 'B', 'verification_status' => 'approved', 'is_listed' => true,
        ], $over));

        return [$user, $profile];
    }

    public function test_a_student_can_start_a_conversation_with_an_eligible_provider_without_any_booking(): void
    {
        [, $profile] = $this->provider();
        $student = $this->student();

        $this->actingAs($student)->postJson('/api/v1/conversations', ['mentor' => $profile->slug, 'body' => 'Hello'])->assertCreated();
        $this->assertSame(1, Conversation::count());
    }

    public function test_an_ineligible_provider_cannot_be_contacted(): void
    {
        $student = $this->student();
        [$pending, $pendingProfile] = $this->provider('pending', ['verification_status' => 'pending']);
        [$unlisted, $unlistedProfile] = $this->provider('unlisted', ['is_listed' => false]);
        [$noPlan, $noPlanProfile] = $this->provider('noplan');
        $noPlan->forceFill(['provider_plan_active' => false])->save();
        [$deactivated, $deactivatedProfile] = $this->provider('gone');
        $deactivated->forceFill(['status' => 'deactivated'])->save();
        [$suspended, $suspendedProfile] = $this->provider('susp');
        $suspended->forceFill(['status' => 'suspended'])->save();

        foreach ([$pendingProfile, $unlistedProfile, $noPlanProfile, $deactivatedProfile, $suspendedProfile] as $profile) {
            $this->actingAs($student)->postJson('/api/v1/conversations', ['mentor' => $profile->slug, 'body' => 'x'])->assertNotFound();
        }
        foreach ([$pending, $unlisted, $noPlan, $deactivated, $suspended] as $user) {
            $this->actingAs($student)->postJson('/api/v1/conversations', ['user_id' => $user->id, 'body' => 'x'])->assertForbidden();
        }
        $this->assertSame(0, Conversation::count());
    }

    public function test_it_is_not_unrestricted_cross_role_messaging(): void
    {
        $student = $this->student();
        $other = $this->student('o@example.com');
        [$provider] = $this->provider();
        $admin = User::create(['name' => 'Admin', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);

        // student -> student, admin -> anyone, provider -> a student they have no history with
        $this->actingAs($student)->postJson('/api/v1/conversations', ['user_id' => $other->id, 'body' => 'x'])->assertForbidden();
        $this->actingAs($admin)->postJson('/api/v1/conversations', ['user_id' => $student->id, 'body' => 'x'])->assertForbidden();
        $this->actingAs($provider)->postJson('/api/v1/conversations', ['user_id' => $student->id, 'body' => 'cold'])->assertForbidden();
        $this->assertSame(0, Conversation::count());

        // once the student wrote first, the provider may answer in that thread
        $this->actingAs($student)->postJson('/api/v1/conversations', ['user_id' => $provider->id, 'body' => 'hi'])->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->actingAs($provider)->postJson('/api/v1/conversations', ['user_id' => $student->id, 'body' => 'reply'])->assertCreated();
        $this->assertSame(1, Conversation::count());
    }

    public function test_only_the_two_participants_can_read_or_write_and_a_deactivated_counterpart_cannot_be_written_to(): void
    {
        [$provider, $profile] = $this->provider();
        $student = $this->student();
        $outsider = $this->student('x@example.com');
        $id = $this->actingAs($student)->postJson('/api/v1/conversations', ['mentor' => $profile->slug, 'body' => 'Hello'])->assertCreated()->json('data.id');

        $this->app['auth']->forgetGuards();
        $this->actingAs($outsider)->getJson("/api/v1/conversations/{$id}")->assertForbidden();
        $this->actingAs($outsider)->postJson("/api/v1/conversations/{$id}/messages", ['body' => 'intrude'])->assertForbidden();

        $provider->forceFill(['status' => 'deactivated'])->save();
        $this->app['auth']->forgetGuards();
        $this->actingAs($student)->postJson("/api/v1/conversations/{$id}/messages", ['body' => 'anyone there?'])->assertForbidden();
    }
}
