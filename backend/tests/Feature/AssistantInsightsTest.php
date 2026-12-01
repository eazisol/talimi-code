<?php

namespace Tests\Feature;

use App\Models\MentorAvailability;
use App\Models\MentorProfile;
use App\Models\StudentAssignment;
use App\Models\StudentExam;
use App\Models\User;
use App\Models\UserAssistantPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssistantInsightsTest extends TestCase
{
    use RefreshDatabase;

    private function student(bool $context = true, bool $wellbeing = false): User
    {
        $u = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password']);
        config(['services.assistant.wellbeing_enabled' => true]);
        UserAssistantPreference::create(['user_id' => $u->id, 'personal_context_enabled' => $context, 'wellbeing_suggestions_enabled' => $wellbeing,
            'wellbeing_consented_at' => $wellbeing ? now() : null]);

        return $u;
    }

    private function exams(User $u, int $n): void
    {
        for ($i = 1; $i <= $n; $i++) {
            StudentExam::create(['user_id' => $u->id, 'title' => "Exam $i", 'exam_at' => now()->addDays($i + 1), 'status' => 'upcoming']);
        }
    }

    private function provider(string $name, string $field, array $langs, float $rating, bool $slots, bool $visible = true): MentorProfile
    {
        $m = User::create(['name' => $name, 'email' => strtolower($name).'@example.com', 'password' => 'password', 'role' => 'mentor']);
        $m->forceFill(['provider_plan_active' => $visible, 'status' => 'active'])->save();
        $p = MentorProfile::create(['user_id' => $m->id, 'slug' => strtolower($name), 'profession' => 'Psychologist', 'field' => $field,
            'languages' => $langs, 'verification_status' => 'approved', 'is_listed' => true, 'rating_avg' => $rating, 'rating_count' => 3]);
        if ($slots) {
            MentorAvailability::create(['mentor_profile_id' => $p->id, 'weekday' => 1, 'start_time' => '10:00', 'end_time' => '12:00', 'slot_minutes' => 30]);
        }

        return $p;
    }

    public function test_without_consent_nothing_is_read_or_suggested(): void
    {
        $u = $this->student(false);
        $this->exams($u, 3);
        $this->actingAs($u)->getJson('/api/v1/assistant/insights')->assertOk()
            ->assertJsonPath('data.consent_required', true)->assertJsonPath('data.workload', null)->assertJsonPath('data.providers', []);
    }

    public function test_busy_period_is_objective_and_plan_orders_by_deadline(): void
    {
        $u = $this->student();
        $this->exams($u, 3);
        StudentAssignment::create(['user_id' => $u->id, 'title' => 'Essay', 'due_at' => now()->addDays(2), 'status' => 'pending']);
        $r = $this->actingAs($u)->getJson('/api/v1/assistant/insights')->assertOk();
        $r->assertJsonPath('data.workload.busy_period', true)->assertJsonPath('data.workload.exams_next_7_days', 3);
        $this->assertSame('Exam 1', $r->json('data.study_plan.0.title'));
        $this->assertSame([], $r->json('data.providers'));
    }

    public function test_wellbeing_suggestions_need_their_own_consent_and_a_busy_period(): void
    {
        $u = $this->student(true, false);
        $this->exams($u, 3);
        $types = collect($this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.suggestions'))->pluck('type')->all();
        $this->assertSame(['study_plan'], $types);

        UserAssistantPreference::where('user_id', $u->id)->update(['wellbeing_suggestions_enabled' => true, 'wellbeing_consented_at' => now()]);
        $types = collect($this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.suggestions'))->pluck('type')->all();
        $this->assertContains('break', $types);
        $this->assertContains('wellbeing_tips', $types);
    }

    public function test_recommends_only_real_visible_providers_filtered_and_ranked_never_invented(): void
    {
        $u = $this->student(true, true);
        $this->provider('Alice', 'Exam anxiety', ['Hebrew', 'English'], 4.9, true);
        $this->provider('Bob', 'Exam anxiety', ['English'], 4.2, true);
        $this->provider('Carol', 'Exam anxiety', ['Hebrew'], 5.0, true, false); // plan inactive -> not publicly visible
        $this->provider('Dan', 'Mathematics', ['Hebrew'], 5.0, true);

        $r = $this->actingAs($u)->getJson('/api/v1/assistant/insights?expertise=anxiety')->assertOk();
        $this->assertSame(['alice', 'bob'], collect($r->json('data.providers'))->pluck('slug')->all());
        $this->assertSame('/mentors/alice', $r->json('data.providers.0.book_path'));

        $heb = $this->actingAs($u)->getJson('/api/v1/assistant/insights?expertise=anxiety&language=hebrew')->json('data.providers');
        $this->assertSame(['alice'], collect($heb)->pluck('slug')->all());

        $none = $this->actingAs($u)->getJson('/api/v1/assistant/insights?expertise=astrophysics')->json('data.providers');
        $this->assertSame([], $none);
    }

    public function test_no_provider_suggestions_without_wellbeing_consent(): void
    {
        $u = $this->student(true, false);
        $this->provider('Alice', 'Exam anxiety', ['Hebrew'], 4.9, true);
        $this->assertSame([], $this->actingAs($u)->getJson('/api/v1/assistant/insights?expertise=anxiety')->json('data.providers'));
    }

    public function test_dismissed_suggestions_are_paused_and_feedback_is_private(): void
    {
        $u = $this->student(true, true);
        $this->exams($u, 3);
        $this->actingAs($u)->postJson('/api/v1/assistant/suggestions/feedback', ['type' => 'break', 'action' => 'dismissed'])->assertCreated();
        $types = collect($this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.suggestions'))->pluck('type')->all();
        $this->assertNotContains('break', $types);
        $this->assertContains('wellbeing_tips', $types);
        $this->actingAs($u)->postJson('/api/v1/assistant/suggestions/feedback', ['type' => 'bogus', 'action' => 'dismissed'])->assertStatus(422);
    }

    public function test_platform_kill_switch_off_disables_wellbeing_even_with_consent(): void
    {
        $u = $this->student(true, true);
        $this->exams($u, 3);
        config(['services.assistant.wellbeing_enabled' => false]);
        $types = collect($this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.suggestions'))->pluck('type')->all();
        $this->assertSame(['study_plan'], $types);
    }

    public function test_time_management_tips_are_rule_based_from_own_plan(): void
    {
        $u = $this->student();
        $this->assertSame([], $this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.time_management'));
        $this->exams($u, 3);
        $keys = collect($this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.time_management'))->pluck('key')->all();
        $this->assertContains('start_with', $keys);
        $this->assertContains('daily_total', $keys);
        $this->assertContains('block_sessions', $keys);
    }

    public function test_guests_are_refused(): void
    {
        $this->getJson('/api/v1/assistant/insights')->assertUnauthorized();
    }
}
