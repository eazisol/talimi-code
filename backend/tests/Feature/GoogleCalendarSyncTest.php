<?php

namespace Tests\Feature;

use App\Models\CalendarBusyBlock;
use App\Models\CalendarEventLink;
use App\Models\MentorAvailability;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use App\Services\GoogleCalendarService;
use App\Services\GoogleService;
use App\Services\MentorSlotService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The sync window is one month behind to one month ahead, and anything that has
 * already started must never be written to Google.
 */
class GoogleCalendarSyncTest extends TestCase
{
    use RefreshDatabase;

    private const EVENTS_URL = 'https://www.googleapis.com/calendar/v3/calendars/primary/events*';

    private function connectedUser(string $email, string $role = 'student'): User
    {
        $user = User::create([
            'name' => ucfirst(explode('@', $email)[0]),
            'email' => $email,
            'password' => 'password',
            'role' => $role,
        ]);

        $user->forceFill([
            'google_id' => 'g-'.$user->id,
            'google_refresh_token' => Crypt::encryptString('refresh-token'),
            'google_access_token' => Crypt::encryptString('access-token'),
            'google_token_expires_at' => now()->addHour(),
            'google_scopes' => GoogleService::CALENDAR_SCOPES,
        ])->save();

        return $user->refresh();
    }

    private function makeSession(User $student, User $mentor, MentorProfile $profile, CarbonImmutable $at, string $status = 'upcoming'): MentorSession
    {
        return MentorSession::create([
            'mentor_profile_id' => $profile->id,
            'mentor_id' => $mentor->id,
            'student_id' => $student->id,
            'type' => 'zoom',
            'status' => $status,
            'scheduled_at' => $at,
            'duration_minutes' => 30,
            'timezone' => 'UTC',
        ]);
    }

    private function makeProfile(User $mentor): MentorProfile
    {
        return MentorProfile::create([
            'user_id' => $mentor->id,
            'slug' => 'mentor-'.$mentor->id,
            'timezone' => 'UTC',
        ]);
    }

    private function calendar(): GoogleCalendarService
    {
        return app(GoogleCalendarService::class);
    }

    public function test_the_window_is_one_month_behind_and_one_month_ahead(): void
    {
        $calendar = $this->calendar();
        $now = CarbonImmutable::parse('2026-06-15 12:00:00');

        $this->assertSame('2026-05-15', $calendar->windowStart($now)->toDateString());
        $this->assertSame('2026-07-15', $calendar->windowEnd($now)->toDateString());
    }

    public function test_only_future_sessions_inside_the_window_are_writable(): void
    {
        $calendar = $this->calendar();
        $now = CarbonImmutable::parse('2026-06-15 12:00:00');

        $student = $this->connectedUser('student@example.com');
        $mentor = $this->connectedUser('mentor@example.com', 'mentor');
        $profile = $this->makeProfile($mentor);

        $past = $this->makeSession($student, $mentor, $profile, $now->subWeek());
        $future = $this->makeSession($student, $mentor, $profile, $now->addWeek());
        $beyond = $this->makeSession($student, $mentor, $profile, $now->addMonths(2));

        $this->assertFalse($calendar->isWritable($past, $now), 'A session that already happened is read only.');
        $this->assertTrue($calendar->isWritable($future, $now));
        $this->assertFalse($calendar->isWritable($beyond, $now), 'Beyond one month ahead is out of the window.');
    }

    public function test_push_creates_events_for_upcoming_sessions_only_and_leaves_the_past_alone(): void
    {
        Http::fake([self::EVENTS_URL => Http::response(['id' => 'evt-new'], 200)]);

        $now = CarbonImmutable::now();
        $student = $this->connectedUser('student@example.com');
        $mentor = $this->connectedUser('mentor@example.com', 'mentor');
        $profile = $this->makeProfile($mentor);

        // Inside the window but already over — must not be touched.
        $past = $this->makeSession($student, $mentor, $profile, $now->subWeeks(2));
        $future = $this->makeSession($student, $mentor, $profile, $now->addWeek());

        $result = $this->calendar()->pushSessions($student, $now);

        $this->assertSame(1, $result['pushed']);
        $this->assertSame(1, $result['skipped']);

        $this->assertDatabaseHas('calendar_event_links', [
            'mentor_session_id' => $future->id,
            'user_id' => $student->id,
            'google_event_id' => 'evt-new',
        ]);
        $this->assertDatabaseMissing('calendar_event_links', [
            'mentor_session_id' => $past->id,
        ]);
    }

