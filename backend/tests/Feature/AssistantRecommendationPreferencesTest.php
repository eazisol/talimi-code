<?php

namespace Tests\Feature;

use App\Models\AssistantRecommendationPreference;
use App\Models\MentorProfile;
use App\Models\User;
use App\Models\UserAssistantPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssistantRecommendationPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private function student(): User
    {
        config(['services.assistant.wellbeing_enabled' => true]);
        $u = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password']);
        UserAssistantPreference::create(['user_id' => $u->id, 'personal_context_enabled' => true, 'wellbeing_suggestions_enabled' => true, 'wellbeing_consented_at' => now()]);

        return $u;
    }

    private function provider(string $name, int $chat, ?string $gender, array $langs = ['Hebrew']): MentorProfile
    {
        $m = User::create(['name' => $name, 'email' => strtolower($name).'@example.com', 'password' => 'password', 'role' => 'mentor']);
        $m->forceFill(['provider_plan_active' => true, 'status' => 'active'])->save();

        return MentorProfile::create(['user_id' => $m->id, 'slug' => strtolower($name), 'profession' => 'Psychologist', 'field' => 'Exam anxiety',
            'languages' => $langs, 'verification_status' => 'approved', 'is_listed' => true, 'rating_avg' => 4.5, 'rating_count' => 2,
            'chat_price_cents' => $chat, 'zoom_price_cents' => $chat + 1000, 'gender' => $gender]);
    }

    public function test_preferences_persist_and_drive_recommendations_without_query_params(): void
    {
        $u = $this->student();
        $this->provider('Alice', 3000, 'female');
        $this->provider('Bob', 9000, 'male', ['English']);

        $this->actingAs($u)->putJson('/api/v1/assistant/recommendation-preferences', ['expertise' => 'anxiety', 'language' => 'Hebrew', 'max_price' => 50])->assertOk()
            ->assertJsonPath('data.saved', true)->assertJsonPath('data.max_price', 50);
        $this->actingAs($u)->getJson('/api/v1/assistant/recommendation-preferences')->assertJsonPath('data.expertise', 'anxiety');

        $slugs = collect($this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.providers'))->pluck('slug')->all();
        $this->assertSame(['alice'], $slugs);
    }

    public function test_price_budget_excludes_expensive_providers(): void
    {
        $u = $this->student();
        $this->provider('Alice', 3000, null);
        $this->provider('Bob', 9000, null);
        $this->actingAs($u)->putJson('/api/v1/assistant/recommendation-preferences', ['expertise' => 'anxiety', 'max_price' => 100])->assertOk();
        $this->assertCount(2, $this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.providers'));
        $this->actingAs($u)->putJson('/api/v1/assistant/recommendation-preferences', ['max_price' => 40])->assertOk();
        $this->assertSame(['alice'], collect($this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.providers'))->pluck('slug')->all());
    }

    public function test_gender_preference_is_stored_but_ignored_while_the_sensitive_policy_is_off(): void
    {
        $u = $this->student();
        $this->provider('Alice', 3000, 'female');
        $this->provider('Bob', 3000, 'male');
        $this->actingAs($u)->putJson('/api/v1/assistant/recommendation-preferences', ['expertise' => 'anxiety', 'gender_preference' => 'female'])->assertOk()
            ->assertJsonPath('data.sensitive_filters_enabled', false);
        $this->assertCount(2, $this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.providers'));

        config(['assistant_matching.sensitive_filters_enabled' => true]);
        MentorProfile::query()->update(['gender_consent_at' => now()]);
        $this->assertSame(['alice'], collect($this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.providers'))->pluck('slug')->all());
    }

    public function test_a_provider_without_consent_is_never_matched_by_gender_and_consent_is_revocable_and_private(): void
    {
        config(['assistant_matching.sensitive_filters_enabled' => true]);
        $u = $this->student();
        $this->provider('Alice', 3000, 'female');
        $m = User::where('email', 'alice@example.com')->first();
        $this->actingAs($u)->putJson('/api/v1/assistant/recommendation-preferences', ['expertise' => 'anxiety', 'gender_preference' => 'female'])->assertOk();
        $slugs = fn () => collect($this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.providers'))->pluck('slug')->all();

        $this->assertSame([], $slugs(), 'no consent: the provider must not be matched on the sensitive detail');

        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['gender_recommendation_consent' => true])->assertOk()
            ->assertJsonPath('privacy.gender_recommendation_consent', true);
        $this->assertSame(['alice'], $slugs());

        // the student's own request is respected, but nothing sensitive is returned to the student or public
        $payload = json_encode($this->actingAs($u)->getJson('/api/v1/assistant/insights')->json());
        $this->assertStringNotContainsString('female', $payload);
        $this->assertStringNotContainsString('gender', json_encode($this->getJson('/api/v1/mentors/alice')->json()));

        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['gender_recommendation_consent' => false])->assertOk();
        $this->assertSame([], $slugs(), 'revoked consent takes effect immediately');

        // clearing the detail also withdraws consent; consent without a detail is refused
        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['gender_recommendation_consent' => true])->assertOk();
        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['gender' => null])->assertOk()->assertJsonPath('privacy.gender_recommendation_consent', false);
        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['gender_recommendation_consent' => true])->assertStatus(422);
    }

    public function test_without_a_student_request_the_sensitive_detail_is_never_used_even_with_consent(): void
    {
        config(['assistant_matching.sensitive_filters_enabled' => true]);
        $u = $this->student();
        $this->provider('Alice', 3000, 'female');
        $this->provider('Bob', 3000, 'male');
        MentorProfile::query()->update(['gender_consent_at' => now()]);
        $this->actingAs($u)->putJson('/api/v1/assistant/recommendation-preferences', ['expertise' => 'anxiety'])->assertOk();
        $this->assertCount(2, $this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.providers'));
    }

    public function test_opt_out_and_erase(): void
    {
        $u = $this->student();
        $this->provider('Alice', 3000, null);
        $this->actingAs($u)->putJson('/api/v1/assistant/recommendation-preferences', ['expertise' => 'anxiety'])->assertOk();
        $this->assertCount(1, $this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.providers'));

        $this->actingAs($u)->putJson('/api/v1/assistant/recommendation-preferences', ['enabled' => false])->assertOk();
        $r = $this->actingAs($u)->getJson('/api/v1/assistant/insights?expertise=anxiety')->assertOk();
        $this->assertSame([], $r->json('data.providers'));
        $r->assertJsonPath('data.recommendations_opted_out', true);

        $this->actingAs($u)->deleteJson('/api/v1/assistant/recommendation-preferences')->assertOk()->assertJsonPath('data.saved', false);
        $this->assertSame(0, AssistantRecommendationPreference::count());
    }

    public function test_provider_gender_is_voluntary_validated_and_never_public(): void
    {
        $this->provider('Alice', 3000, 'female');
        $m = User::where('email', 'alice@example.com')->first();
        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['gender' => 'other'])->assertStatus(422);
        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['gender' => 'male'])->assertOk();
        $this->assertSame('male', MentorProfile::where('user_id', $m->id)->value('gender'));
        $public = $this->getJson('/api/v1/mentors/alice');
        $this->assertStringNotContainsString('gender', json_encode($public->json()));
        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['gender' => null])->assertOk();
    }

    public function test_only_students_and_only_their_own_preferences(): void
    {
        $this->getJson('/api/v1/assistant/recommendation-preferences')->assertUnauthorized();
        $u = $this->student();
        $other = User::create(['name' => 'O', 'email' => 'o@example.com', 'password' => 'password']);
        $this->actingAs($other)->putJson('/api/v1/assistant/recommendation-preferences', ['expertise' => 'secret'])->assertOk();
        $this->actingAs($u)->getJson('/api/v1/assistant/recommendation-preferences')->assertJsonPath('data.expertise', null);
    }

    public function test_reminder_and_recommendation_frequency_are_per_student_and_can_be_switched_off(): void
    {
        $u = $this->student();
        $this->provider('Alice', 3000, null);
        for ($i = 1; $i <= 3; $i++) {
            \App\Models\StudentExam::create(['user_id' => $u->id, 'title' => "Exam $i", 'exam_at' => now()->addDays($i + 1), 'status' => 'upcoming']);
        }
        $this->actingAs($u)->putJson('/api/v1/assistant/recommendation-preferences', ['expertise' => 'anxiety'])->assertOk();
        $types = fn () => collect($this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.suggestions'))->pluck('type')->all();
        $count = fn () => count($this->actingAs($u)->getJson('/api/v1/assistant/insights')->json('data.providers'));
        $this->assertContains('study_plan', $types());
        $this->assertSame(1, $count());

        $this->actingAs($u)->putJson('/api/v1/assistant/recommendation-preferences', ['reminder_frequency' => 'off', 'recommendation_frequency' => 'off'])->assertOk()
            ->assertJsonPath('data.reminder_frequency', 'off');
        $this->assertSame([], $types());
        $this->assertSame(0, $count());

        // weekly: after the student responds, the card stays away until a week has passed; back to default clears it
        $this->actingAs($u)->putJson('/api/v1/assistant/recommendation-preferences', ['reminder_frequency' => 'weekly', 'recommendation_frequency' => 'weekly'])->assertOk();
        $this->assertContains('study_plan', $types());
        $this->actingAs($u)->postJson('/api/v1/assistant/suggestions/feedback', ['type' => 'study_plan', 'action' => 'accepted'])->assertCreated();
        $this->assertNotContains('study_plan', $types());
        \Illuminate\Support\Facades\DB::table('assistant_suggestion_feedback')->update(['created_at' => now()->subDays(8)]);
        $this->assertContains('study_plan', $types());

        $this->actingAs($u)->putJson('/api/v1/assistant/recommendation-preferences', ['reminder_frequency' => 'hourly'])->assertStatus(422);
        $this->actingAs($u)->putJson('/api/v1/assistant/recommendation-preferences', ['reminder_frequency' => null])->assertOk()->assertJsonPath('data.reminder_frequency', null);
    }
}
