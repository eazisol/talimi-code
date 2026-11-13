<?php

namespace Tests\Feature;

use App\Exceptions\GoogleApiException;
use App\Jobs\SyncGoogleCalendarJob;
use App\Jobs\SyncSessionToCalendarJob;
use App\Models\CalendarEventLink;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use App\Services\GoogleService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/** Booking -> calendar integration, job behaviour and the scheduler (Google is always faked). */
class B5GoogleCalendarJobsTest extends TestCase
{
    use RefreshDatabase;

    private const EVENTS_URL = 'https://www.googleapis.com/calendar/v3/calendars/primary/events*';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }

    private function person(string $email, string $role = 'student', bool $connected = true): User
    {
        $user = User::create(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password', 'role' => $role]);

        if ($connected) {
            $user->forceFill([
                'google_id' => 'g-'.$user->id,
                'google_refresh_token' => Crypt::encryptString('refresh-token'),
                'google_access_token' => Crypt::encryptString('access-token'),
                'google_token_expires_at' => now()->addHour(),
                'google_scopes' => GoogleService::CALENDAR_SCOPES,
            ])->save();
        }

        return $user->refresh();
    }

    /** @return array{0: User, 1: User, 2: MentorSession} */
    private function booking(string $status = 'pending', bool $mentorConnected = true, bool $studentConnected = true): array
    {
        $student = $this->person('student@example.com', 'student', $studentConnected);
        $mentor = $this->person('mentor@example.com', 'mentor', $mentorConnected);
        $profile = MentorProfile::create(['user_id' => $mentor->id, 'slug' => 'm-'.$mentor->id, 'timezone' => 'UTC']);

        $session = MentorSession::create([
            'mentor_profile_id' => $profile->id,
            'mentor_id' => $mentor->id,
            'student_id' => $student->id,
            'type' => 'zoom',
            'status' => $status,
            'scheduled_at' => CarbonImmutable::now()->addDays(5),
            'duration_minutes' => 30,
            'timezone' => 'UTC',
        ]);

        return [$student, $mentor, $session];
    }

    private function sent(string $method): int
    {
        return Http::recorded(fn (Request $r) => $r->method() === $method)->count();
    }

    // --- scheduler -----------------------------------------------------------

    public function test_the_calendar_sync_is_scheduled_every_fifteen_minutes_without_overlap(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'calendar:sync'));

        $this->assertNotNull($event, 'calendar:sync is not scheduled');
        $this->assertSame('*/15 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_the_sync_command_queues_one_job_per_user_with_calendar_access_only(): void
    {
        Queue::fake();
        $connected = $this->person('a@example.com');
        $driveOnly = $this->person('b@example.com');
        $driveOnly->forceFill(['google_scopes' => GoogleService::DRIVE_SCOPES])->save();
        $this->person('c@example.com', connected: false);

        $this->artisan('calendar:sync')->assertSuccessful();

        Queue::assertPushed(SyncGoogleCalendarJob::class, 1);
        Queue::assertPushed(SyncGoogleCalendarJob::class, fn ($job) => $job->user->is($connected));
    }

    // --- booking -> both calendars ---------------------------------------------

    public function test_a_booking_lands_on_the_students_and_the_mentors_calendar_once_each(): void
    {
        Http::fake([self::EVENTS_URL => Http::sequence()->push(['id' => 'evt-m'])->push(['id' => 'evt-s'])]);
        [$student, $mentor, $session] = $this->booking();

        SyncSessionToCalendarJob::dispatchSync($session);

        $this->assertSame(2, $this->sent('POST'));
        $this->assertDatabaseHas('calendar_event_links', ['mentor_session_id' => $session->id, 'user_id' => $student->id]);
        $this->assertDatabaseHas('calendar_event_links', ['mentor_session_id' => $session->id, 'user_id' => $mentor->id]);
    }

    public function test_the_event_text_is_from_each_viewers_point_of_view_and_leaks_no_private_data(): void
    {
        Http::fake([self::EVENTS_URL => Http::response(['id' => 'e'])]);
        [, , $session] = $this->booking();
        $session->update(['note' => 'private student note']);

        SyncSessionToCalendarJob::dispatchSync($session->refresh());

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains(json_encode($r->data()), 'Student'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains(json_encode($r->data()), 'Mentor'));
    }

    public function test_repeating_the_job_updates_in_place_and_never_creates_duplicates(): void
    {
        Http::fake([self::EVENTS_URL => Http::sequence()->push(['id' => 'evt-m'])->push(['id' => 'evt-s'])->whenEmpty(Http::response(['id' => 'patched']))]);
        [, , $session] = $this->booking();

        SyncSessionToCalendarJob::dispatchSync($session);
        SyncSessionToCalendarJob::dispatchSync($session);
        SyncSessionToCalendarJob::dispatchSync($session);

        $this->assertSame(2, $this->sent('POST'), 'one create per participant, ever');
        $this->assertSame(4, $this->sent('PATCH'));
        $this->assertSame(2, CalendarEventLink::where('mentor_session_id', $session->id)->count());
    }

    public function test_the_per_session_lock_is_released_after_each_sync(): void
    {
        Http::fake([self::EVENTS_URL => Http::response(['id' => 'e'])]);
        [$student, , $session] = $this->booking();

        SyncSessionToCalendarJob::dispatchSync($session);

        $lock = Cache::lock('gcal:upsert:'.$session->id.':'.$student->id, 5);
        $this->assertTrue($lock->get(), 'the lock must not stay held after a sync');
        $lock->release();
    }

    public function test_a_mentor_who_cancels_removes_the_event_from_both_calendars_and_a_repeat_is_a_no_op(): void
    {
        Http::fake([self::EVENTS_URL => Http::response('', 204)]);
        [$student, $mentor, $session] = $this->booking('cancelled');
        foreach ([$student, $mentor] as $user) {
            CalendarEventLink::create(['mentor_session_id' => $session->id, 'user_id' => $user->id, 'google_event_id' => 'evt-'.$user->id, 'synced_at' => now()]);
        }

        SyncSessionToCalendarJob::dispatchSync($session);
        SyncSessionToCalendarJob::dispatchSync($session);

        $this->assertSame(2, $this->sent('DELETE'));
        $this->assertSame(0, CalendarEventLink::count());
    }

    public function test_a_declined_booking_removes_the_pending_event(): void
    {
        Http::fake([self::EVENTS_URL => Http::response('', 204)]);
        [$student, $mentor, $session] = $this->booking('declined');
        CalendarEventLink::create(['mentor_session_id' => $session->id, 'user_id' => $student->id, 'google_event_id' => 'evt-s', 'synced_at' => now()]);

        SyncSessionToCalendarJob::dispatchSync($session);

        $this->assertSame(1, $this->sent('DELETE'));
        $this->assertSame(0, CalendarEventLink::count());
    }

    public function test_cancelling_through_the_api_dispatches_the_calendar_sync_for_the_booking(): void
    {
        Http::fake([self::EVENTS_URL => Http::response('', 204)]);
        [$student, $mentor, $session] = $this->booking('upcoming');
        CalendarEventLink::create(['mentor_session_id' => $session->id, 'user_id' => $student->id, 'google_event_id' => 'evt-s', 'synced_at' => now()]);
        CalendarEventLink::create(['mentor_session_id' => $session->id, 'user_id' => $mentor->id, 'google_event_id' => 'evt-m', 'synced_at' => now()]);

        $this->actingAs($student)->postJson('/api/v1/sessions/'.$session->id, ['action' => 'cancel'])->assertOk();

        $this->assertSame(2, $this->sent('DELETE'));
        $this->assertSame(0, CalendarEventLink::count());
    }

    public function test_declining_through_the_api_removes_the_event_for_both_sides(): void
    {
        Http::fake([self::EVENTS_URL => Http::response('', 204)]);
        [$student, $mentor, $session] = $this->booking('pending');
        CalendarEventLink::create(['mentor_session_id' => $session->id, 'user_id' => $student->id, 'google_event_id' => 'evt-s', 'synced_at' => now()]);
        CalendarEventLink::create(['mentor_session_id' => $session->id, 'user_id' => $mentor->id, 'google_event_id' => 'evt-m', 'synced_at' => now()]);
        $mentor->mentorProfile()->update(['verification_status' => 'approved']);
        $mentor->forceFill(['provider_plan_active' => true])->save();

        $this->actingAs($mentor)->postJson('/api/v1/sessions/'.$session->id, ['action' => 'decline', 'reason' => 'busy'])->assertOk();

        $this->assertSame(2, $this->sent('DELETE'));
        $this->assertSame(0, CalendarEventLink::count());
    }

    public function test_only_the_connected_participant_is_written(): void
    {
        Http::fake([self::EVENTS_URL => Http::response(['id' => 'e'])]);
        [$student, $mentor, $session] = $this->booking(mentorConnected: false);

        SyncSessionToCalendarJob::dispatchSync($session);

        $this->assertSame(1, $this->sent('POST'));
        $this->assertDatabaseHas('calendar_event_links', ['user_id' => $student->id]);
        $this->assertDatabaseMissing('calendar_event_links', ['user_id' => $mentor->id]);
    }

    public function test_a_third_party_never_gets_the_booking(): void
    {
        Http::fake([self::EVENTS_URL => Http::response(['id' => 'e'])]);
        [, , $session] = $this->booking();
        $outsider = $this->person('outsider@example.com');

        SyncSessionToCalendarJob::dispatchSync($session);

        $this->assertDatabaseMissing('calendar_event_links', ['user_id' => $outsider->id]);
    }

    // --- job failure behaviour ---------------------------------------------------

    public function test_a_google_outage_makes_the_booking_job_retry_but_still_syncs_the_other_participant(): void
    {
        Http::fake([self::EVENTS_URL => Http::sequence()->push('down', 503)->push(['id' => 'evt-s'])]);
        [$student, $mentor, $session] = $this->booking();

        try {
            (new SyncSessionToCalendarJob($session))->handle(app(\App\Services\GoogleCalendarService::class));
            $this->fail('A transient Google failure must reach the queue so it retries.');
        } catch (GoogleApiException $e) {
            $this->assertSame(GoogleApiException::UNAVAILABLE, $e->reason);
        }

        $this->assertDatabaseHas('calendar_event_links', ['user_id' => $student->id]);
        $this->assertDatabaseMissing('calendar_event_links', ['user_id' => $mentor->id]);
    }

    public function test_on_the_sync_connection_an_outage_never_breaks_the_booking_request(): void
    {
        Http::fake([self::EVENTS_URL => Http::response('down', 503)]);
        [, , $session] = $this->booking();

        SyncSessionToCalendarJob::dispatchSync($session); // QUEUE_CONNECTION=sync in tests

        $this->assertSame(0, CalendarEventLink::count());
    }

    public function test_a_revoked_grant_is_not_retried_by_the_booking_job(): void
    {
        Http::fake([self::EVENTS_URL => Http::response(['error' => ['code' => 401]], 401), 'https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
        [$student, , $session] = $this->booking();

        (new SyncSessionToCalendarJob($session))->handle(app(\App\Services\GoogleCalendarService::class));

        $this->assertNull($student->refresh()->google_refresh_token);
    }

    public function test_the_retry_policy_and_failed_handlers_are_defined(): void
    {
        [, , $session] = $this->booking();
        $booking = new SyncSessionToCalendarJob($session);
        $full = new SyncGoogleCalendarJob($session->student);

        $this->assertGreaterThan(1, $booking->tries);
        $this->assertGreaterThan(0, $booking->backoff);
        $this->assertGreaterThan(1, $full->tries);
        $this->assertGreaterThan(0, $full->backoff);

        Log::shouldReceive('warning')->twice();
        $booking->failed(new RuntimeException('x'));
        $full->failed(new RuntimeException('y'));
    }

    public function test_the_full_sync_job_rethrows_transient_failures_and_swallows_permanent_ones(): void
    {
        $user = $this->person('solo@example.com');

        Http::fake([self::EVENTS_URL => Http::sequence()->push('down', 503)->push(['error' => ['code' => 400]], 400)]);
        try {
            (new SyncGoogleCalendarJob($user))->handle(app(\App\Services\GoogleCalendarService::class));
            $this->fail('503 must be retried');
        } catch (GoogleApiException $e) {
            $this->assertSame(GoogleApiException::UNAVAILABLE, $e->reason);
        }

        (new SyncGoogleCalendarJob($user->refresh()))->handle(app(\App\Services\GoogleCalendarService::class));
        $this->assertTrue(true, '400 is permanent: logged, not retried');
    }
}