    public function test_cancelling_a_future_session_deletes_its_event(): void
    {
        Http::fake([self::EVENTS_URL => Http::response('', 204)]);

        $now = CarbonImmutable::now();
        $student = $this->connectedUser('student@example.com');
        $mentor = $this->connectedUser('mentor@example.com', 'mentor');
        $profile = $this->makeProfile($mentor);

        $session = $this->makeSession($student, $mentor, $profile, $now->addWeek(), 'cancelled');

        CalendarEventLink::create([
            'mentor_session_id' => $session->id,
            'user_id' => $student->id,
            'google_event_id' => 'evt-1',
            'synced_at' => now(),
        ]);

        $result = $this->calendar()->pushSessions($student, $now);

        $this->assertSame(1, $result['removed']);
        $this->assertDatabaseMissing('calendar_event_links', ['mentor_session_id' => $session->id]);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE');
    }

    public function test_a_cancelled_session_in_the_past_is_never_deleted_from_google(): void
    {
        Http::fake([self::EVENTS_URL => Http::response('', 204)]);

        $now = CarbonImmutable::now();
        $student = $this->connectedUser('student@example.com');
        $mentor = $this->connectedUser('mentor@example.com', 'mentor');
        $profile = $this->makeProfile($mentor);

        $session = $this->makeSession($student, $mentor, $profile, $now->subWeeks(2), 'cancelled');

        CalendarEventLink::create([
            'mentor_session_id' => $session->id,
            'user_id' => $student->id,
            'google_event_id' => 'evt-old',
            'synced_at' => now(),
        ]);

        $result = $this->calendar()->pushSessions($student, $now);

        $this->assertSame(0, $result['removed']);
        $this->assertDatabaseHas('calendar_event_links', ['google_event_id' => 'evt-old']);
        Http::assertNothingSent();
    }

    public function test_sync_session_writes_to_both_participants_calendars(): void
    {
        Http::fake([self::EVENTS_URL => Http::response(['id' => 'evt-shared'], 200)]);

        $now = CarbonImmutable::now();
        $student = $this->connectedUser('student@example.com');
        $mentor = $this->connectedUser('mentor@example.com', 'mentor');
        $profile = $this->makeProfile($mentor);

        $session = $this->makeSession($student, $mentor, $profile, $now->addWeek());

        $this->calendar()->syncSession($session, $now);

        $this->assertDatabaseHas('calendar_event_links', ['mentor_session_id' => $session->id, 'user_id' => $student->id]);
        $this->assertDatabaseHas('calendar_event_links', ['mentor_session_id' => $session->id, 'user_id' => $mentor->id]);
    }

    public function test_a_participant_without_calendar_access_is_skipped(): void
    {
        Http::fake([self::EVENTS_URL => Http::response(['id' => 'evt-one'], 200)]);

        $now = CarbonImmutable::now();
        $student = $this->connectedUser('student@example.com');
        $mentor = User::create([
            'name' => 'Offline Mentor',
            'email' => 'offline@example.com',
            'password' => 'password',
            'role' => 'mentor',
        ]);
        $profile = $this->makeProfile($mentor);

        $session = $this->makeSession($student, $mentor, $profile, $now->addWeek());

        $this->calendar()->syncSession($session, $now);

        $this->assertDatabaseHas('calendar_event_links', ['user_id' => $student->id]);
        $this->assertDatabaseMissing('calendar_event_links', ['user_id' => $mentor->id]);
    }

    public function test_busy_import_stores_real_commitments_and_ignores_the_rest(): void
    {
        $now = CarbonImmutable::now();
        $mentor = $this->connectedUser('mentor@example.com', 'mentor');

        Http::fake([self::EVENTS_URL => Http::response([
            'items' => [
                [
                    'id' => 'busy-1',
                    'summary' => 'Dentist',
                    'start' => ['dateTime' => $now->addDays(2)->toRfc3339String()],
                    'end' => ['dateTime' => $now->addDays(2)->addHour()->toRfc3339String()],
                ],
                [
                    // Talimi's own booking must not block its own slot.
                    'id' => 'talimi-1',
                    'summary' => 'Talimi session',
                    'start' => ['dateTime' => $now->addDays(3)->toRfc3339String()],
                    'end' => ['dateTime' => $now->addDays(3)->addHour()->toRfc3339String()],
                    'extendedProperties' => ['private' => ['talimi_session_id' => '42']],
                ],
                [
                    // Marked "free" in Google — not a commitment.
                    'id' => 'free-1',
                    'transparency' => 'transparent',
                    'start' => ['dateTime' => $now->addDays(4)->toRfc3339String()],
                    'end' => ['dateTime' => $now->addDays(4)->addHour()->toRfc3339String()],
                ],
                [
                    // The user declined this invitation.
                    'id' => 'declined-1',
                    'attendees' => [['self' => true, 'responseStatus' => 'declined']],
                    'start' => ['dateTime' => $now->addDays(5)->toRfc3339String()],
                    'end' => ['dateTime' => $now->addDays(5)->addHour()->toRfc3339String()],
                ],
                [
                    'id' => 'allday-1',
                    'summary' => 'Conference',
                    'start' => ['date' => $now->addDays(6)->toDateString()],
                    'end' => ['date' => $now->addDays(7)->toDateString()],
                ],
            ],
        ], 200)]);

        $count = $this->calendar()->importBusyBlocks($mentor, $now);

        $this->assertSame(2, $count);
        $this->assertDatabaseHas('calendar_busy_blocks', ['google_event_id' => 'busy-1']);
        $this->assertDatabaseHas('calendar_busy_blocks', ['google_event_id' => 'allday-1', 'is_all_day' => true]);

        foreach (['talimi-1', 'free-1', 'declined-1'] as $ignored) {
            $this->assertDatabaseMissing('calendar_busy_blocks', ['google_event_id' => $ignored]);
        }
    }

