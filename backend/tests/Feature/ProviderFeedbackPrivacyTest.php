<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Client feedback 2026-12-14: ST-3 e-mail visibility (private by default), ST-2 last/next, X-3 net amount. */
class ProviderFeedbackPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private function setUpPair(): array
    {
        $m = User::create(['name' => 'Prov', 'email' => 'prov@example.com', 'password' => 'password', 'role' => 'mentor']);
        $m->forceFill(['provider_plan_active' => true, 'provider_plan_activated_at' => now()])->save();
        $p = MentorProfile::create(['user_id' => $m->id, 'slug' => 'p-'.$m->id, 'profession' => 'Tutor', 'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'UTC']);
        $s = User::create(['name' => 'Stu', 'email' => 'stu-private@example.com', 'password' => 'password', 'role' => 'student']);

        return [$m->fresh(), $p, $s->fresh()];
    }

    private function mkSession(User $m, MentorProfile $p, User $s, string $status, $at, int $cents = 1000): MentorSession
    {
        return MentorSession::create([
            'mentor_profile_id' => $p->id, 'mentor_id' => $m->id, 'student_id' => $s->id,
            'type' => 'chat', 'status' => $status, 'scheduled_at' => $at, 'duration_minutes' => 30,
            'timezone' => 'UTC', 'price_cents' => $cents,
        ]);
    }

    public function test_student_email_is_hidden_from_the_provider_until_the_student_opts_in(): void
    {
        [$m, $p, $s] = $this->setUpPair();
        $this->mkSession($m, $p, $s, 'upcoming', now()->addDay());

        $this->assertFalse((bool) $s->show_email);
        $r = $this->actingAs($m)->getJson('/api/v1/mentor/students')->assertOk();
        $this->assertNull($r->json('data.0.email'));
        $this->assertStringNotContainsString('stu-private@example.com', $this->actingAs($m)->getJson('/api/v1/sessions')->getContent());

        $this->actingAs($s)->putJson('/api/v1/profile', ['show_email' => true])->assertOk()->assertJsonPath('user.show_email', true);
        $this->assertSame('stu-private@example.com', $this->actingAs($m)->getJson('/api/v1/mentor/students')->json('data.0.email'));
        $this->assertStringContainsString('stu-private@example.com', $this->actingAs($m)->getJson('/api/v1/sessions')->getContent());

        $this->actingAs($s)->putJson('/api/v1/profile', ['show_email' => false])->assertOk();
        $this->assertNull($this->actingAs($m)->getJson('/api/v1/mentor/students')->json('data.0.email'));
    }

    public function test_the_owner_always_sees_their_own_email_and_the_flag_must_be_boolean(): void
    {
        [$m, $p, $s] = $this->setUpPair();
        $this->mkSession($m, $p, $s, 'upcoming', now()->addDay());
        $this->assertStringContainsString('stu-private@example.com', $this->actingAs($s)->getJson('/api/v1/sessions')->getContent());
        $this->actingAs($s)->putJson('/api/v1/profile', ['show_email' => 'maybe'])->assertStatus(422);
    }

    public function test_last_is_a_session_that_took_place_next_is_the_next_confirmed_one_and_earned_is_net(): void
    {
        [$m, $p, $s] = $this->setUpPair();
        $this->mkSession($m, $p, $s, 'declined', now()->addDays(2));            // future, never happened
        $this->mkSession($m, $p, $s, 'cancelled', now()->addDays(3));           // future cancelled (Dec 15/16 in the feedback)
        $this->mkSession($m, $p, $s, 'pending', now()->addDays(4));             // not confirmed
        $this->mkSession($m, $p, $s, 'completed', now()->subDays(5), 1000);
        $next = $this->mkSession($m, $p, $s, 'upcoming', now()->addDays(6));

        $row = $this->actingAs($m)->getJson('/api/v1/mentor/students')->assertOk()->json('data.0');
        $this->assertSame(now()->subDays(5)->toDateString(), substr((string) $row['last_session_at'], 0, 10));
        $this->assertSame($next->scheduled_at->toDateString(), substr((string) $row['next_session_at'], 0, 10));
        $this->assertSame(9.5, (float) $row['earned_net']);   // USD 10.00 gross, 5 % platform commission
    }

    public function test_active_students_need_a_confirmed_session_and_month_to_date_counts_completed_only(): void
    {
        [$m, $p, $s] = $this->setUpPair();
        $other = User::create(['name' => 'Only pending', 'email' => 'op@example.com', 'password' => 'password', 'role' => 'student']);
        $this->mkSession($m, $p, $other, 'pending', now()->addDays(2));
        $this->mkSession($m, $p, $other, 'cancelled', now()->addDays(3));
        $thisMonth = now()->startOfMonth()->addDays(1)->setTime(10, 0);
        $this->mkSession($m, $p, $s, 'completed', $thisMonth->copy(), 1000);
        $future = now()->endOfMonth()->setTime(9, 0);
        $this->mkSession($m, $p, $s, 'upcoming', $future, 2000);

        $rows = collect($this->actingAs($m)->getJson('/api/v1/mentor/students')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(0, $rows[$other->id]['confirmed_count']);
        $this->assertSame(2, $rows[$s->id]['confirmed_count']);

        $sum = $this->actingAs($m)->getJson('/api/v1/mentor/earnings/summary')->assertOk()->json('data');
        $this->assertSame(9.5, (float) $sum['this_month']);              // completed only (USD 10 gross, 5 % fee)
        $this->assertSame(19.0, (float) $sum['expected_this_month']);    // the USD 20 upcoming session is "expected", not earned

        $row = collect($this->actingAs($m)->getJson('/api/v1/mentor/earnings')->json('data'))->firstWhere('type', 'chat');
        $this->assertArrayHasKey('topic', $row);
    }

    public function test_a_confirmed_session_whose_end_time_passed_is_awaiting_completion_in_earnings(): void
    {
        [$m, $p, $s] = $this->setUpPair();
        $ended = $this->mkSession($m, $p, $s, 'upcoming', now()->subHours(3));   // PROVIDER-X-1: over, never marked complete
        $future = $this->mkSession($m, $p, $s, 'upcoming', now()->addDay());

        $rows = collect($this->actingAs($m)->getJson('/api/v1/mentor/earnings')->assertOk()->json('data'));
        $this->assertSame('Awaiting completion', $rows->firstWhere('id', $ended->id)['status'] ?? $rows->firstWhere('id', 'S-'.$ended->id)['status'] ?? null);
        $this->assertSame('Scheduled', ($rows->firstWhere('id', $future->id) ?? $rows->firstWhere('id', 'S-'.$future->id))['status'] ?? null);
    }
}
