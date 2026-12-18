<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\ImpersonationLog;
use App\Models\MentorProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** QA B-36 (approval checklist + plan activation), B-37 (suspension reason and end date), B-38 (support access is visible). */
class AdminModerationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create(['name' => 'Ada Admin', 'email' => 'ada@example.test', 'password' => 'password', 'role' => 'admin']);
    }

    private function student(string $email = 'stu@example.test'): User
    {
        return User::create(['name' => 'Sam Student', 'email' => $email, 'password' => 'password', 'role' => 'student']);
    }

    public function test_suspension_stores_reason_and_end_date_and_ends_by_itself(): void
    {
        $admin = $this->admin();
        $student = $this->student();
        $until = now()->addDays(3)->toIso8601String();

        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$student->id}", [
            'status' => 'suspended', 'suspension_reason' => 'Repeated spam in the forum', 'suspended_until' => $until,
        ])->assertOk()->assertJsonPath('data.suspension_reason', 'Repeated spam in the forum');

        $student->refresh();
        $this->assertSame('suspended', $student->status);
        $this->assertNotNull($student->suspended_until);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'user.suspended', 'subject_id' => $student->id]);

        // Still inside the period: cannot sign in.
        $this->postJson('/api/v1/auth/login', ['email' => $student->email, 'password' => 'password'])->assertStatus(403);

        // After the end date the account comes back on its own.
        $this->travel(4)->days();
        $this->postJson('/api/v1/auth/login', ['email' => $student->email, 'password' => 'password'])->assertOk();
        $student->refresh();
        $this->assertSame('active', $student->status);
        $this->assertNull($student->suspension_reason);
    }

    public function test_suspension_without_an_end_date_stays_until_an_admin_lifts_it(): void
    {
        $admin = $this->admin();
        $student = $this->student();
        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$student->id}", ['status' => 'suspended', 'suspension_reason' => 'Fraud review'])->assertOk();

        $this->travel(400)->days();
        $this->postJson('/api/v1/auth/login', ['email' => $student->email, 'password' => 'password'])->assertStatus(403);

        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$student->id}", ['status' => 'active'])->assertOk()->assertJsonPath('data.suspension_reason', null);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'user.reinstated', 'subject_id' => $student->id]);
    }

    public function test_a_past_end_date_is_rejected(): void
    {
        $admin = $this->admin();
        $student = $this->student();
        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$student->id}", [
            'status' => 'suspended', 'suspended_until' => now()->subDay()->toIso8601String(),
        ])->assertUnprocessable();
    }

    public function test_approval_records_the_checklist_and_can_activate_the_provider_plan(): void
    {
        $admin = $this->admin();
        $provider = User::create(['name' => 'Pat Provider', 'email' => 'pat@example.test', 'password' => 'password', 'role' => 'mentor']);
        $profile = MentorProfile::create([
            'user_id' => $provider->id, 'slug' => 'pat-provider', 'profession' => 'Tutor', 'field' => 'Math',
            'verification_status' => 'pending', 'certificate_path' => 'certs/x.pdf',
        ]);

        $this->actingAs($admin)->postJson("/api/v1/admin/mentors/{$profile->id}/approve", [
            'checklist' => ['certificate_checked', 'identity_checked'], 'note' => 'Degree verified', 'activate_plan' => true,
        ])->assertOk();

        $this->assertTrue((bool) $provider->fresh()->provider_plan_active);
        $log = AdminAuditLog::where('action', 'provider.approved')->firstOrFail();
        $this->assertSame(['certificate_checked', 'identity_checked'], $log->after['checklist']);
        $this->assertTrue($log->after['plan_activated']);
    }

    public function test_approval_without_the_new_fields_still_works_and_leaves_the_plan_off(): void
    {
        $admin = $this->admin();
        $provider = User::create(['name' => 'Pia Provider', 'email' => 'pia@example.test', 'password' => 'password', 'role' => 'mentor']);
        $profile = MentorProfile::create([
            'user_id' => $provider->id, 'slug' => 'pia-provider', 'profession' => 'Tutor', 'field' => 'Math',
            'verification_status' => 'pending', 'certificate_path' => 'certs/y.pdf',
        ]);

        $this->actingAs($admin)->postJson("/api/v1/admin/mentors/{$profile->id}/approve")->assertOk();
        $this->assertFalse((bool) $provider->fresh()->provider_plan_active);
    }

    public function test_support_access_is_visible_to_the_user_without_naming_the_administrator(): void
    {
        $admin = $this->admin();
        $student = $this->student();

        $this->actingAs($admin)->postJson("/api/v1/admin/users/{$student->id}/impersonate", ['reason' => 'Help with upload'])->assertOk();

        $this->assertDatabaseHas('notifications', ['user_id' => $student->id, 'type' => 'account.support_access']);
        $this->assertSame(1, ImpersonationLog::where('user_id', $student->id)->count());

        $this->app['auth']->forgetGuards();
        $res = $this->actingAs($student)->getJson('/api/v1/profile/security-log')->assertOk();
        $res->assertJsonPath('data.0.type', 'support_access')->assertJsonPath('data.0.reason', 'Help with upload');
        $this->assertStringNotContainsString('Ada', $res->getContent());

        // Another user never sees it.
        $other = $this->student('other@example.test');
        $this->actingAs($other)->getJson('/api/v1/profile/security-log')->assertOk()->assertJsonCount(0, 'data');
    }
}
