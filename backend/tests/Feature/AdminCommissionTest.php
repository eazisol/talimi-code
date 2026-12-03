<?php

namespace Tests\Feature;

use App\Models\CommissionSetting;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminCommissionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
    }

    public function test_default_is_the_preexisting_fifteen_percent_until_an_admin_saves_a_setting(): void
    {
        $r = $this->actingAs($this->admin())->getJson('/api/v1/admin/commission')->assertOk();
        $r->assertJsonPath('data.source', 'default')->assertJsonPath('data.active.model', 'percentage')->assertJsonPath('data.active.percentage_rate', 0.05);
    }

    public function test_admin_sets_a_fixed_fee_with_audit_history_and_validation(): void
    {
        $a = $this->admin();
        $this->actingAs($a)->putJson('/api/v1/admin/commission', ['model' => 'fixed', 'fixed_fee_cents' => 500])->assertStatus(422); // confirm missing
        $this->actingAs($a)->putJson('/api/v1/admin/commission', ['model' => 'fixed', 'confirm' => true])->assertStatus(422);
        $this->actingAs($a)->putJson('/api/v1/admin/commission', ['model' => 'percentage', 'percentage_rate' => 0.9, 'confirm' => true])->assertStatus(422);
        $this->actingAs($a)->putJson('/api/v1/admin/commission', ['model' => 'bogus', 'confirm' => true])->assertStatus(422);

        $this->actingAs($a)->putJson('/api/v1/admin/commission', ['model' => 'fixed', 'fixed_fee_cents' => 500, 'note' => 'pilot', 'confirm' => true])
            ->assertCreated()->assertJsonPath('data.active.model', 'fixed');
        $this->actingAs($a)->putJson('/api/v1/admin/commission', ['model' => 'percentage', 'percentage_rate' => 0.05, 'confirm' => true])->assertCreated();

        $show = $this->actingAs($a)->getJson('/api/v1/admin/commission')->assertJsonPath('data.source', 'admin')->assertJsonPath('data.active.percentage_rate', 0.05);
        $this->assertCount(2, $show->json('data.history'));
        $this->assertSame('A', $show->json('data.history.0.changed_by'));
        $this->assertSame(2, CommissionSetting::count());
    }

    public function test_non_admins_are_refused(): void
    {
        $s = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password']);
        $this->actingAs($s)->getJson('/api/v1/admin/commission')->assertForbidden();
        $this->actingAs($s)->putJson('/api/v1/admin/commission', ['model' => 'fixed', 'fixed_fee_cents' => 1, 'confirm' => true])->assertForbidden();
    }

    public function test_provider_earnings_follow_the_active_setting(): void
    {
        $m = User::create(['name' => 'M', 'email' => 'm@example.com', 'password' => 'password', 'role' => 'mentor']);
        $m->forceFill(['provider_plan_active' => true, 'status' => 'active'])->save();
        $s = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password']);
        $p = MentorProfile::create(['user_id' => $m->id, 'slug' => 'm-c', 'profession' => 'Tutor', 'field' => 'Math', 'verification_status' => 'approved', 'is_listed' => true]);
        MentorSession::create(['mentor_profile_id' => $p->id, 'mentor_id' => $m->id, 'student_id' => $s->id, 'type' => 'zoom', 'status' => 'completed',
            'scheduled_at' => now()->subDay(), 'duration_minutes' => 30, 'timezone' => 'Asia/Jerusalem', 'price_cents' => 10000, 'payment_status' => 'paid']);

        $before = $this->actingAs($m)->getJson('/api/v1/mentor/earnings/summary')->assertOk();
        $this->assertEquals(95.0, $before->json('data.lifetime')); // default 5 %: 10000 - 500

        CommissionSetting::create(['model' => 'fixed', 'percentage_rate' => 0.15, 'fixed_fee_cents' => 1500, 'currency' => 'ILS']);
        $after = $this->actingAs($m)->getJson('/api/v1/mentor/earnings/summary')->assertOk();
        $this->assertEquals(85.0, $after->json('data.lifetime')); // fixed 15.00
    }

    public function test_an_older_saved_percentage_does_not_silently_override_the_confirmed_five_percent(): void
    {
        CommissionSetting::create(['model' => 'percentage', 'percentage_rate' => 0.15, 'fixed_fee_cents' => 0, 'currency' => 'ILS', 'note' => 'old']);
        $this->assertSame(0.15, \App\Services\CommissionCalculator::fromConfig()->describe()['percentage_rate']);

        $this->assertTrue(\App\Support\CommissionPolicy::apply());
        $this->assertSame(0.05, \App\Services\CommissionCalculator::fromConfig()->describe()['percentage_rate']);
        $this->assertSame(2, CommissionSetting::count());           // history kept, nothing edited or deleted
        $this->assertSame(0.15, (float) CommissionSetting::first()->percentage_rate);
        $this->assertStringContainsString('5 %', CommissionSetting::active()->note);
        $this->assertFalse(\App\Support\CommissionPolicy::apply()); // idempotent

        $a = $this->admin();
        $this->actingAs($a)->getJson('/api/v1/admin/commission')->assertOk()->assertJsonPath('data.differs_from_confirmed_policy', false);
    }

    public function test_an_explicit_fixed_fee_is_kept_but_flagged_as_differing_from_the_policy(): void
    {
        CommissionSetting::create(['model' => 'fixed', 'percentage_rate' => 0.15, 'fixed_fee_cents' => 500, 'currency' => 'ILS']);
        $this->assertFalse(\App\Support\CommissionPolicy::apply());
        $this->assertSame('fixed', \App\Services\CommissionCalculator::fromConfig()->model());
        $this->actingAs($this->admin())->getJson('/api/v1/admin/commission')->assertJsonPath('data.differs_from_confirmed_policy', true);
    }
}
