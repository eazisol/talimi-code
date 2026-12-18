<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\MentorAvailability;
use App\Models\MentorAvailabilityException;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\SessionReview;
use App\Models\User;
use App\Services\MentorSlotService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Batch 4 / Agent D: slots, DST, booking lifecycle, double booking, messaging
 * rules, reviews and earnings arithmetic.
 */
class SessionB4Test extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function user(string $role = 'student', bool $plan = false): User
    {
        $this->n++;
        $u = User::create([
            'name' => ucfirst($role).$this->n,
            'email' => "{$role}{$this->n}@example.com",
            'password' => 'password',
            'role' => $role,
        ]);
        if ($plan) {
            $u->forceFill(['provider_plan_active' => true, 'provider_plan_activated_at' => now()])->save();
        }

        return $u->fresh();
    }

    /** Eligible mentor: approved, listed, plan active. */
    private function mentor(array $profile = [], bool $plan = true, string $status = 'approved'): MentorProfile
    {
        $u = $this->user('mentor', $plan);

        return MentorProfile::create(array_merge([
            'user_id' => $u->id,
            'slug' => 'm-'.$u->id,
            'profession' => 'Tutor',
            'verification_status' => $status,
            'is_listed' => $status === 'approved',
            'timezone' => 'Asia/Jerusalem',
            'chat_price_cents' => 1000,
            'zoom_price_cents' => 2000,
        ], $profile));
    }

    private function rule(MentorProfile $p, int $weekday, string $from, string $to, int $step = 60): void
    {
        MentorAvailability::create([
            'mentor_profile_id' => $p->id, 'weekday' => $weekday,
            'start_time' => $from, 'end_time' => $to, 'slot_minutes' => $step,
        ]);
    }

    private function book(User $student, MentorProfile $p, string $date, string $time, array $extra = [])
    {
        return $this->actingAs($student)->postJson('/api/v1/sessions', array_merge([
            'mentor' => $p->slug, 'date' => $date, 'time' => $time, 'type' => 'zoom',
        ], $extra));
    }

    private function mkSession(MentorProfile $p, User $student, string $status, string $at = '2026-11-20 10:00:00', int $cents = 2000, string $pay = 'unpaid'): MentorSession
    {
        return MentorSession::create([
            'mentor_profile_id' => $p->id, 'mentor_id' => $p->user_id, 'student_id' => $student->id,
            'type' => 'zoom', 'status' => $status, 'scheduled_at' => $at, 'price_cents' => $cents,
            'payment_status' => $pay, 'timezone' => 'UTC',
        ]);
    }

    private function slotsOn(MentorProfile $p, string $date, int $days = 14): array
    {
        $day = collect(app(MentorSlotService::class)->upcoming($p, $days))->keyBy('date')->get($date);

        return $day['slots'] ?? [];
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->postJson('/api/v1/sessions', [])->assertUnauthorized();
        $this->getJson('/api/v1/sessions')->assertUnauthorized();
        $this->postJson('/api/v1/sessions/1', ['action' => 'cancel'])->assertUnauthorized();
        $this->postJson('/api/v1/sessions/1/review', ['rating' => 5])->assertUnauthorized();
        $this->getJson('/api/v1/conversations')->assertUnauthorized();
        $this->postJson('/api/v1/conversations', ['user_id' => 1])->assertUnauthorized();
        $this->getJson('/api/v1/conversations/1')->assertUnauthorized();
        $this->getJson('/api/v1/conversations/1/poll')->assertUnauthorized();
        $this->getJson('/api/v1/mentor/earnings')->assertUnauthorized();
        $this->getJson('/api/v1/mentor/earnings/summary')->assertUnauthorized();
        $this->getJson('/api/v1/mentor/students')->assertUnauthorized();
        $this->putJson('/api/v1/admin/reviews/1', ['status' => 'archived'])->assertUnauthorized();
    }

    // ---- DST / timezones --------------------------------------------------

    public function test_slots_across_israel_spring_forward_skip_the_missing_hour(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-13 08:00:00', 'UTC'));
        $p = $this->mentor();
        $this->rule($p, 5, '00:00', '05:00', 60); // Friday 2026-03-27: 02:00 does not exist

        $this->assertSame(['00:00', '01:00', '03:00', '04:00'], $this->slotsOn($p, '2026-03-27', 21));
        // Ordinary Friday a week earlier has all five hours.
        $this->assertSame(['00:00', '01:00', '02:00', '03:00', '04:00'], $this->slotsOn($p, '2026-03-20', 21));
    }

    public function test_booking_after_spring_forward_is_stored_in_utc_with_the_new_offset(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-13 08:00:00', 'UTC'));
        $p = $this->mentor();
        $this->rule($p, 5, '00:00', '05:00', 60);

        $this->book($this->user(), $p, '2026-03-27', '03:00')->assertCreated();
        // 03:00 IDT (+03:00) = 00:00 UTC.
        $this->assertSame('2026-03-27 00:00:00', substr((string) DB::table('mentor_sessions')->value('scheduled_at'), 0, 19));

        // The nonexistent 02:00 is not bookable.
        $this->book($this->user(), $p, '2026-03-27', '02:00')->assertUnprocessable();
    }

    public function test_slots_across_israel_fall_back_have_no_duplicates_and_booked_times_disappear(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-20 08:00:00', 'UTC'));
        $p = $this->mentor();
        $this->rule($p, 0, '00:00', '04:00', 60); // Sunday 2026-10-25: 01:00 happens twice

        $this->assertSame(['00:00', '01:00', '02:00', '03:00'], $this->slotsOn($p, '2026-10-25', 10));

        $this->book($this->user(), $p, '2026-10-25', '01:00')->assertCreated();
        $after = $this->slotsOn($p, '2026-10-25', 10);
        $this->assertNotContains('01:00', $after);
        $this->assertContains('02:00', $after);
    }

    public function test_per_mentor_timezone_is_used_and_reported(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-06 08:00:00', 'UTC'));
        $p = $this->mentor(['timezone' => 'America/New_York']);
        $this->rule($p, 1, '09:00', '10:00', 60); // Monday 2026-11-09, EST (+05:00)

        $this->getJson("/api/v1/mentors/{$p->slug}/slots?days=7")
            ->assertOk()->assertJsonPath('timezone', 'America/New_York')
            ->assertJsonPath('data.0.slots.0', '09:00');

        $this->book($this->user(), $p, '2026-11-09', '09:00')->assertCreated()
            ->assertJsonPath('data.timezone', 'America/New_York');
        $this->assertSame('2026-11-09 14:00:00', substr((string) DB::table('mentor_sessions')->value('scheduled_at'), 0, 19));
    }

    public function test_invalid_or_missing_mentor_timezone_falls_back_to_platform_default(): void
    {
        $svc = app(MentorSlotService::class);
        $this->assertSame('Asia/Jerusalem', $svc->zoneFor($this->mentor(['timezone' => 'Mars/Olympus'])));
    }

    public function test_blocked_day_and_blocked_range_remove_slots_and_reject_booking(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-06 08:00:00', 'UTC'));
        $p = $this->mentor();
        $this->rule($p, 1, '09:00', '12:00', 60); // Mondays 11-09, 11-16
        MentorAvailabilityException::create(['mentor_profile_id' => $p->id, 'date' => '2026-11-09', 'is_blocked' => true]);
        MentorAvailabilityException::create(['mentor_profile_id' => $p->id, 'date' => '2026-11-16', 'is_blocked' => true, 'start_time' => '10:00', 'end_time' => '11:00']);
        $student = $this->user();

        $this->assertSame([], $this->slotsOn($p, '2026-11-09'));
        $this->assertSame(['09:00', '11:00'], $this->slotsOn($p, '2026-11-16'));

        $this->book($student, $p, '2026-11-09', '09:00')->assertUnprocessable();
        $this->book($student, $p, '2026-11-16', '10:00')->assertUnprocessable();
        $this->book($student, $p, '2026-11-16', '11:00')->assertCreated();
    }

    // ---- booking rules ----------------------------------------------------

    public function test_cannot_book_past_off_schedule_own_or_ineligible_mentor(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-06 08:00:00', 'UTC'));
        $p = $this->mentor();
        $this->rule($p, 5, '09:00', '12:00', 60); // Fridays; now is Friday 10:00 local
        $student = $this->user();

        $this->book($student, $p, '2026-11-06', '09:00')->assertUnprocessable()->assertJsonValidationErrors('time');
        $this->book($student, $p, '2026-11-13', '13:00')->assertUnprocessable();
        $this->actingAs(User::find($p->user_id))->postJson('/api/v1/sessions', [
            'mentor' => $p->slug, 'date' => '2026-11-13', 'time' => '09:00', 'type' => 'zoom',
        ])->assertUnprocessable()->assertJsonValidationErrors('mentor');

        foreach ([
            $this->mentor(plan: false),
            $this->mentor(status: 'pending'),
            $this->mentor(['is_listed' => false]),
        ] as $bad) {
            $this->rule($bad, 5, '09:00', '12:00');
            $this->book($student, $bad, '2026-11-13', '09:00')->assertUnprocessable()->assertJsonPath('code', 'PROVIDER_UNAVAILABLE');
        }
        $this->assertSame(0, MentorSession::count());

    }

    public function test_two_requests_for_the_same_slot_yield_one_booking_and_a_clean_422(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-06 08:00:00', 'UTC'));
        $p = $this->mentor();
        $this->rule($p, 5, '09:00', '12:00', 60);

        $this->book($this->user(), $p, '2026-11-13', '10:00')->assertCreated();
        $this->book($this->user(), $p, '2026-11-13', '10:00')->assertUnprocessable()->assertJsonValidationErrors('time');
        $this->assertSame(1, MentorSession::count());
    }

    public function test_database_rejects_a_second_live_booking_even_if_the_check_is_bypassed(): void
    {
        $p = $this->mentor();
        $this->mkSession($p, $this->user(), 'pending', '2026-11-13 08:00:00');

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $this->mkSession($p, $this->user(), 'pending', '2026-11-13 08:00:00');
    }

    public function test_race_losing_to_the_unique_index_returns_422_not_500(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-06 08:00:00', 'UTC'));
        $p = $this->mentor();
        $this->rule($p, 5, '09:00', '12:00', 60);
        $first = $this->user();
        $second = $this->user();

        // The availability check passes for the second request, then the first
        // request's insert lands "in between" - only the unique index can stop it.
        $real = app(MentorSlotService::class);
        $stub = new class($real, $first) extends MentorSlotService
        {
            public function __construct(private MentorSlotService $real, private User $winner) {}

            public function zoneFor(MentorProfile $profile): string
            {
                return $this->real->zoneFor($profile);
            }

            public function isBookable(MentorProfile $profile, CarbonImmutable $moment, int $durationMinutes = 30): bool
            {
                $ok = $this->real->isBookable($profile, $moment, $durationMinutes);
                MentorSession::create([
                    'mentor_profile_id' => $profile->id, 'mentor_id' => $profile->user_id, 'student_id' => $this->winner->id,
                    'type' => 'zoom', 'status' => 'pending', 'scheduled_at' => $moment->utc(), 'price_cents' => 0,
                ]);

                return $ok;
            }
        };
        $this->app->instance(MentorSlotService::class, $stub);

        $this->book($second, $p, '2026-11-13', '10:00')->assertUnprocessable()->assertJsonValidationErrors('time');
    }

    public function test_cancelled_or_declined_slot_can_be_booked_again(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-06 08:00:00', 'UTC'));
        $p = $this->mentor();
        $this->rule($p, 5, '09:00', '12:00', 60);
        $a = $this->user();
        $b = $this->user();

        $id = $this->book($a, $p, '2026-11-13', '10:00')->assertCreated()->json('data.id');
        $this->actingAs($a)->postJson("/api/v1/sessions/{$id}", ['action' => 'cancel'])->assertOk();
        $id2 = $this->book($b, $p, '2026-11-13', '10:00')->assertCreated()->json('data.id');
        $this->actingAs(User::find($p->user_id))->postJson("/api/v1/sessions/{$id2}", ['action' => 'decline'])->assertOk();
        $this->book($this->user(), $p, '2026-11-13', '10:00')->assertCreated();
        $this->assertSame(3, MentorSession::count());
    }

    // ---- lifecycle --------------------------------------------------------

    public function test_full_lifecycle_notifications_and_permissions(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-06 08:00:00', 'UTC'));
        $p = $this->mentor();
        $mentor = User::find($p->user_id);
        $this->rule($p, 5, '09:00', '12:00', 60);
        $student = $this->user();
        $other = $this->user();

        $id = $this->book($student, $p, '2026-11-13', '10:00')->assertCreated()->json('data.id');
        $this->assertDatabaseHas('notifications', ['user_id' => $mentor->id, 'type' => 'booking.requested']);

        $this->actingAs($student)->postJson("/api/v1/sessions/{$id}", ['action' => 'accept'])->assertForbidden();
        $this->actingAs($other)->postJson("/api/v1/sessions/{$id}", ['action' => 'cancel'])->assertForbidden();
        $this->actingAs($other)->getJson("/api/v1/sessions/{$id}")->assertForbidden();
        $this->actingAs($mentor)->postJson("/api/v1/sessions/{$id}", ['action' => 'complete'])->assertUnprocessable()
            ->assertJsonPath('code', 'INVALID_SESSION_TRANSITION'); // pending cannot be completed

        $this->actingAs($mentor)->postJson("/api/v1/sessions/{$id}", ['action' => 'accept'])->assertOk()->assertJsonPath('data.status', 'upcoming');
        $this->assertDatabaseHas('notifications', ['user_id' => $student->id, 'type' => 'booking.accepted']);
        $this->actingAs($mentor)->postJson("/api/v1/sessions/{$id}", ['action' => 'accept'])->assertUnprocessable();
        $this->actingAs($mentor)->postJson("/api/v1/sessions/{$id}", ['action' => 'decline'])->assertUnprocessable();

        // Not before the session has started: the booking is still in the future.
        $this->actingAs($mentor)->postJson("/api/v1/sessions/{$id}", ['action' => 'complete'])->assertUnprocessable()
            ->assertJsonValidationErrors('action');
        $this->assertSame('upcoming', MentorSession::find($id)->status);

        $this->travelTo(CarbonImmutable::parse('2026-11-13 09:00:00', 'UTC')->addHours(2));
        $this->actingAs($mentor)->postJson("/api/v1/sessions/{$id}", ['action' => 'complete'])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertDatabaseHas('notifications', ['user_id' => $student->id, 'type' => 'session.completed']);

        foreach (['accept', 'decline', 'cancel', 'complete'] as $action) {
            $this->actingAs($mentor)->postJson("/api/v1/sessions/{$id}", ['action' => $action])->assertUnprocessable();
        }
        $this->actingAs($student)->postJson("/api/v1/sessions/{$id}", ['action' => 'cancel'])->assertUnprocessable();
        $this->assertSame('completed', MentorSession::find($id)->status);
    }

    public function test_provider_only_actions_are_refused_to_the_student_with_403_in_every_state(): void
    {
        // Authorization must come before state validation: the answer for a student must not
        // depend on (or hint at) the session's state.
        $p = $this->mentor();
        $student = $this->user();

        foreach (['pending', 'upcoming', 'completed', 'cancelled', 'declined'] as $i => $status) {
            // One slot per session: live (pending/upcoming) bookings are unique per slot.
            $session = $this->mkSession($p, $student, $status, sprintf('2026-11-%02d 10:00:00', 20 + $i));
            foreach (['accept', 'decline', 'complete'] as $action) {
                $this->actingAs($student)
                    ->postJson("/api/v1/sessions/{$session->id}", ['action' => $action])
                    ->assertForbidden();
            }
            $this->assertSame($status, $session->fresh()->status, "{$status} session was changed by a student");
        }
    }

    public function test_cancel_and_decline_notify_the_other_side_and_lists_are_scoped(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-06 08:00:00', 'UTC'));
        $p = $this->mentor();
        $mentor = User::find($p->user_id);
        $this->rule($p, 5, '09:00', '12:00', 60);
        $student = $this->user();

        $a = $this->book($student, $p, '2026-11-13', '09:00')->json('data.id');
        $this->actingAs($student)->postJson("/api/v1/sessions/{$a}", ['action' => 'cancel', 'reason' => 'busy'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertDatabaseHas('notifications', ['user_id' => $mentor->id, 'type' => 'session.cancelled']);
        $this->actingAs($student)->postJson("/api/v1/sessions/{$a}", ['action' => 'cancel'])->assertUnprocessable();

        $b = $this->book($student, $p, '2026-11-13', '10:00')->json('data.id');
        $this->actingAs($mentor)->postJson("/api/v1/sessions/{$b}", ['action' => 'decline', 'reason' => 'sorry'])->assertOk()->assertJsonPath('data.status', 'declined');
        $this->assertDatabaseHas('notifications', ['user_id' => $student->id, 'type' => 'booking.declined']);

        $c = $this->book($student, $p, '2026-11-13', '11:00')->json('data.id');
        $this->actingAs($mentor)->postJson("/api/v1/sessions/{$c}", ['action' => 'accept'])->assertOk();
        $this->actingAs($mentor)->postJson("/api/v1/sessions/{$c}", ['action' => 'cancel'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->actingAs($student)->getJson('/api/v1/sessions')->assertOk()->assertJsonCount(3, 'data');
        $this->actingAs($this->user())->getJson('/api/v1/sessions')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_mentor_without_active_plan_cannot_accept_but_can_cancel(): void
    {
        $p = $this->mentor();
        $mentor = User::find($p->user_id);
        $s = $this->mkSession($p, $this->user(), 'pending', '2026-11-20 08:00:00');
        $mentor->forceFill(['provider_plan_active' => false])->save();

        $this->actingAs($mentor)->postJson("/api/v1/sessions/{$s->id}", ['action' => 'accept'])->assertForbidden();
        $this->actingAs($mentor)->postJson("/api/v1/sessions/{$s->id}", ['action' => 'cancel'])->assertOk();
    }

    // ---- reviews ----------------------------------------------------------

    public function test_reviews_only_by_the_student_of_a_completed_session_with_bounds_and_aggregate(): void
    {
        $p = $this->mentor();
        $mentor = User::find($p->user_id);
        $student = $this->user();
        $other = $this->user();
        $pending = $this->mkSession($p, $student, 'pending', '2026-11-20 08:00:00');
        $done = $this->mkSession($p, $student, 'completed', '2026-11-19 08:00:00');

        $this->actingAs($student)->postJson("/api/v1/sessions/{$pending->id}/review", ['rating' => 5])->assertUnprocessable();
        $this->actingAs($other)->postJson("/api/v1/sessions/{$done->id}/review", ['rating' => 5])->assertNotFound();
        $this->actingAs($mentor)->postJson("/api/v1/sessions/{$done->id}/review", ['rating' => 5])->assertForbidden();
        $this->actingAs($student)->postJson("/api/v1/sessions/{$done->id}/review", ['rating' => 0])->assertUnprocessable();
        $this->actingAs($student)->postJson("/api/v1/sessions/{$done->id}/review", ['rating' => 6])->assertUnprocessable();

        $this->actingAs($student)->postJson("/api/v1/sessions/{$done->id}/review", ['rating' => 4, 'comment' => 'ok'])->assertCreated();
        $this->actingAs($student)->postJson("/api/v1/sessions/{$done->id}/review", ['rating' => 5])->assertOk();
        $this->assertSame(1, SessionReview::count());

        $done2 = $this->mkSession($p, $student, 'completed', '2026-11-18 08:00:00');
        $this->actingAs($student)->postJson("/api/v1/sessions/{$done2->id}/review", ['rating' => 2])->assertCreated();
        $p->refresh();
        $this->assertEquals(3.5, $p->rating_avg);
        $this->assertSame(2, $p->rating_count);
    }

    public function test_moderation_survives_resubmission_and_admin_moderation_updates_the_aggregate(): void
    {
        $p = $this->mentor();
        $student = $this->user();
        $admin = $this->user('admin');
        $s = $this->mkSession($p, $student, 'completed', '2026-11-19 08:00:00');
        $this->actingAs($student)->postJson("/api/v1/sessions/{$s->id}/review", ['rating' => 1])->assertCreated();
        $reviewId = SessionReview::first()->id;
        $this->assertEquals(1, $p->fresh()->rating_avg);

        $this->actingAs($admin)->putJson("/api/v1/admin/reviews/{$reviewId}", ['status' => 'archived'])->assertOk();
        $this->assertSame(0, $p->fresh()->rating_count);

        $this->actingAs($student)->postJson("/api/v1/sessions/{$s->id}/review", ['rating' => 5])->assertOk();
        $this->assertSame('archived', SessionReview::first()->status);
        $this->assertSame(0, $p->fresh()->rating_count);

        $this->actingAs($admin)->putJson("/api/v1/admin/reviews/{$reviewId}", ['status' => 'published'])->assertOk();
        $this->assertSame(1, $p->fresh()->rating_count);
        $this->assertEquals(5, $p->fresh()->rating_avg);

        $this->actingAs($student)->putJson("/api/v1/admin/reviews/{$reviewId}", ['status' => 'archived'])->assertForbidden();
        $this->actingAs($student)->putJson("/api/v1/reviews/{$reviewId}", ['status' => 'archived'])->assertForbidden();

        $this->actingAs($admin)->deleteJson("/api/v1/admin/reviews/{$reviewId}")->assertOk();
        $this->assertSame(0, $p->fresh()->rating_count);
        $this->assertEquals(0, $p->fresh()->rating_avg);
    }

    // ---- messaging --------------------------------------------------------

    /** Client decision 2026-11-27 (#34): students write to any publicly available provider without a booking. */
    public function test_student_may_message_a_bookable_mentor_but_not_arbitrary_users(): void
    {
        $p = $this->mentor();
        $student = $this->user();
        $stranger = $this->user();
        $hidden = $this->mentor(plan: false);

        $this->actingAs($student)->postJson('/api/v1/conversations', ['mentor' => $p->slug, 'body' => 'hi'])->assertCreated();
        $this->actingAs($student)->postJson('/api/v1/conversations', ['user_id' => $stranger->id, 'body' => 'spam'])->assertForbidden();
        $this->actingAs($student)->postJson('/api/v1/conversations', ['user_id' => $hidden->user_id])->assertForbidden();
        $this->actingAs($student)->postJson('/api/v1/conversations', ['mentor' => $hidden->slug])->assertNotFound();
        $this->actingAs($student)->postJson('/api/v1/conversations', ['user_id' => $student->id])->assertUnprocessable();
        $this->assertSame(1, Conversation::count());
    }

    public function test_mentor_cannot_cold_message_students_but_can_message_booked_students(): void
    {
        $p = $this->mentor();
        $mentor = User::find($p->user_id);
        $booked = $this->user();
        $stranger = $this->user();
        $this->mkSession($p, $booked, 'pending', '2026-11-20 08:00:00');

        $this->actingAs($mentor)->postJson('/api/v1/conversations', ['user_id' => $stranger->id, 'body' => 'x'])->assertForbidden();
        $this->actingAs($mentor)->postJson('/api/v1/conversations', ['user_id' => $booked->id, 'body' => 'hello'])->assertCreated();
    }

    public function test_conversation_cross_user_access_ordering_unread_and_paging(): void
    {
        $p = $this->mentor();
        $mentor = User::find($p->user_id);
        $student = $this->user();
        $outsider = $this->user();

        $cid = $this->actingAs($student)->postJson('/api/v1/conversations', ['mentor' => $p->slug])->json('data.id');
        foreach (range(1, 5) as $i) {
            $this->actingAs($student)->postJson("/api/v1/conversations/{$cid}/messages", ['body' => "m{$i}"])->assertCreated();
        }
        $this->actingAs($mentor)->getJson("/api/v1/conversations/{$cid}")->assertOk()
            ->assertJsonPath('data.messages.0.body', 'm1')->assertJsonPath('data.messages.4.body', 'm5');

        $this->assertSame(0, $this->actingAs($student)->getJson('/api/v1/conversations')->json('data.0.unread_count'));
        $this->actingAs($mentor)->postJson("/api/v1/conversations/{$cid}/messages", ['body' => 'reply'])->assertCreated();
        $this->assertSame(1, $this->actingAs($student)->getJson('/api/v1/conversations')->json('data.0.unread_count'));
        $this->actingAs($student)->getJson("/api/v1/conversations/{$cid}")->assertOk();
        $this->assertSame(0, $this->actingAs($student)->getJson('/api/v1/conversations')->json('data.0.unread_count'));

        $page = $this->actingAs($student)->getJson("/api/v1/conversations/{$cid}?limit=2")->assertOk();
        $this->assertSame(['m5', 'reply'], array_column($page->json('data.messages'), 'body'));
        $this->assertTrue($page->json('data.has_more'));
        $firstId = $page->json('data.messages.0.id');
        $older = $this->actingAs($student)->getJson("/api/v1/conversations/{$cid}?limit=2&before_id={$firstId}")->json('data');
        $this->assertSame(['m3', 'm4'], array_column($older['messages'], 'body'));

        $this->actingAs($outsider)->getJson("/api/v1/conversations/{$cid}")->assertForbidden();
        $this->actingAs($outsider)->getJson("/api/v1/conversations/{$cid}/poll?timeout=0")->assertForbidden();
        $this->actingAs($outsider)->postJson("/api/v1/conversations/{$cid}/messages", ['body' => 'x'])->assertForbidden();
        $this->actingAs($outsider)->getJson('/api/v1/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($student)->getJson('/api/v1/conversations/99999')->assertNotFound();
    }

    public function test_poll_returns_only_newer_messages_and_message_body_is_validated(): void
    {
        $p = $this->mentor();
        $mentor = User::find($p->user_id);
        $student = $this->user();
        $cid = $this->actingAs($student)->postJson('/api/v1/conversations', ['mentor' => $p->slug])->json('data.id');
        $m1 = $this->actingAs($student)->postJson("/api/v1/conversations/{$cid}/messages", ['body' => 'one'])->json('data.id');
        $this->actingAs($student)->postJson("/api/v1/conversations/{$cid}/messages", ['body' => 'two'])->assertCreated();

        $r = $this->actingAs($mentor)->getJson("/api/v1/conversations/{$cid}/poll?after_id={$m1}&timeout=0")->assertOk();
        $this->assertSame(['two'], array_column($r->json('data.messages'), 'body'));
        $this->actingAs($mentor)->getJson("/api/v1/conversations/{$cid}/poll?after_id=999999&timeout=0")->assertOk()->assertJsonCount(0, 'data.messages');

        $this->actingAs($student)->postJson("/api/v1/conversations/{$cid}/messages", ['body' => ''])->assertUnprocessable();
        $this->actingAs($student)->postJson("/api/v1/conversations/{$cid}/messages", ['body' => '   '])->assertUnprocessable();
        $this->actingAs($student)->postJson("/api/v1/conversations/{$cid}/messages", ['body' => str_repeat('a', 5001)])->assertUnprocessable();
        $this->actingAs($student)->postJson("/api/v1/conversations/{$cid}/messages", ['body' => str_repeat('a', 5000)])->assertCreated();
        $this->assertDatabaseHas('notifications', ['user_id' => $mentor->id, 'type' => 'message.received']);
    }

    // ---- earnings ---------------------------------------------------------

    public function test_earnings_arithmetic_counts_only_completed_and_upcoming_and_rounds_per_session(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00', 'UTC'));
        // The arithmetic below is written for a 15 % fee; the platform default is now 5 %, so pin the rate explicitly.
        \App\Models\CommissionSetting::create(['model' => 'percentage', 'percentage_rate' => 0.15, 'fixed_fee_cents' => 0, 'currency' => 'ILS']);
        $p = $this->mentor();
        $mentor = User::find($p->user_id);
        $st = $this->user();

        // 999 cents -> fee round(149.85)=150 -> net 849.  1000 -> fee 150 -> net 850.
        $this->mkSession($p, $st, 'completed', '2026-11-10 08:00:00', 999, 'paid');
        $this->mkSession($p, $st, 'completed', '2026-11-11 08:00:00', 1000, 'paid');
        $this->mkSession($p, $st, 'upcoming', '2026-11-25 08:00:00', 2000);            // unpaid, this month -> 1700
        $this->mkSession($p, $st, 'completed', '2026-10-05 08:00:00', 4000, 'unpaid'); // last month -> 3400
        // Never earn:
        $this->mkSession($p, $st, 'cancelled', '2026-11-12 08:00:00', 9000, 'paid');
        $this->mkSession($p, $st, 'declined', '2026-11-13 08:00:00', 9000);
        $this->mkSession($p, $st, 'pending', '2026-11-26 08:00:00', 9000);
        // Another mentor's money never leaks in.
        $this->mkSession($this->mentor(), $st, 'completed', '2026-11-10 09:00:00', 7000, 'paid');

        $d = $this->actingAs($mentor)->getJson('/api/v1/mentor/earnings/summary')->assertOk()->json('data');
        $this->assertEquals(16.99, $d['available']);
        $this->assertEquals(16.99, $d['lifetime']);
        // B-30: pending = delivered but unpaid (the October session); the future accepted session is reported as expected.
        $this->assertEquals(34.00, $d['pending']);
        $this->assertEquals(17.00, $d['expected']);
        // Client feedback X-2: month-to-date counts COMPLETED sessions only; the accepted future session is "expected this month".
        $this->assertEquals(16.99, $d['this_month']);
        $this->assertEquals(17.00, $d['expected_this_month']);
        $this->assertEquals(0.15, $d['fee_rate']);
        $this->assertEquals(33.99, $d['monthly'][5]['value']); // November
        $this->assertEquals(34.00, $d['monthly'][4]['value']); // October

        $rows = $this->actingAs($mentor)->getJson('/api/v1/mentor/earnings')->assertOk()->json('data');
        $this->assertCount(4, $rows);
        $this->assertEqualsWithDelta(
            $d['available'] + $d['pending'] + $d['expected'],
            array_sum(array_column($rows, 'net')),
            0.001,
            'listed rows must add up to the summary'
        );
        $row999 = collect($rows)->firstWhere('amount', 9.99);
        $this->assertSame(1.5, $row999['fee']);
        $this->assertSame(8.49, $row999['net']);
    }

    public function test_earnings_for_a_mentor_with_no_sessions_are_zero_and_other_users_are_blocked(): void
    {
        $p = $this->mentor();
        $d = $this->actingAs(User::find($p->user_id))->getJson('/api/v1/mentor/earnings/summary')->assertOk()->json('data');
        $this->assertEquals(0, $d['available']);
        $this->assertEquals(0, $d['pending']);
        $this->assertCount(6, $d['monthly']);

        $this->actingAs($this->user())->getJson('/api/v1/mentor/earnings/summary')->assertForbidden();
    }
}
