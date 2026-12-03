<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SessionMaterialTest extends TestCase
{
    use RefreshDatabase;

    private function setupSession(string $status = 'completed'): array
    {
        $m = User::create(['name' => 'M', 'email' => 'm@example.com', 'password' => 'password', 'role' => 'mentor']);
        $m->forceFill(['provider_plan_active' => true, 'status' => 'active'])->save();
        $s = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password']);
        $p = MentorProfile::create(['user_id' => $m->id, 'slug' => 'm-x', 'profession' => 'Tutor', 'field' => 'Math', 'verification_status' => 'approved', 'is_listed' => true]);
        $ses = MentorSession::create(['mentor_profile_id' => $p->id, 'mentor_id' => $m->id, 'student_id' => $s->id, 'type' => 'zoom', 'status' => $status,
            'scheduled_at' => now()->subDay(), 'duration_minutes' => 30, 'timezone' => 'Asia/Jerusalem', 'price_cents' => 1000, 'payment_status' => 'paid']);

        return [$m, $s, $ses];
    }

    public function test_student_sees_nothing_until_provider_shares_and_loses_access_on_revoke(): void
    {
        [$m, $s, $ses] = $this->setupSession();
        $this->actingAs($m)->putJson("/api/v1/sessions/{$ses->id}/materials/summary", ['summary_text' => 'We covered limits.'])->assertOk();
        $this->actingAs($s)->getJson("/api/v1/sessions/{$ses->id}/materials")->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($m)->postJson("/api/v1/sessions/{$ses->id}/materials/summary/share")->assertOk()->assertJsonPath('data.shared', true);
        $this->assertDatabaseHas('notifications', ['user_id' => $s->id, 'type' => 'session.material_shared']);
        $r = $this->actingAs($s)->getJson("/api/v1/sessions/{$ses->id}/materials")->assertOk();
        $this->assertSame('We covered limits.', $r->json('data.0.summary_text'));
        $this->assertArrayNotHasKey('consent_confirmed', $r->json('data.0')); // provider-only fields stay hidden

        $this->actingAs($m)->postJson("/api/v1/sessions/{$ses->id}/materials/summary/revoke")->assertOk()->assertJsonPath('data.shared', false);
        $this->actingAs($s)->getJson("/api/v1/sessions/{$ses->id}/materials")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_summary_and_recording_are_controlled_independently_and_recording_needs_consent(): void
    {
        [$m, $s, $ses] = $this->setupSession();
        $this->actingAs($m)->putJson("/api/v1/sessions/{$ses->id}/materials/summary", ['summary_text' => 'Notes here'])->assertOk();
        $this->actingAs($m)->putJson("/api/v1/sessions/{$ses->id}/materials/recording", ['recording_url' => 'https://example.com/rec/1'])->assertUnprocessable(); // consent missing
        $this->actingAs($m)->putJson("/api/v1/sessions/{$ses->id}/materials/recording", ['recording_url' => 'http://example.com/rec', 'consent_confirmed' => true])->assertUnprocessable();
        $this->actingAs($m)->putJson("/api/v1/sessions/{$ses->id}/materials/recording", ['recording_url' => 'https://127.0.0.1/rec', 'consent_confirmed' => true])->assertUnprocessable();
        $this->actingAs($m)->putJson("/api/v1/sessions/{$ses->id}/materials/recording", ['recording_url' => 'https://example.com/rec/1', 'consent_confirmed' => true])->assertOk();

        $this->actingAs($m)->postJson("/api/v1/sessions/{$ses->id}/materials/summary/share")->assertOk();
        $kinds = collect($this->actingAs($s)->getJson("/api/v1/sessions/{$ses->id}/materials")->json('data'))->pluck('kind');
        $this->assertSame(['summary'], $kinds->all()); // recording still private
    }

    public function test_only_the_provider_can_manage_outsiders_are_refused_and_session_must_be_completed(): void
    {
        [$m, $s, $ses] = $this->setupSession();
        $other = User::create(['name' => 'O', 'email' => 'o@example.com', 'password' => 'password']);
        $this->actingAs($s)->putJson("/api/v1/sessions/{$ses->id}/materials/summary", ['summary_text' => 'x y z'])->assertForbidden();
        $this->actingAs($s)->postJson("/api/v1/sessions/{$ses->id}/materials/summary/share")->assertForbidden();
        $this->actingAs($other)->getJson("/api/v1/sessions/{$ses->id}/materials")->assertForbidden();

        [, , $up] = (function () {
            $m = User::create(['name' => 'M2', 'email' => 'm2@example.com', 'password' => 'password', 'role' => 'mentor']);
            $s = User::create(['name' => 'S2', 'email' => 's2@example.com', 'password' => 'password']);
            $p = MentorProfile::create(['user_id' => $m->id, 'slug' => 'm-y', 'profession' => 'Tutor', 'field' => 'Math', 'verification_status' => 'approved', 'is_listed' => true]);

            return [$m, $s, MentorSession::create(['mentor_profile_id' => $p->id, 'mentor_id' => $m->id, 'student_id' => $s->id, 'type' => 'zoom', 'status' => 'upcoming', 'scheduled_at' => now()->addDay(), 'duration_minutes' => 30, 'timezone' => 'Asia/Jerusalem', 'price_cents' => 0, 'payment_status' => 'unpaid'])];
        })();
        $this->actingAs(User::find($up->mentor_id))->putJson("/api/v1/sessions/{$up->id}/materials/summary", ['summary_text' => 'too early'])->assertUnprocessable()->assertJsonPath('code', 'SESSION_NOT_COMPLETED');
    }
}
