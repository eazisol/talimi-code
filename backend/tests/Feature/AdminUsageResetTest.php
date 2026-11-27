<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\UsageCounter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminUsageResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['ok' => true])]);
    }

    private function makeUser(string $role = 'student'): User
    {
        return User::create([
            'name' => 'Test '.$role,
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => 'password',
            'role' => $role,
        ]);
    }

    /** Free plan: lectures used this WEEK are slots in lecture_quota_slots; other plans keep the monthly counter. */
    private function useUploads(User $user, int $count): void
    {
        $quota = app(\App\Services\UploadQuota::class);
        if ($quota->weeklyLimit($user) === null) {
            UsageCounter::updateOrCreate(
                ['user_id' => $user->id, 'period' => now()->format('Y-m')],
                ['uploads_used' => $count],
            );

            return;
        }

        $week = $quota->weekStart()->toDateString();
        \App\Models\LectureQuotaSlot::where('user_id', $user->id)->where('week_start', $week)->delete();
        for ($slot = 1; $slot <= $count; $slot++) {
            \App\Models\LectureQuotaSlot::create(['user_id' => $user->id, 'week_start' => $week, 'slot' => $slot]);
        }
    }

    /** `plans.code` is an enum, so reuse a real code rather than inventing one. */
    private function subscribeTo(User $user, int $uploadsPerMonth): void
    {
        $plan = Plan::updateOrCreate(
            ['code' => 'student'],
            [
                'name' => 'Test plan',
                'price_cents' => 0,
                'interval' => 'monthly',
                'features' => ['uploads_per_month' => $uploadsPerMonth],
            ],
        );
        Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => 'active',
        ]);
    }

    /* --------------------------------- Access -------------------------------- */

    public function test_only_admins_can_reset_usage(): void
    {
        $student = $this->makeUser();
        $this->useUploads($student, 3);

        foreach (['student', 'mentor'] as $role) {
            $this->actingAs($this->makeUser($role))
                ->postJson("/api/v1/admin/users/{$student->id}/reset-usage")
                ->assertForbidden();
        }

        $this->assertSame(3, $student->getCurrentUsage()['uploads_used']);
    }

    public function test_guests_cannot_reset_usage(): void
    {
        $student = $this->makeUser();

        $this->postJson("/api/v1/admin/users/{$student->id}/reset-usage")->assertUnauthorized();
    }

    public function test_resetting_an_unknown_user_is_a_404(): void
    {
        $this->actingAs($this->makeUser('admin'))
            ->postJson('/api/v1/admin/users/999999/reset-usage')
            ->assertNotFound();
    }

    /* -------------------------------- Behaviour ------------------------------- */

    public function test_an_admin_can_reset_a_users_usage(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser();
        $this->useUploads($student, 3);

        $this->assertFalse($student->canUpload(), 'Precondition: the student is blocked.');

        $response = $this->actingAs($admin)
            ->postJson("/api/v1/admin/users/{$student->id}/reset-usage")
            ->assertOk();

        $this->assertSame(3, $response->json('meta.previous_uploads_used'));
        $this->assertSame(0, $response->json('data.uploads_used'));
        $this->assertSame(3, $response->json('data.uploads_remaining'));
        $this->assertTrue($student->fresh()->canUpload(), 'The student can upload again.');
    }

    public function test_only_the_current_week_is_cleared(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser();
        $this->useUploads($student, 3);
        $lastWeek = app(\App\Services\UploadQuota::class)->weekStart()->subDays(7)->toDateString();
        \App\Models\LectureQuotaSlot::create(['user_id' => $student->id, 'week_start' => $lastWeek, 'slot' => 1]);

        $this->actingAs($admin)->postJson("/api/v1/admin/users/{$student->id}/reset-usage")->assertOk();

        $this->assertSame(0, $student->fresh()->getCurrentUsage()['uploads_used']);
        $this->assertSame(1, \App\Models\LectureQuotaSlot::where('user_id', $student->id)->where('week_start', $lastWeek)->count(),
            'History must be left intact.');
    }

    public function test_resetting_a_user_who_has_not_uploaded_is_harmless(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser();

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/users/{$student->id}/reset-usage")
            ->assertOk()
            ->assertJsonPath('meta.previous_uploads_used', 0);

        // Nothing was freed up, so the user is not pestered about it.
        $this->assertSame(0, AppNotification::where('type', 'usage.reset')->count());
    }

    public function test_the_user_is_told_when_their_allowance_is_freed(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser();
        $this->useUploads($student, 3);

        $this->actingAs($admin)->postJson("/api/v1/admin/users/{$student->id}/reset-usage")->assertOk();

        $notification = AppNotification::where('type', 'usage.reset')->first();
        $this->assertNotNull($notification);
        $this->assertSame($student->id, $notification->user_id);
        $this->assertSame($admin->id, $notification->actor_id);

        Http::assertSent(fn ($request) => $request['recipients'] === $student->email
            && $request['subject'] === 'Your upload allowance was reset');
    }

    public function test_resetting_is_repeatable(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser();
        $this->useUploads($student, 3);

        $this->actingAs($admin)->postJson("/api/v1/admin/users/{$student->id}/reset-usage")->assertOk();
        $this->useUploads($student, 2);
        $this->actingAs($admin)
            ->postJson("/api/v1/admin/users/{$student->id}/reset-usage")
            ->assertOk()
            ->assertJsonPath('meta.previous_uploads_used', 2);

        $this->assertSame(0, $student->fresh()->getCurrentUsage()['uploads_used']);
    }

    /* ------------------------------- Usage in the list ------------------------ */

    public function test_the_users_list_reports_usage(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser();
        $this->useUploads($student, 2);

        $row = collect($this->actingAs($admin)->getJson('/api/v1/admin/users?role=student')->json('data'))
            ->firstWhere('id', $student->id);

        $this->assertSame(2, $row['uploads_used']);
        $this->assertSame(3, $row['uploads_limit']);
        $this->assertSame(1, $row['uploads_remaining']);
    }

    public function test_listing_users_never_creates_counter_rows(): void
    {
        $admin = $this->makeUser('admin');
        $this->makeUser();
        $this->makeUser();

        $this->actingAs($admin)->getJson('/api/v1/admin/users?role=student')->assertOk();

        $this->assertSame(0, UsageCounter::count(), 'Listing users must stay read-only.');
    }

    /* ------------------------- Unlimited plan regression ---------------------- */

    public function test_an_unlimited_plan_is_never_out_of_quota(): void
    {
        $student = $this->makeUser();
        $this->subscribeTo($student, -1);
        $this->useUploads($student, 500);

        $this->assertTrue($student->canUpload(), 'A negative limit means unlimited.');
    }

    public function test_an_unlimited_plan_reports_no_remaining_number(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser();
        $this->subscribeTo($student, -1);
        $this->useUploads($student, 12);

        $row = collect($this->actingAs($admin)->getJson('/api/v1/admin/users?role=student')->json('data'))
            ->firstWhere('id', $student->id);

        $this->assertSame(12, $row['uploads_used']);
        $this->assertSame(-1, $row['uploads_limit']);
        $this->assertNull($row['uploads_remaining'], 'Unlimited is null, not 0.');
    }

    public function test_a_limited_plan_still_runs_out(): void
    {
        $student = $this->makeUser();
        $this->subscribeTo($student, 5);
        $this->useUploads($student, 5);

        $this->assertFalse($student->canUpload());
    }
}
