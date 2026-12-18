<?php

namespace Tests\Feature;

use App\Models\College;
use App\Models\Major;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** D-1..D-4: administrator-managed onboarding forms, institutions, professions and the minimum age. */
class OnboardingAndProfessionsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
    }

    private function student(): User
    {
        return User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password', 'role' => 'student']);
    }

    private function base(): array
    {
        return ['country' => 'IL', 'locale' => 'en', 'college_id' => College::create(['name' => 'U1', 'country' => 'IL'])->id, 'major_id' => Major::create(['name' => 'CS'])->id, 'study_year' => 2];
    }

    public function test_registration_needs_the_minimum_age_confirmation_and_the_age_is_an_admin_setting(): void
    {
        $body = ['name' => 'N', 'email' => 'n@example.com', 'password' => 'password123', 'password_confirmation' => 'password123'];
        $this->postJson('/api/v1/auth/register', $body)->assertStatus(422)->assertJsonValidationErrors('age_confirmed');
        $this->getJson('/api/v1/public-settings')->assertOk()->assertJsonPath('data.minimum_age', 18);
        $this->postJson('/api/v1/auth/register', $body + ['age_confirmed' => true])->assertCreated();

        $admin = $this->admin();
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/students.minimum_age', ['value' => 16, 'confirm' => true])->assertOk();
        $this->getJson('/api/v1/public-settings')->assertJsonPath('data.minimum_age', 16);
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/students.minimum_age', ['value' => 5, 'confirm' => true])->assertStatus(422);
    }

    public function test_default_student_fields_are_required_and_the_admin_can_relax_them_but_not_the_essential_one(): void
    {
        $admin = $this->admin();
        $fields = $this->actingAs($admin)->getJson('/api/v1/admin/onboarding-fields?audience=student')->assertOk()->json('data');
        $this->assertSame(['country', 'institution', 'major', 'year'], array_column($fields, 'key'));
        $country = collect($fields)->firstWhere('key', 'country');
        $this->actingAs($admin)->putJson("/api/v1/admin/onboarding-fields/{$country['id']}", ['required' => false])->assertStatus(422);
        $this->actingAs($admin)->deleteJson("/api/v1/admin/onboarding-fields/{$country['id']}")->assertStatus(422);

        $year = collect($fields)->firstWhere('key', 'year');
        $this->actingAs($admin)->putJson("/api/v1/admin/onboarding-fields/{$year['id']}", ['required' => false, 'labels' => ['en' => 'Study year', 'ar' => 'السنة', 'he' => 'שנה']])->assertOk();
        $s = $this->student();
        $payload = $this->base();
        unset($payload['study_year']);
        $this->actingAs($s)->postJson('/api/v1/auth/onboarding', $payload)->assertOk();
        $public = collect($this->getJson('/api/v1/onboarding/fields?audience=student')->json('data'))->firstWhere('key', 'year');
        $this->assertSame('Study year', $public['labels']['en']);
        $this->assertFalse($public['required']);
    }

    public function test_custom_questions_are_validated_stored_ordered_and_can_be_switched_off_without_losing_data(): void
    {
        $admin = $this->admin();
        $text = $this->actingAs($admin)->postJson('/api/v1/admin/onboarding-fields', ['audience' => 'student', 'type' => 'text', 'labels' => ['en' => 'Favourite subject', 'ar' => 'مادة', 'he' => 'מקצוע'], 'required' => true])->assertCreated()->json('data');
        $pick = $this->actingAs($admin)->postJson('/api/v1/admin/onboarding-fields', ['audience' => 'student', 'type' => 'select', 'labels' => ['en' => 'How did you hear?'], 'options' => [['value' => 'friend', 'labels' => ['en' => 'A friend']], ['value' => 'ad', 'labels' => ['en' => 'An advert']]]])->assertCreated()->json('data');
        $this->actingAs($admin)->postJson('/api/v1/admin/onboarding-fields', ['audience' => 'student', 'type' => 'select', 'labels' => ['en' => 'No options']])->assertStatus(422);

        $s = $this->student();
        $this->actingAs($s)->postJson('/api/v1/auth/onboarding', $this->base())->assertStatus(422)->assertJsonValidationErrors("custom.{$text['key']}");
        $this->actingAs($s)->postJson('/api/v1/auth/onboarding', $this->base() + ['custom' => [$text['key'] => 'Physics', $pick['key'] => 'radio-ad']])->assertStatus(422);
        $this->actingAs($s)->postJson('/api/v1/auth/onboarding', $this->base() + ['custom' => [$text['key'] => 'Physics', $pick['key'] => 'ad']])->assertOk();
        $this->actingAs($s)->getJson('/api/v1/onboarding/answers')->assertJsonPath('data.answers.'.$text['key'], 'Physics')->assertJsonPath('data.missing', []);

        $order = array_reverse(array_column($this->actingAs($admin)->getJson('/api/v1/admin/onboarding-fields?audience=student')->json('data'), 'id'));
        $this->actingAs($admin)->postJson('/api/v1/admin/onboarding-fields/reorder', ['audience' => 'student', 'ids' => $order])->assertOk();
        $this->assertSame($order[0], $this->actingAs($admin)->getJson('/api/v1/admin/onboarding-fields?audience=student')->json('data.0.id'));

        $this->actingAs($admin)->putJson("/api/v1/admin/onboarding-fields/{$text['id']}", ['enabled' => false])->assertOk();
        $this->assertNotContains($text['key'], array_column($this->getJson('/api/v1/onboarding/fields?audience=student')->json('data'), 'key'));
        $this->assertDatabaseHas('onboarding_answers', ['user_id' => $s->id, 'field_id' => $text['id']]); // existing data is kept
        $this->actingAs($this->student2())->postJson('/api/v1/auth/onboarding', $this->base())->assertOk();
    }

    private function student2(): User
    {
        return User::create(['name' => 'S2', 'email' => 's2@example.com', 'password' => 'password', 'role' => 'student']);
    }

    public function test_only_admins_manage_forms_and_professions(): void
    {
        $s = $this->student();
        $this->actingAs($s)->getJson('/api/v1/admin/onboarding-fields')->assertForbidden();
        $this->actingAs($s)->getJson('/api/v1/admin/professions')->assertForbidden();
    }

    public function test_professions_default_to_tutor_and_adviser_and_regulated_ones_need_explicit_confirmation(): void
    {
        $this->assertSame(['Tutor', 'Academic adviser'], array_column($this->getJson('/api/v1/professions')->json('data'), 'name_en'));
        $admin = $this->admin();
        $psy = collect($this->actingAs($admin)->getJson('/api/v1/admin/professions')->json('data'))->firstWhere('key', 'psychologist');
        $this->assertFalse($psy['enabled']);
        $this->actingAs($admin)->putJson("/api/v1/admin/professions/{$psy['id']}", ['enabled' => true])->assertStatus(422);

        $m = User::create(['name' => 'M', 'email' => 'm@example.com', 'password' => 'password', 'role' => 'mentor']);
        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['profession' => 'Psychologist'])->assertStatus(422)->assertJsonValidationErrors('profession');
        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['profession' => 'Tutor'])->assertOk();
        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['profession' => 'مدرّس خصوصي'])->assertOk();

        $this->actingAs($admin)->putJson("/api/v1/admin/professions/{$psy['id']}", ['enabled' => true, 'credential_verification_confirmed' => true])->assertOk();
        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['profession' => 'Psychologist'])->assertOk();
    }

    public function test_institutions_are_admin_managed_translated_ordered_and_hidden_when_disabled(): void
    {
        $this->artisan('institutions:ensure-israeli')->assertSuccessful();
        $this->artisan('institutions:ensure-israeli')->assertSuccessful(); // idempotent
        $list = $this->getJson('/api/v1/colleges')->assertOk()->json('data');
        $names = array_column($list, 'name');
        $this->assertContains('University of Haifa', $names);
        $this->assertContains('The Open University of Israel', $names);
        $this->assertSame(1, count(array_keys($names, 'University of Haifa')));
        $haifa = collect($list)->firstWhere('name', 'University of Haifa');
        $this->assertSame('אוניברסיטת חיפה', $haifa['name_he']);

        $admin = $this->admin();
        $other = $this->actingAs($admin)->postJson('/api/v1/admin/colleges', ['name' => 'Some College', 'country' => 'Israel', 'type' => 'college', 'name_he' => 'מכללה', 'sort_order' => 5])->assertCreated()->json('data');
        $this->assertSame('college', $other['type']);
        $this->actingAs($admin)->putJson("/api/v1/admin/colleges/{$other['id']}", ['name' => 'Some College', 'is_active' => false])->assertOk();
        $this->assertNotContains('Some College', array_column($this->getJson('/api/v1/colleges')->json('data'), 'name'));
        $this->actingAs($this->student())->postJson('/api/v1/auth/onboarding', ['country' => 'IL', 'locale' => 'en', 'college_id' => $other['id'], 'major_id' => Major::create(['name' => 'X'])->id, 'study_year' => 1])->assertStatus(422)->assertJsonValidationErrors('college_id');
    }
}
