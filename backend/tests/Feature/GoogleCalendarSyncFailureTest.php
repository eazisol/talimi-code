<?php

namespace Tests\Feature;

use App\Jobs\SyncGoogleCalendarJob;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use App\Services\GoogleService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * POST /calendar/sync used to answer 502 for every Google problem, which is
 * indistinguishable from the gateway itself failing. Each failure now carries an
 * honest status, and the work is time-boxed so the request cannot hang long
 * enough for the web server to return a real 502.
 */
class GoogleCalendarSyncFailureTest extends TestCase
{
    use RefreshDatabase;

    private const EVENTS_URL = 'https://www.googleapis.com/calendar/v3/calendars/primary/events*';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private function connectedUser(string $email = 'student@example.com', bool $freshToken = true): User
    {
        $user = User::create([
            'name' => 'Connected Student',
            'email' => $email,
            'password' => 'password',
            'role' => 'student',
        ]);

        $user->forceFill([
            'google_id' => 'g-'.$user->id,
            'google_refresh_token' => Crypt::encryptString('refresh-token'),
            'google_access_token' => Crypt::encryptString('access-token'),
            'google_token_expires_at' => $freshToken ? now()->addHour() : now()->subMinute(),
            'google_scopes' => GoogleService::CALENDAR_SCOPES,
        ])->save();

        return $user->refresh();
    }

    public function test_a_google_outage_reports_service_unavailable_not_bad_gateway(): void
    {
        $user = $this->connectedUser();
        Http::fake([self::EVENTS_URL => Http::response('upstream boom', 503)]);

        $this->actingAs($user)
            ->postJson('/api/v1/calendar/sync')
            ->assertStatus(503)
            ->assertJsonPath('code', 'GOOGLE_CALENDAR_UNAVAILABLE');
    }

    public function test_a_network_failure_reports_service_unavailable(): void
    {
        $user = $this->connectedUser();
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));

        $this->actingAs($user)
            ->postJson('/api/v1/calendar/sync')
            ->assertStatus(503)
            ->assertJsonPath('code', 'GOOGLE_CALENDAR_UNAVAILABLE');
    }

    public function test_a_revoked_grant_asks_the_user_to_reconnect_and_clears_the_credentials(): void
    {
        // An expired access token forces a refresh, which Google rejects because
        // the user removed Talimi from their account.
        $user = $this->connectedUser(freshToken: false);
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->actingAs($user)
            ->postJson('/api/v1/calendar/sync')
            ->assertStatus(409)
            ->assertJsonPath('code', 'GOOGLE_CALENDAR_REAUTH_REQUIRED');

        $user->refresh();
        $this->assertNull($user->google_refresh_token);
        $this->assertSame([], $user->google_scopes);

        // The card must now offer "Connect" rather than claiming it is synced.
        $this->actingAs($user)
            ->getJson('/api/v1/calendar/status')
            ->assertOk()
            ->assertJsonPath('connected', false);
    }

    public function test_an_unauthorized_calendar_response_also_asks_for_a_reconnect(): void
    {
        $user = $this->connectedUser();
        // A 401 first triggers one refresh + retry; the retry is rejected too.
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'new-token', 'expires_in' => 3600]),
            self::EVENTS_URL => Http::response(['error' => ['errors' => [['reason' => 'authError']]]], 401),
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/calendar/sync')
            ->assertStatus(409)
            ->assertJsonPath('code', 'GOOGLE_CALENDAR_REAUTH_REQUIRED');

        $this->assertNull($user->refresh()->google_refresh_token);
    }

    public function test_google_throttling_is_reported_as_too_many_requests_with_retry_after(): void
    {
        $user = $this->connectedUser();
        Http::fake([
            self::EVENTS_URL => Http::response(
                ['error' => ['errors' => [['reason' => 'rateLimitExceeded']]]],
                403,
                ['Retry-After' => '30'],
            ),
        ]);

        $this->actingAs($user)
            ->postJson('/api/v1/calendar/sync')
            ->assertStatus(429)
            ->assertJsonPath('code', 'GOOGLE_CALENDAR_RATE_LIMITED')
            ->assertHeader('Retry-After', '30');
    }

    public function test_a_healthy_sync_still_succeeds_and_stamps_the_time(): void
    {
        $user = $this->connectedUser();
        Http::fake([self::EVENTS_URL => Http::response(['items' => []], 200)]);

        $this->actingAs($user)
            ->postJson('/api/v1/calendar/sync')
            ->assertOk()
            ->assertJsonPath('result.queued', false);

        $this->assertNotNull($user->refresh()->google_calendar_synced_at);
    }

    public function test_work_that_exceeds_the_budget_is_finished_on_the_queue(): void
    {
        Queue::fake();
        // No time at all for inline work, so everything goes to the queue.
        config()->set('services.google.calendar_sync_budget', 0);

        $user = $this->connectedUser();
        $mentor = User::create(['name' => 'Mentor', 'email' => 'mentor@example.com', 'password' => 'password', 'role' => 'mentor']);
        $profile = MentorProfile::create([
            'user_id' => $mentor->id,
            'slug' => 'mentor-'.$mentor->id,
            'timezone' => 'UTC',
        ]);
        MentorSession::create([
            'mentor_profile_id' => $profile->id,
            'mentor_id' => $mentor->id,
            'student_id' => $user->id,
            'type' => 'zoom',
            'status' => 'upcoming',
            'scheduled_at' => CarbonImmutable::now()->addDays(3),
            'duration_minutes' => 30,
            'timezone' => 'UTC',
        ]);

        Http::fake([self::EVENTS_URL => Http::response(['items' => []], 200)]);

        $this->actingAs($user)
            ->postJson('/api/v1/calendar/sync')
            ->assertOk()
            ->assertJsonPath('result.queued', true);

        Queue::assertPushed(SyncGoogleCalendarJob::class);

        // An unfinished sync must not claim to be up to date.
        $this->assertNull($user->refresh()->google_calendar_synced_at);
    }
}
