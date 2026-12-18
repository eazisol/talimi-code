<?php

namespace Tests\Feature;

use App\Models\ImpersonationLog;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class ImpersonationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['ok' => true])]);

        // /auth/me reads currentPlan() without a null guard, so the free plan
        // has to exist exactly as it does in a real deployment.
        Plan::create([
            'code' => 'free',
            'name' => 'Free',
            'price_cents' => 0,
            'interval' => 'monthly',
            'features' => ['uploads_per_month' => 3],
        ]);
    }

    private function makeUser(string $role = 'student', array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => 'Test '.$role,
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => bcrypt('password'),
            'role' => $role,
        ], $attributes));
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('auth_token')->plainTextToken;
    }

    private function asToken(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * Sanctum's stateful middleware keeps the session user across test requests,
     * which would silently shadow the bearer token we are trying to exercise.
     */
    private function api(string $token): self
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($this->asToken($token));
    }

    /** Start impersonating and return the bearer token for the target user. */
    private function startImpersonating(User $admin, User $target): string
    {
        return $this->api($this->tokenFor($admin))
            ->postJson("/api/v1/admin/users/{$target->id}/impersonate")
            ->assertOk()
            ->json('token');
    }

    /* --------------------------------- Access -------------------------------- */

    public function test_only_admins_can_impersonate(): void
    {
        $target = $this->makeUser();

        foreach (['student', 'mentor'] as $role) {
            $this->api($this->tokenFor($this->makeUser($role)))
                ->postJson("/api/v1/admin/users/{$target->id}/impersonate")
                ->assertForbidden();
        }

        $this->assertSame(0, ImpersonationLog::count());
    }

    public function test_guests_cannot_impersonate(): void
    {
        $target = $this->makeUser();

        $this->postJson("/api/v1/admin/users/{$target->id}/impersonate")->assertUnauthorized();
    }

    public function test_admins_cannot_be_impersonated(): void
    {
        $admin = $this->makeUser('admin');
        $otherAdmin = $this->makeUser('admin');

        $this->api($this->tokenFor($admin))
            ->postJson("/api/v1/admin/users/{$otherAdmin->id}/impersonate")
            ->assertForbidden();

        $this->assertSame(0, ImpersonationLog::count());
    }

    public function test_an_admin_cannot_impersonate_themselves(): void
    {
        $admin = $this->makeUser('admin');

        // The self check fires before the role check, so this is a 422.
        $this->api($this->tokenFor($admin))
            ->postJson("/api/v1/admin/users/{$admin->id}/impersonate")
            ->assertStatus(422);
    }

    public function test_a_suspended_account_cannot_be_impersonated(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser('student', ['status' => 'suspended']);

        $this->api($this->tokenFor($admin))
            ->postJson("/api/v1/admin/users/{$target->id}/impersonate")
            ->assertStatus(422);
    }

    public function test_impersonation_cannot_be_chained(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser();
        $another = $this->makeUser();
        $token = $this->startImpersonating($admin, $target);

        // The impersonated student is not an admin, so this is refused anyway;
        // the guard also stops a hypothetical admin target from chaining.
        $this->api($token)
            ->postJson("/api/v1/admin/users/{$another->id}/impersonate")
            ->assertForbidden();
    }

    /* -------------------------------- Behaviour ------------------------------- */

    public function test_an_admin_can_impersonate_a_user(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser();

        $response = $this->api($this->tokenFor($admin))
            ->postJson("/api/v1/admin/users/{$target->id}/impersonate", ['reason' => 'Cannot upload'])
            ->assertOk();

        $this->assertNotEmpty($response->json('token'));
        $this->assertSame($target->id, $response->json('user.id'));
        $this->assertSame($admin->name, $response->json('impersonation.by.name'));
    }

    public function test_the_token_authenticates_as_the_target_user(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser();
        $token = $this->startImpersonating($admin, $target);

        $me = $this->api($token)->getJson('/api/v1/auth/me')->assertOk();

        $this->assertSame($target->id, $me->json('user.id'));
        $this->assertSame($admin->id, $me->json('impersonation.by.id'), 'The banner needs to know who is driving.');
    }

    public function test_a_normal_login_is_not_flagged_as_impersonation(): void
    {
        $user = $this->makeUser();
        $token = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk()->json('token');

        $this->api($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('impersonation', null);
    }

    public function test_the_token_expires(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser();
        $token = $this->startImpersonating($admin, $target);

        $this->assertNotNull(PersonalAccessToken::findToken($token)->expires_at);

        $this->travel(61)->minutes();
        $this->api($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    /* --------------------------- Takeover prevention -------------------------- */

    public function test_an_impersonator_cannot_change_the_password(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser();
        $token = $this->startImpersonating($admin, $target);

        $this->api($token)
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'password',
                'password' => 'hijacked-password',
                'password_confirmation' => 'hijacked-password',
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 'IMPERSONATION_FORBIDDEN');

        $this->assertTrue(
            Hash::check('password', $target->fresh()->password),
            'The password must be untouched.',
        );
    }

    public function test_an_impersonator_cannot_deactivate_the_account(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser();
        $token = $this->startImpersonating($admin, $target);

        $this->api($token)
            ->postJson('/api/v1/profile/deactivate', ['confirm' => true, 'password' => 'password'])
            ->assertForbidden();

        $this->assertSame('active', $target->fresh()->status);
    }

    public function test_an_impersonator_cannot_spend_the_users_money(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser();
        $token = $this->startImpersonating($admin, $target);

        $this->api($token)
            ->postJson('/api/v1/checkout', ['plan_id' => 1])
            ->assertForbidden()
            ->assertJsonPath('code', 'IMPERSONATION_FORBIDDEN');
    }

    public function test_a_real_user_can_still_change_their_own_password(): void
    {
        $user = $this->makeUser();

        $this->api($this->tokenFor($user))
            ->putJson('/api/v1/profile/password', [
                'current_password' => 'password',
                'password' => 'a-new-password',
                'password_confirmation' => 'a-new-password',
            ])
            ->assertOk();
    }

    /* ----------------------------------- Stop --------------------------------- */

    public function test_stopping_returns_the_admin_to_their_own_account(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser();
        $token = $this->startImpersonating($admin, $target);

        $response = $this->api($token)
            ->postJson('/api/v1/auth/stop-impersonating')
            ->assertOk();

        $this->assertSame($admin->id, $response->json('user.id'));

        $adminToken = $response->json('token');
        $this->api($adminToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.id', $admin->id)
            ->assertJsonPath('impersonation', null);
    }

    public function test_the_impersonation_token_dies_on_stop(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser();
        $token = $this->startImpersonating($admin, $target);

        $this->api($token)->postJson('/api/v1/auth/stop-impersonating')->assertOk();

        $this->api($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_stopping_fails_if_the_admin_was_demoted_mid_session(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser();
        $token = $this->startImpersonating($admin, $target);

        $admin->update(['role' => 'student']);

        $this->api($token)->postJson('/api/v1/auth/stop-impersonating')->assertForbidden();
    }

    public function test_stopping_fails_if_the_admin_was_suspended_mid_session(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser();
        $token = $this->startImpersonating($admin, $target);

        $admin->update(['status' => 'suspended']);

        $this->api($token)->postJson('/api/v1/auth/stop-impersonating')->assertForbidden();
    }

    public function test_a_normal_session_cannot_call_stop(): void
    {
        $this->api($this->tokenFor($this->makeUser()))
            ->postJson('/api/v1/auth/stop-impersonating')
            ->assertStatus(400);
    }

    /* ---------------------------------- Audit --------------------------------- */

    public function test_every_session_is_recorded(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser();

        $token = $this->api($this->tokenFor($admin))
            ->postJson("/api/v1/admin/users/{$target->id}/impersonate", ['reason' => 'Support ticket 42'])
            ->json('token');

        $log = ImpersonationLog::first();
        $this->assertSame($admin->id, $log->admin_id);
        $this->assertSame($target->id, $log->user_id);
        $this->assertSame('Support ticket 42', $log->reason);
        $this->assertNotNull($log->started_at);
        $this->assertNull($log->ended_at);

        $this->api($token)->postJson('/api/v1/auth/stop-impersonating')->assertOk();
        $this->assertNotNull($log->fresh()->ended_at, 'Stopping must close the audit record.');
    }

    public function test_only_admins_can_read_the_audit_log(): void
    {
        $this->api($this->tokenFor($this->makeUser()))
            ->getJson('/api/v1/admin/impersonation-logs')->assertForbidden();
        $this->api($this->tokenFor($this->makeUser('admin')))
            ->getJson('/api/v1/admin/impersonation-logs')->assertOk();
    }
}
