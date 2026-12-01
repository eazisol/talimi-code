<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** QA C-07: the admin "Subscription" change used to say Saved without saving anything. */
class AdminPlanChangeTest extends TestCase
{
    use RefreshDatabase;

    private function plans(): void
    {
        foreach ([['free', 'Free', 0], ['student', 'Student', 2000]] as [$code, $name, $price]) {
            Plan::create(['code' => $code, 'name' => $name, 'price_cents' => $price, 'interval' => 'monthly', 'features' => [], 'highlights' => []]);
        }
    }

    public function test_admin_changes_a_users_plan_and_it_persists_with_an_audit_entry(): void
    {
        $this->plans();
        $admin = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
        $u = User::create(['name' => 'U', 'email' => 'u@example.com', 'password' => 'password']);

        $r = $this->actingAs($admin)->putJson("/api/v1/admin/users/{$u->id}", ['plan_code' => 'student'])->assertOk();
        $r->assertJsonPath('data.plan_code', 'student');
        $this->assertSame('student', $u->fresh()->currentPlan()->code); // survives a reload
        $log = AdminAuditLog::first();
        $this->assertSame('user.plan_changed', $log->action);
        $this->assertSame(['plan' => 'free'], $log->before);
        $this->assertSame(['plan' => 'student'], $log->after);
        $this->assertSame($admin->id, $log->admin_id);

        // same plan again writes nothing; back to free cancels the subscription
        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$u->id}", ['plan_code' => 'student'])->assertOk();
        $this->assertSame(1, AdminAuditLog::count());
        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$u->id}", ['plan_code' => 'free'])->assertOk();
        $this->assertSame('free', $u->fresh()->currentPlan()->code);
        $this->assertSame(0, Subscription::where('user_id', $u->id)->where('status', 'active')->count());
        $this->assertSame(2, AdminAuditLog::count());
    }

    public function test_unknown_plans_and_non_admins_are_refused_and_nothing_changes(): void
    {
        $this->plans();
        $admin = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
        $u = User::create(['name' => 'U', 'email' => 'u@example.com', 'password' => 'password']);
        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$u->id}", ['plan_code' => 'pro'])->assertStatus(422);
        $this->actingAs($u)->putJson("/api/v1/admin/users/{$u->id}", ['plan_code' => 'student'])->assertForbidden();
        $this->assertSame('free', $u->fresh()->currentPlan()->code);
        $this->assertSame(0, AdminAuditLog::count());
    }
}
