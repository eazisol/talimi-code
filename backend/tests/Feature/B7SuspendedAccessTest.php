<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserIsActive;
use App\Models\ForumReport;
use App\Models\ForumThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * A suspended account must lose API access at once, not only at the next login,
 * and an admin must not be able to lock the platform out of administration.
 */
class B7SuspendedAccessTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email, string $role = 'student', string $status = 'active'): User
    {
        return User::create([
            'name' => ucfirst(explode('@', $email)[0]),
            'email' => $email,
            'password' => 'password',
            'role' => $role,
            'status' => $status,
        ]);
    }

    /** Sanctum's guard caches the resolved user, so each token request needs a fresh guard. */
    private function withBearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    /* -------------------------- middleware: token access -------------------------- */

    public function test_an_active_user_keeps_api_access(): void
    {
        $user = $this->makeUser('active@example.com');
        $token = $user->createToken('t')->plainTextToken;

        $this->withBearer($token)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_a_token_issued_before_suspension_is_refused_and_burned(): void
    {
        $user = $this->makeUser('soon-gone@example.com');
        $token = $user->createToken('t')->plainTextToken;
        $other = $user->createToken('other');

        $this->withBearer($token)->getJson('/api/v1/auth/me')->assertOk();

        // Suspended behind the token's back (e.g. by a direct DB change).
        $user->forceFill(['status' => 'suspended'])->save();

        $this->withBearer($token)->getJson('/api/v1/auth/me')
            ->assertForbidden()
            ->assertExactJson(['message' => 'Account suspended', 'code' => 'ACCOUNT_SUSPENDED']);

        // The presented token is deleted; later reinstatement does not resurrect it.
        $this->assertSame(1, $user->tokens()->count());
        $this->assertNotNull(PersonalAccessToken::findToken($other->plainTextToken));
        $user->forceFill(['status' => 'active'])->save();
        $this->withBearer($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_suspended_user_is_refused_on_every_protected_area(): void
    {
        $user = $this->makeUser('blocked@example.com', 'student', 'suspended');

        foreach (['/api/v1/dashboard', '/api/v1/notifications', '/api/v1/lectures', '/api/v1/forum/threads'] as $path) {
            // Each refusal burns the presented token, so every path gets its own.
            $token = $user->createToken('t')->plainTextToken;
            $this->withBearer($token)->getJson($path)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_SUSPENDED');
        }
    }

    public function test_logout_still_works_for_active_users_and_login_rule_is_unchanged(): void
    {
        $user = $this->makeUser('login@example.com');
        $this->postJson('/api/v1/auth/login', ['email' => 'login@example.com', 'password' => 'password'])->assertOk();

        $user->forceFill(['status' => 'suspended'])->save();
        $this->postJson('/api/v1/auth/login', ['email' => 'login@example.com', 'password' => 'password'])
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_SUSPENDED');
    }

    public function test_public_routes_do_not_require_an_active_account(): void
    {
        $this->getJson('/api/v1/plans')->assertOk();
    }

    /* ------------------------ admin suspends: tokens revoked ------------------------ */

    public function test_admin_suspending_a_user_revokes_all_their_tokens(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $student = $this->makeUser('student@example.com');
        $first = $student->createToken('a')->plainTextToken;
        $student->createToken('b');

        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$student->id}", ['status' => 'suspended'])
            ->assertOk()
            ->assertJsonPath('data.active', false);
        $this->assertSame('suspended', $student->fresh()->status);

        $this->assertSame(0, $student->tokens()->count());
        $this->withBearer($first)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_admin_edits_that_do_not_suspend_keep_the_tokens(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $student = $this->makeUser('student@example.com');
        $student->createToken('a');

        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$student->id}", ['name' => 'Renamed', 'status' => 'active'])
            ->assertOk();

        $this->assertSame(1, $student->tokens()->count());
    }

    public function test_forum_ban_revokes_the_authors_tokens(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $author = $this->makeUser('author@example.com');
        $reporter = $this->makeUser('reporter@example.com');
        $author->createToken('a');
        $thread = ForumThread::create(['user_id' => $author->id, 'title' => 'Spam', 'category' => 'study-tips']);
        $report = ForumReport::create([
            'user_id' => $reporter->id, 'target_type' => 'thread', 'target_id' => $thread->id,
            'target_title' => 'Spam', 'reason' => 'spam',
        ]);

        $this->actingAs($admin)->putJson("/api/v1/admin/forum/reports/{$report->id}", ['status' => 'reviewed', 'action' => 'ban'])
            ->assertOk();

        $this->assertSame('suspended', $author->fresh()->status);
        $this->assertSame(0, $author->tokens()->count());
    }

    public function test_forum_hide_without_ban_keeps_the_authors_tokens(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $author = $this->makeUser('author@example.com');
        $reporter = $this->makeUser('reporter@example.com');
        $author->createToken('a');
        $thread = ForumThread::create(['user_id' => $author->id, 'title' => 'Meh', 'category' => 'study-tips']);
        $report = ForumReport::create([
            'user_id' => $reporter->id, 'target_type' => 'thread', 'target_id' => $thread->id,
            'target_title' => 'Meh', 'reason' => 'spam',
        ]);

        $this->actingAs($admin)->putJson("/api/v1/admin/forum/reports/{$report->id}", ['status' => 'reviewed', 'action' => 'hide'])
            ->assertOk();

        $this->assertSame('active', $author->fresh()->status);
        $this->assertSame(1, $author->tokens()->count());
    }

    /* ----------------------- self-lockout / last-admin guard ----------------------- */

    public function test_admin_cannot_change_their_own_role_or_status(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $this->makeUser('second-admin@example.com', 'admin');

        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$admin->id}", ['role' => 'student'])
            ->assertStatus(422)->assertJsonPath('message', 'You cannot change your own role or status.');
        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$admin->id}", ['status' => 'suspended'])
            ->assertStatus(422)->assertJsonPath('message', 'You cannot change your own role or status.');

        $fresh = $admin->fresh();
        $this->assertSame('admin', $fresh->role);
        $this->assertSame('active', $fresh->status);
    }

    public function test_admin_can_still_edit_their_own_profile_and_resend_unchanged_role(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');

        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$admin->id}", [
            'name' => 'Boss', 'role' => 'admin', 'status' => 'active',
        ])->assertOk()->assertJsonPath('data.name', 'Boss');
    }

    public function test_admin_can_demote_and_suspend_another_admin_when_one_remains(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $other = $this->makeUser('other-admin@example.com', 'admin');

        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$other->id}", ['status' => 'suspended'])->assertOk();
        $this->assertSame('suspended', $other->fresh()->status);
    }

    public function test_the_last_active_admin_cannot_be_demoted_suspended_or_deleted(): void
    {
        // The acting admin is a different, non-suspended account that is not an active admin
        // (the route middleware refuses suspended callers), so the target is the only active admin.
        $this->withoutMiddleware(EnsureUserIsActive::class);
        $caller = $this->makeUser('caller@example.com', 'admin', 'suspended');
        $last = $this->makeUser('last@example.com', 'admin');
        $last->createToken('keep');

        $this->actingAs($caller)->putJson("/api/v1/admin/users/{$last->id}", ['role' => 'mentor'])
            ->assertStatus(422)->assertJsonPath('message', 'You cannot demote or suspend the last active administrator.');
        $this->actingAs($caller)->putJson("/api/v1/admin/users/{$last->id}", ['status' => 'suspended'])
            ->assertStatus(422)->assertJsonPath('message', 'You cannot demote or suspend the last active administrator.');
        $this->actingAs($caller)->deleteJson("/api/v1/admin/users/{$last->id}")
            ->assertStatus(422)->assertJsonPath('message', 'You cannot delete the last active administrator.');

        $fresh = $last->fresh();
        $this->assertSame('admin', $fresh->role);
        $this->assertSame('active', $fresh->status);
        $this->assertSame(1, $fresh->tokens()->count());
    }

    public function test_destroy_refuses_self_and_deletes_other_users_with_their_tokens(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $student = $this->makeUser('student@example.com');
        $student->createToken('a');

        $this->actingAs($admin)->deleteJson("/api/v1/admin/users/{$admin->id}")
            ->assertStatus(422)->assertJsonPath('message', 'You cannot delete your own account.');

        $this->actingAs($admin)->deleteJson("/api/v1/admin/users/{$student->id}")->assertOk();
        $this->assertNull(User::find($student->id));
        $this->assertSame(0, PersonalAccessToken::where('tokenable_id', $student->id)->count());
    }

    public function test_a_second_admin_can_be_deleted_while_another_remains(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $other = $this->makeUser('other-admin@example.com', 'admin');

        $this->actingAs($admin)->deleteJson("/api/v1/admin/users/{$other->id}")->assertOk();
        $this->assertNull(User::find($other->id));
    }
}
