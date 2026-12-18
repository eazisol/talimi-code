<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\MentorProfile;
use App\Models\SessionReview;
use App\Models\User;
use App\Models\ZoomMeeting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** C-2: rating a completed chat Zoom meeting, controlled by Platform Settings. C-1: admin-editable earnings labels. */
class ChatMeetingReviewTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function user(string $role): User
    {
        $this->n++;

        return User::factory()->create(['role' => $role, 'email' => "u{$this->n}@example.com"]);
    }

    private function meeting(string $status = 'completed'): array
    {
        $provider = $this->user('mentor');
        $profile = MentorProfile::create(['user_id' => $provider->id, 'slug' => 'm-'.$provider->id, 'profession' => 'Tutor', 'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'UTC']);
        $student = $this->user('student');
        $c = Conversation::create(['student_id' => $student->id, 'mentor_id' => $provider->id, 'mentor_profile_id' => $profile->id]);
        $m = ZoomMeeting::create(['public_id' => (string) \Illuminate\Support\Str::ulid(), 'conversation_id' => $c->id, 'provider_id' => $provider->id, 'student_id' => $student->id, 'created_by' => $provider->id,
            'kind' => 'scheduled', 'status' => $status, 'scheduled_at' => now()->subHour(), 'duration_minutes' => 30, 'timezone' => 'UTC', 'host_email' => 'h@example.com',
            'zoom_meeting_id' => '7000'.$this->n, 'zoom_uuid' => 'u', 'zoom_host_id' => 'H', 'join_url' => 'https://zoom.us/j/1', 'recording_consent' => 'none', 'recording_status' => 'none']);

        return [$m, $provider, $student, $profile];
    }

    public function test_rating_is_refused_while_the_setting_is_off(): void
    {
        [$m, , $student] = $this->meeting();
        Sanctum::actingAs($student);
        $this->postJson("/api/v1/zoom-meetings/{$m->public_id}/review", ['rating' => 5])->assertStatus(403);
    }

    public function test_student_can_rate_once_and_the_average_is_recalculated(): void
    {
        config(['platform.rate_chat_meetings' => true]);
        [$m, $provider, $student, $profile] = $this->meeting();
        Sanctum::actingAs($student);
        $this->postJson("/api/v1/zoom-meetings/{$m->public_id}/review", ['rating' => 4])->assertCreated();
        $this->postJson("/api/v1/zoom-meetings/{$m->public_id}/review", ['rating' => 5])->assertStatus(422);
        $this->assertSame(1, SessionReview::where('zoom_meeting_id', $m->id)->count());
        $profile->refresh();
        $this->assertEquals(4.0, (float) $profile->rating_avg);
        $this->assertSame(1, (int) $profile->rating_count);
    }

    public function test_only_completed_meetings_and_only_the_student_can_rate(): void
    {
        config(['platform.rate_chat_meetings' => true]);
        [$m, $provider, $student] = $this->meeting('scheduled');
        Sanctum::actingAs($student);
        $this->postJson("/api/v1/zoom-meetings/{$m->public_id}/review", ['rating' => 5])->assertStatus(422);
        $m->update(['status' => 'completed']);
        Sanctum::actingAs($provider);
        $this->postJson("/api/v1/zoom-meetings/{$m->public_id}/review", ['rating' => 5])->assertStatus(403);
        Sanctum::actingAs($this->user('student'));
        $this->postJson("/api/v1/zoom-meetings/{$m->public_id}/review", ['rating' => 5])->assertStatus(404);
    }

    public function test_admin_setting_switches_eligibility_without_restart(): void
    {
        [$m, , $student] = $this->meeting();
        $admin = $this->user('admin');
        Sanctum::actingAs($student);
        $this->postJson("/api/v1/zoom-meetings/{$m->public_id}/review", ['rating' => 5])->assertStatus(403);
        Sanctum::actingAs($admin);
        $this->putJson('/api/v1/admin/settings/providers.rate_chat_meetings', ['value' => true])->assertOk();
        Sanctum::actingAs($student);
        $this->postJson("/api/v1/zoom-meetings/{$m->public_id}/review", ['rating' => 5])->assertCreated();
        Sanctum::actingAs($admin);
        $this->putJson('/api/v1/admin/settings/providers.rate_chat_meetings', ['value' => false])->assertOk();
        [$m2, , $s2] = $this->meeting();
        Sanctum::actingAs($s2);
        $this->postJson("/api/v1/zoom-meetings/{$m2->public_id}/review", ['rating' => 5])->assertStatus(403);
    }

    public function test_earnings_labels_change_through_admin_and_reach_the_earnings_api_in_all_languages(): void
    {
        $admin = $this->user('admin');
        $provider = $this->user('mentor');
        $provider->forceFill(['provider_plan_active' => true, 'provider_plan_activated_at' => now()])->save();
        MentorProfile::create(['user_id' => $provider->id, 'slug' => 'e-'.$provider->id, 'profession' => 'Tutor', 'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'UTC']);
        Sanctum::actingAs($provider);
        $r = $this->getJson('/api/v1/mentor/earnings/summary'); $this->assertSame(200, $r->status(), $r->getContent());
        $this->assertSame('Pending', $r->json('data.labels.pending.en'));
        $this->assertSame('قيد الانتظار', $r->json('data.labels.pending.ar'));
        $this->assertSame('צפוי', $r->json('data.labels.expected.he'));

        Sanctum::actingAs($admin);
        foreach (['en' => 'Awaiting payment', 'ar' => 'بانتظار الدفع', 'he' => 'ממתין לתשלום'] as $l => $v) {
            $this->putJson("/api/v1/admin/settings/providers.earnings_pending_label_$l", ['value' => $v])->assertOk();
        }
        Sanctum::actingAs($provider);
        $r = $this->getJson('/api/v1/mentor/earnings/summary'); $this->assertSame(200, $r->status(), $r->getContent());
        $this->assertSame('Awaiting payment', $r->json('data.labels.pending.en'));
        $this->assertSame('بانتظار الدفع', $r->json('data.labels.pending.ar'));
        $this->assertSame('ממתין לתשלום', $r->json('data.labels.pending.he'));
        $this->assertSame('Expected', $r->json('data.labels.expected.en'));
    }
}
