<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPlanManagementTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
    }

    private function seedPlans(): void
    {
        $this->seed(\Database\Seeders\PlanSeeder::class);
    }

    public function test_only_admins_manage_plans(): void
    {
        $s = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password', 'role' => 'student']);
        $this->actingAs($s)->getJson('/api/v1/admin/plans')->assertForbidden();
        $this->actingAs($s)->postJson('/api/v1/admin/plans', ['code' => 'x', 'name' => 'X'])->assertForbidden();
    }

    public function test_a_new_plan_starts_as_draft_hidden_from_the_public_and_not_purchasable(): void
    {
        $this->seedPlans();
        $admin = $this->admin();
        $r = $this->actingAs($admin)->postJson('/api/v1/admin/plans', [
            'code' => 'premium', 'name' => 'Premium', 'features' => ['uploads_per_week' => 10, 'max_lecture_minutes' => 120],
            'translations' => ['ar' => ['name' => 'بريميوم'], 'he' => ['name' => 'פרימיום']], 'trial_days' => 0,
        ])->assertCreated()->assertJsonPath('data.status', 'draft');
        $id = $r->json('data.id');
        $this->assertNotContains('premium', collect($this->getJson('/api/v1/plans')->json('data'))->pluck('code')->all());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'plan.create']);
        $this->assertSame(10, Plan::find($id)->features['uploads_per_week']);
    }

    public function test_a_paid_plan_needs_every_currency_price_before_activation_and_then_appears_publicly(): void
    {
        $this->seedPlans();
        $admin = $this->admin();
        $id = $this->actingAs($admin)->postJson('/api/v1/admin/plans', ['code' => 'premium', 'name' => 'Premium', 'prices' => ['USD' => ['month' => 1500, 'year' => 14400]]])->assertCreated()->json('data.id');
        $this->actingAs($admin)->postJson("/api/v1/admin/plans/$id/status", ['status' => 'active'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->actingAs($admin)->putJson("/api/v1/admin/plans/$id", ['prices' => ['USD' => ['month' => 1500, 'year' => 14400], 'ILS' => ['month' => 5500, 'year' => 52800]], 'annual_discount_percent' => 20])->assertOk();
        $this->actingAs($admin)->postJson("/api/v1/admin/plans/$id/status", ['status' => 'active'])->assertOk()->assertJsonPath('data.status', 'active');
        $pub = collect($this->getJson('/api/v1/plans')->json('data'))->firstWhere('code', 'premium');
        $this->assertSame(5500, $pub['prices']['ILS']['month']);
        $this->assertEquals(20, $pub['annual_discount_percent']);
        $this->actingAs($admin)->putJson("/api/v1/admin/plans/$id", ['prices' => ['EUR' => ['month' => 1]]])->assertStatus(422);
    }

    public function test_free_plan_cannot_be_disabled_and_editing_a_plan_never_rewrites_subscriptions(): void
    {
        $this->seedPlans();
        $admin = $this->admin();
        $free = Plan::where('code', 'free')->first();
        $this->actingAs($admin)->postJson("/api/v1/admin/plans/{$free->id}/status", ['status' => 'archived'])->assertStatus(422);

        $student = Plan::where('code', 'student')->first();
        $u = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password', 'role' => 'student']);
        $sub = Subscription::create(['user_id' => $u->id, 'plan_id' => $student->id, 'status' => 'active', 'started_at' => now(), 'ends_at' => now()->addDays(20)]);
        $this->actingAs($admin)->putJson("/api/v1/admin/plans/{$student->id}", ['name' => 'Student Plus', 'features' => ['uploads_per_month' => 99]])->assertOk();
        $this->assertSame($student->id, $sub->fresh()->plan_id);
        $this->assertSame(99, $student->fresh()->features['uploads_per_month']);
        $this->assertSame(5000, $student->fresh()->features['storage_mb'], 'limits not sent are kept');
    }

    public function test_duplicate_creates_a_draft_copy_and_archived_plans_cannot_be_bought(): void
    {
        $this->seedPlans();
        $admin = $this->admin();
        $student = Plan::where('code', 'student')->first();
        $copy = $this->actingAs($admin)->postJson("/api/v1/admin/plans/{$student->id}/duplicate")->assertCreated()->assertJsonPath('data.status', 'draft')->json('data');
        $this->assertSame('student-copy', $copy['code']);
        $this->actingAs($admin)->postJson("/api/v1/admin/plans/{$student->id}/status", ['status' => 'archived'])->assertOk();
        $u = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password', 'role' => 'student']);
        $this->actingAs($u)->postJson('/api/v1/checkout', ['plan_id' => $student->id])->assertStatus(404);
    }

    public function test_premium_draft_command_is_idempotent_and_never_prices_or_publishes(): void
    {
        $this->seedPlans();
        $this->artisan('plans:ensure-premium-draft')->assertSuccessful();
        $this->artisan('plans:ensure-premium-draft')->assertSuccessful();
        $this->assertSame(1, Plan::where('code', 'premium')->count());
        $p = Plan::where('code', 'premium')->first();
        $this->assertSame('draft', $p->status);
        $this->assertEmpty($p->prices);
        $this->assertSame(0, $p->price_cents);
    }
}
