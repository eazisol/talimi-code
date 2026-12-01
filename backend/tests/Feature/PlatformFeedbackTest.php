<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\PlatformFeedback;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformFeedbackTest extends TestCase
{
    use RefreshDatabase;

    private function people(): array
    {
        $m = User::create(['name' => 'M', 'email' => 'm@example.com', 'password' => 'password', 'role' => 'mentor']);
        $s = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password']);
        $o = User::create(['name' => 'O', 'email' => 'o@example.com', 'password' => 'password']);
        $a = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
        $p = MentorProfile::create(['user_id' => $m->id, 'slug' => 'm-pf', 'profession' => 'Tutor', 'field' => 'Math', 'verification_status' => 'approved', 'is_listed' => true]);
        MentorSession::create(['mentor_profile_id' => $p->id, 'mentor_id' => $m->id, 'student_id' => $s->id, 'type' => 'zoom', 'status' => 'completed',
            'scheduled_at' => now()->subDay(), 'duration_minutes' => 30, 'timezone' => 'Asia/Jerusalem', 'price_cents' => 1000]);

        return [$m, $s, $o, $a];
    }

    public function test_feedback_keeps_the_author_for_administrators_only(): void
    {
        [$m, $s, , $a] = $this->people();
        $this->actingAs($s)->postJson('/api/v1/feedback', ['message' => 'The booking page is confusing'])->assertCreated()
            ->assertJsonMissingPath('data.author');
        $this->assertSame($s->id, PlatformFeedback::first()->user_id);
        $this->actingAs($a)->getJson('/api/v1/admin/platform-feedback')->assertOk()
            ->assertJsonPath('data.0.author.name', 'S')->assertJsonPath('data.0.legacy_without_author', false);
        // not the author, not the person written about, not another student
        $this->actingAs($s)->getJson('/api/v1/admin/platform-feedback')->assertForbidden();
        $this->actingAs($m)->getJson('/api/v1/admin/platform-feedback')->assertForbidden();
    }

    public function test_records_from_before_the_decision_stay_without_an_author(): void
    {
        [, , , $a] = $this->people();
        PlatformFeedback::create(['user_id' => null, 'anonymous' => true, 'category' => 'general', 'message' => 'Old anonymous note']);
        $this->actingAs($a)->getJson('/api/v1/admin/platform-feedback')->assertOk()
            ->assertJsonPath('data.0.author', null)->assertJsonPath('data.0.legacy_without_author', true);
        $this->assertNull(PlatformFeedback::first()->user_id); // nothing tried to reconstruct it
    }

    public function test_complaint_needs_a_shared_session_and_not_self(): void
    {
        [$m, $s, $o] = $this->people();
        $this->actingAs($s)->postJson('/api/v1/feedback', ['message' => 'Rude during the call', 'about_user_id' => $m->id])->assertCreated();
        $this->actingAs($o)->postJson('/api/v1/feedback', ['message' => 'Never met them', 'about_user_id' => $m->id])->assertStatus(422);
        $this->actingAs($s)->postJson('/api/v1/feedback', ['message' => 'About myself!', 'about_user_id' => $s->id])->assertStatus(422);
        $this->assertSame('complaint', PlatformFeedback::first()->category);
    }

    public function test_admin_manages_status_summary_and_never_auto_suspends(): void
    {
        [$m, $s, , $a] = $this->people();
        $this->actingAs($s)->postJson('/api/v1/feedback', ['message' => 'Rude during the call', 'about_user_id' => $m->id])->assertCreated();
        $id = PlatformFeedback::first()->id;
        $this->actingAs($a)->getJson('/api/v1/admin/complaints/summary')->assertJsonPath('data.0.open_complaints', 1);
        $this->actingAs($a)->putJson("/api/v1/admin/platform-feedback/{$id}", ['status' => 'resolved', 'admin_note' => 'Warned'])->assertOk();
        $this->actingAs($a)->getJson('/api/v1/admin/complaints/summary')->assertJson(['data' => []]);
        $this->assertNotSame('suspended', $m->fresh()->status);
    }

    public function test_guests_and_non_admins_are_refused(): void
    {
        [, $s] = $this->people();
        $this->postJson('/api/v1/feedback', ['message' => 'hello there'])->assertUnauthorized();
        $this->actingAs($s)->getJson('/api/v1/admin/complaints/summary')->assertForbidden();
        $this->actingAs($s)->getJson('/api/v1/admin/student-ratings')->assertForbidden();
    }
}
