<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * Account deactivation (#5, client decision 2026-11-27): the person locks their OWN account. Nothing is deleted or
 * anonymised. It needs confirmation + recent authentication, ends every session, blocks protected access and hides
 * providers. Only an administrator can reactivate.
 */
class AccountDeactivationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email = 'deact@example.com', string $role = 'student'): User
    {
        return User::create([
            'name' => 'Real Name', 'email' => $email, 'password' => 'password123', 'role' => $role, 'phone' => '972501234567',
            'bio' => 'about me', 'country' => 'IL', 'avatar_path' => 'avatars/me.png',
        ]);
    }

    public function test_it_needs_confirmation_and_the_current_password(): void
    {
        $user = $this->user();
        $token = $user->createToken('t')->plainTextToken;
        $h = ['Authorization' => 'Bearer '.$token];

        $this->postJson('/api/v1/profile/deactivate', [], $h)->assertStatus(422);
        $this->postJson('/api/v1/profile/deactivate', ['password' => 'password123'], $h)->assertStatus(422);
        $this->postJson('/api/v1/profile/deactivate', ['confirm' => true, 'password' => 'wrong'], $h)->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_PASSWORD');
        $this->postJson('/api/v1/profile/deactivate', ['confirm' => true], $h)->assertStatus(422);

        $this->assertSame('active', $user->fresh()->status);
        $this->assertSame(1, PersonalAccessToken::where('tokenable_id', $user->id)->count());
    }

    public function test_the_old_delete_endpoint_is_gone(): void
    {
        $user = $this->user('gone@example.com');
        $this->actingAs($user)->deleteJson('/api/v1/profile')->assertStatus(405);
        $this->assertSame('active', $user->fresh()->status);
    }

    public function test_it_deactivates_keeps_all_data_and_revokes_every_session(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('avatars/me.png', 'a');
        $user = $this->user();
        $token = $user->createToken('t')->plainTextToken;
        $user->createToken('other-device');

        $this->postJson('/api/v1/profile/deactivate', ['confirm' => true, 'password' => 'password123'], ['Authorization' => 'Bearer '.$token])
            ->assertOk();

        $fresh = $user->fresh();
        $this->assertSame('deactivated', $fresh->status);
        $this->assertSame('Real Name', $fresh->name);
        $this->assertSame('deact@example.com', $fresh->email);
        $this->assertSame('972501234567', $fresh->phone);
        $this->assertSame('about me', $fresh->bio);
        $this->assertSame('avatars/me.png', $fresh->avatar_path);
        $this->assertTrue(Storage::disk('private')->exists('avatars/me.png'), 'uploaded files are preserved');
        $this->assertSame(0, PersonalAccessToken::where('tokenable_id', $user->id)->count());
    }

    public function test_a_deactivated_account_cannot_sign_in_or_use_the_api_and_says_why(): void
    {
        $user = $this->user();
        $token = $user->createToken('t')->plainTextToken;
        $user->forceFill(['status' => 'deactivated'])->save();

        $this->postJson('/api/v1/auth/login', ['email' => 'deact@example.com', 'password' => 'password123'])
            ->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_DEACTIVATED');
        $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer '.$token])
            ->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_DEACTIVATED');
        $this->assertSame(0, PersonalAccessToken::where('tokenable_id', $user->id)->count());
    }

    public function test_a_deactivated_provider_is_not_listed_and_only_an_admin_can_bring_the_account_back(): void
    {
        $mentor = $this->user('prov@example.com', 'mentor');
        $mentor->forceFill(['provider_plan_active' => true])->save();
        $profile = MentorProfile::create([
            'user_id' => $mentor->id, 'slug' => 'prov-one', 'headline' => 'H', 'bio' => 'B', 'verification_status' => 'approved', 'is_listed' => true,
        ]);
        $this->assertTrue($profile->fresh()->isPubliclyVisible());
        $this->assertSame(1, MentorProfile::publiclyVisible()->count());

        $mentor->forceFill(['status' => 'deactivated'])->save();

        $this->assertFalse($profile->fresh()->isPubliclyVisible());
        $this->assertSame(0, MentorProfile::publiclyVisible()->count());
        $this->getJson('/api/v1/mentors/prov-one')->assertNotFound();

        $admin = User::create(['name' => 'Admin', 'email' => 'adm@example.com', 'password' => 'password123', 'role' => 'admin']);
        $this->actingAs($admin)->putJson('/api/v1/admin/users/'.$mentor->id, ['status' => 'active'])->assertOk();
        $this->assertTrue($profile->fresh()->isPubliclyVisible());
    }

    public function test_a_google_only_account_needs_a_session_started_in_the_last_ten_minutes(): void
    {
        $user = $this->user('g@example.com');
        $user->forceFill(['google_id' => 'g-1'])->save();
        $token = $user->createToken('t');
        $h = ['Authorization' => 'Bearer '.$token->plainTextToken];

        $token->accessToken->forceFill(['created_at' => now()->subMinutes(30)])->save();
        $this->postJson('/api/v1/profile/deactivate', ['confirm' => true], $h)->assertStatus(422)->assertJsonPath('code', 'RECENT_LOGIN_REQUIRED');

        $token->accessToken->forceFill(['created_at' => now()->subMinutes(2)])->save();
        $this->app['auth']->forgetGuards(); // the guard caches the token it resolved for the previous request
        $this->postJson('/api/v1/profile/deactivate', ['confirm' => true], $h)->assertOk();
        $this->assertSame('deactivated', $user->fresh()->status);
    }

    public function test_the_data_export_still_works_for_an_active_account(): void
    {
        $user = $this->user('exp@example.com');
        $this->actingAs($user)->get('/api/v1/profile/export')->assertOk();
    }
}