    public function test_busy_blocks_that_vanish_from_google_are_pruned(): void
    {
        $now = CarbonImmutable::now();
        $mentor = $this->connectedUser('mentor@example.com', 'mentor');

        CalendarBusyBlock::create([
            'user_id' => $mentor->id,
            'google_event_id' => 'gone-1',
            'starts_at' => $now->addDays(2),
            'ends_at' => $now->addDays(2)->addHour(),
        ]);

        Http::fake([self::EVENTS_URL => Http::response(['items' => []], 200)]);

        $this->calendar()->importBusyBlocks($mentor, $now);

        $this->assertDatabaseMissing('calendar_busy_blocks', ['google_event_id' => 'gone-1']);
    }

    public function test_an_imported_busy_time_removes_the_matching_bookable_slot(): void
    {
        $mentor = $this->connectedUser('mentor@example.com', 'mentor');
        $profile = $this->makeProfile($mentor);

        // A wide open day tomorrow, in UTC to keep the arithmetic obvious.
        $tomorrow = CarbonImmutable::now('UTC')->addDay();

        MentorAvailability::create([
            'mentor_profile_id' => $profile->id,
            'weekday' => (int) $tomorrow->dayOfWeek,
            'start_time' => '09:00',
            'end_time' => '12:00',
            'slot_minutes' => 60,
        ]);

        $slots = app(MentorSlotService::class)->upcoming($profile, 3);
        $day = collect($slots)->firstWhere('date', $tomorrow->toDateString());
        $this->assertNotNull($day);
        $this->assertContains('10:00', $day['slots']);

        // Google says the mentor is busy 10:00-11:00 that day.
        CalendarBusyBlock::create([
            'user_id' => $mentor->id,
            'google_event_id' => 'busy-10',
            'starts_at' => $tomorrow->setTime(10, 0),
            'ends_at' => $tomorrow->setTime(11, 0),
        ]);

        $after = app(MentorSlotService::class)->upcoming($profile, 3);
        $dayAfter = collect($after)->firstWhere('date', $tomorrow->toDateString());

        $this->assertNotContains('10:00', $dayAfter['slots'], 'A Google commitment must remove that slot.');
        $this->assertContains('09:00', $dayAfter['slots'], 'Untouched hours stay bookable.');

        $this->assertFalse(
            app(MentorSlotService::class)->isBookable($profile, $tomorrow->setTime(10, 0)),
            'Booking straight into a busy time must be rejected.',
        );
    }

    public function test_disconnecting_calendar_keeps_drive_connected(): void
    {
        $user = $this->connectedUser('both@example.com');
        $user->forceFill([
            'google_scopes' => array_merge(GoogleService::CALENDAR_SCOPES, GoogleService::DRIVE_SCOPES),
        ])->save();

        CalendarBusyBlock::create([
            'user_id' => $user->id,
            'google_event_id' => 'b1',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(),
        ]);

        $this->actingAs($user)
            ->deleteJson('/api/v1/calendar/disconnect')
            ->assertOk();

        $user->refresh();

        $this->assertFalse(app(GoogleService::class)->hasCalendarAccess($user));
        $this->assertTrue(app(GoogleService::class)->hasDriveAccess($user), 'Drive must survive a Calendar disconnect.');
        $this->assertNotNull($user->google_refresh_token, 'The shared grant is still needed by Drive.');
        $this->assertDatabaseMissing('calendar_busy_blocks', ['user_id' => $user->id]);
    }

    public function test_status_reports_the_window_and_sync_requires_a_connection(): void
    {
        $connected = $this->connectedUser('connected@example.com');

        $this->actingAs($connected)
            ->getJson('/api/v1/calendar/status')
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('window.months_behind', 1)
            ->assertJsonPath('window.months_ahead', 1);

        $plain = User::create([
            'name' => 'Plain',
            'email' => 'plain@example.com',
            'password' => 'password',
            'role' => 'student',
        ]);

        $this->actingAs($plain)
            ->getJson('/api/v1/calendar/status')
            ->assertOk()
            ->assertJsonPath('connected', false);

        $this->actingAs($plain)
            ->postJson('/api/v1/calendar/sync')
            ->assertStatus(409)
            ->assertJsonPath('code', 'GOOGLE_CALENDAR_NOT_CONNECTED');
    }
}
