<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\CalendarEvent;
use App\Models\User;
use App\Services\GoogleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/** Mocked-provider contract tests for the Google connection (no real Google call). */
class CalendarGoogleB4Test extends TestCase
{
    use RefreshDatabase;

    private const EVENTS_URL = 'https://www.googleapis.com/calendar/v3/calendars/primary/events*';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        config()->set('app.frontend_url', 'https://app.test');
    }

    private function user(string $email = 'student@talimi.test', bool $connected = false, ?string $googleEmail = null): User
    {
        $user = User::create(['name' => 'Student', 'email' => $email, 'password' => 'password']);

        if ($connected) {
            $user->forceFill([
                'google_id' => 'g-'.$user->id,
                'google_email' => $googleEmail,
                'google_refresh_token' => Crypt::encryptString('refresh-token'),
                'google_access_token' => Crypt::encryptString('access-token'),
                'google_token_expires_at' => now()->addHour(),
                'google_scopes' => GoogleService::CALENDAR_SCOPES,
            ])->save();
        }

        return $user->refresh();
    }

    private function fakeSocialite(string $email, string $id = 'g-abc', ?array $scopes = null): void
    {
        $googleUser = Mockery::mock(SocialiteUser::class);
        $googleUser->shouldReceive('getId')->andReturn($id);
        $googleUser->shouldReceive('getEmail')->andReturn($email);
        $googleUser->shouldReceive('getName')->andReturn('Name');
        $googleUser->shouldReceive('getAvatar')->andReturn(null);
        $googleUser->token = 'access-token';
        $googleUser->refreshToken = 'refresh-token';
        $googleUser->expiresIn = 3600;
        $googleUser->approvedScopes = $scopes ?? array_merge(['openid'], GoogleService::CALENDAR_SCOPES);

        $driver = Mockery::mock();
        $driver->shouldReceive('stateless')->andReturnSelf();
        $driver->shouldReceive('user')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);
    }

    private function confirmLinkCodeFromRedirect(string $location): string
    {
        $this->assertStringStartsWith('https://app.test/auth/google/complete?code=', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return (string) ($query['code'] ?? '');
    }

    // --- status / email ------------------------------------------------------

    public function test_status_shows_the_google_account_email_not_the_talimi_login(): void
    {
        $user = $this->user('login@talimi.test', true, 'person@gmail.example');

        $this->actingAs($user)->getJson('/api/v1/calendar/status')
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('email', 'person@gmail.example');

        $this->actingAs($user)->getJson('/api/v1/drive/status')->assertJsonPath('connected', false)->assertJsonPath('email', null);
    }

    public function test_status_never_falls_back_to_the_talimi_email_and_is_null_when_disconnected(): void
    {
        $connectedWithoutStoredEmail = $this->user('legacy@talimi.test', true, null);
        $this->actingAs($connectedWithoutStoredEmail)->getJson('/api/v1/calendar/status')
            ->assertOk()->assertJsonPath('connected', true)->assertJsonPath('email', null);

        $disconnected = $this->user('plain@talimi.test');
        $this->actingAs($disconnected)->getJson('/api/v1/calendar/status')
            ->assertOk()->assertJsonPath('connected', false)->assertJsonPath('email', null);
    }

    public function test_status_requires_authentication_and_is_per_user(): void
    {
        $this->getJson('/api/v1/calendar/status')->assertUnauthorized();

        $a = $this->user('a@talimi.test', true, 'a@gmail.example');
        $b = $this->user('b@talimi.test');
        $this->actingAs($b)->getJson('/api/v1/calendar/status')->assertJsonPath('connected', false);
        $this->actingAs($a)->getJson('/api/v1/calendar/status')->assertJsonPath('email', 'a@gmail.example');
    }

    // --- connect / callback --------------------------------------------------

    public function test_the_calendar_callback_stores_the_google_email_and_encrypts_tokens_at_rest(): void
    {
        Http::fake([self::EVENTS_URL => Http::response(['items' => []]), '*' => Http::response([], 200)]);
        $user = $this->user('login@talimi.test');
        Cache::put('google:state:s1', ['intent' => 'calendar', 'user_id' => $user->id, 'mobile' => false], now()->addMinutes(10));
        $this->fakeSocialite('Person@Gmail.Example');

        $redirect = $this->get('/api/v1/auth/google/callback?state=s1')->assertRedirect();
        $code = $this->confirmLinkCodeFromRedirect((string) $redirect->headers->get('Location'));

        // Tokens stay parked until the signed-in initiator confirms the link.
        $this->assertNull($user->refresh()->google_refresh_token);
        $this->actingAs($user)->postJson('/api/v1/auth/google/confirm-link', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('connected', 'calendar');

        $user->refresh();
        $this->assertSame('person@gmail.example', $user->google_email);

        $raw = DB::table('users')->where('id', $user->id)->first();
        $this->assertStringNotContainsString('access-token', (string) $raw->google_access_token);
        $this->assertStringNotContainsString('refresh-token', (string) $raw->google_refresh_token);
        $this->assertSame('access-token', Crypt::decryptString($raw->google_access_token));
    }

    public function test_denied_consent_stores_nothing_and_reports_a_friendly_error(): void
    {
        $user = $this->user();
        Cache::put('google:state:s2', ['intent' => 'calendar', 'user_id' => $user->id, 'mobile' => false], now()->addMinutes(10));

        $response = $this->get('/api/v1/auth/google/callback?state=s2&error=access_denied');

        $response->assertRedirect();
        $this->assertStringStartsWith('https://app.test/auth/callback?error=', $response->headers->get('Location'));
        $this->assertStringContainsString('not+granted', $response->headers->get('Location'));
        $this->assertNull($user->refresh()->google_refresh_token);
        $this->assertFalse(Cache::has('google:state:s2'), 'the one-time state is consumed');
    }

    public function test_a_withheld_calendar_permission_is_not_reported_as_connected(): void
    {
        $user = $this->user();
        Cache::put('google:state:s3', ['intent' => 'calendar', 'user_id' => $user->id, 'mobile' => false], now()->addMinutes(10));
        // Google granted only the basic identity scopes: the calendar box was unticked.
        $this->fakeSocialite('person@gmail.example', scopes: ['openid', 'email', 'profile']);

        $response = $this->get('/api/v1/auth/google/callback?state=s3')->assertRedirect();
        $code = $this->confirmLinkCodeFromRedirect((string) $response->headers->get('Location'));

        $this->actingAs($user)->postJson('/api/v1/auth/google/confirm-link', ['code' => $code])
            ->assertStatus(400)
            ->assertJsonPath('code', 'PERMISSION_DENIED');
        $this->actingAs($user)->getJson('/api/v1/calendar/status')->assertJsonPath('connected', false);
    }

    public function test_an_unknown_or_replayed_state_is_rejected(): void
    {
        $this->get('/api/v1/auth/google/callback?state=never-issued&code=x')
            ->assertRedirect('https://app.test/auth/callback?error='.urlencode('Expired or invalid OAuth state. Please try again.'));

        $user = $this->user();
        Cache::put('google:state:once', ['intent' => 'calendar', 'user_id' => $user->id, 'mobile' => false], now()->addMinutes(10));
        $this->get('/api/v1/auth/google/callback?state=once&error=access_denied');
        $this->get('/api/v1/auth/google/callback?state=once&error=access_denied')
            ->assertRedirect('https://app.test/auth/callback?error='.urlencode('Expired or invalid OAuth state. Please try again.'));
    }

    public function test_the_calendar_url_needs_login_and_requests_only_the_calendar_scope(): void
    {
        config()->set('services.google.client_id', 'cid');
        config()->set('services.google.client_secret', 'sec');
        $this->postJson('/api/v1/auth/google/calendar-url')->assertUnauthorized();

        $url = $this->actingAs($this->user())->postJson('/api/v1/auth/google/calendar-url')->assertOk()->json('authorization_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertStringContainsString('calendar.events', $query['scope']);
        $this->assertStringNotContainsString('drive', $query['scope']);
        $this->assertSame('offline', $query['access_type']);
        $this->assertNotEmpty($query['state']);
    }

    // --- configurable endpoints ---------------------------------------------

    public function test_the_default_endpoints_are_googles_real_urls(): void
    {
        $this->assertSame('https://www.googleapis.com', config('services.google.api_base'));
        $this->assertSame(self::TOKEN_URL, config('services.google.oauth_token_url'));
        $this->assertSame(self::REVOKE_URL, config('services.google.oauth_revoke_url'));
        $this->assertSame('https://accounts.google.com/o/oauth2/v2/auth', config('services.google.oauth_auth_url'));
    }

    public function test_configured_endpoints_redirect_every_google_call_to_the_stub(): void
    {
        config()->set('services.google.api_base', 'http://127.0.0.1:8496');
        config()->set('services.google.oauth_token_url', 'http://127.0.0.1:8496/token');
        config()->set('services.google.oauth_revoke_url', 'http://127.0.0.1:8496/revoke');
        config()->set('services.google.oauth_auth_url', 'http://127.0.0.1:8496/o/oauth2/v2/auth');
        Http::fake([
            'http://127.0.0.1:8496/token' => Http::response(['access_token' => 'fresh', 'expires_in' => 3600]),
            'http://127.0.0.1:8496/calendar/v3/*' => Http::response(['items' => []]),
            'http://127.0.0.1:8496/revoke' => Http::response([]),
        ]);

        $user = $this->user('x@talimi.test', true);
        $user->forceFill(['google_token_expires_at' => now()->subMinute()])->save();

        $this->actingAs($user)->postJson('/api/v1/calendar/sync')->assertOk();
        Http::assertSent(fn ($r) => $r->url() === 'http://127.0.0.1:8496/token');
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'http://127.0.0.1:8496/calendar/v3/calendars/primary/events'));

        config()->set('services.google.client_id', 'cid');
        config()->set('services.google.client_secret', 'sec');
        $url = $this->actingAs($user)->postJson('/api/v1/auth/google/calendar-url')->json('authorization_url');
        $this->assertStringStartsWith('http://127.0.0.1:8496/o/oauth2/v2/auth?', $url);

        $this->actingAs($user)->deleteJson('/api/v1/calendar/disconnect')->assertOk();
        Http::assertSent(fn ($r) => $r->url() === 'http://127.0.0.1:8496/revoke');
    }

    // --- refresh / retry / revoke -------------------------------------------

    public function test_an_expired_access_token_is_refreshed_and_the_call_succeeds(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'new-access', 'expires_in' => 3600]),
            self::EVENTS_URL => Http::response(['items' => []]),
        ]);
        $user = $this->user('r@talimi.test', true);
        $user->forceFill(['google_token_expires_at' => now()->subMinute()])->save();

        $this->actingAs($user)->postJson('/api/v1/calendar/sync')->assertOk();

        $this->assertSame('new-access', Crypt::decryptString($user->refresh()->google_access_token));
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer new-access'));
    }

    public function test_a_401_with_a_live_looking_token_refreshes_once_then_retries_successfully(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'rotated', 'expires_in' => 3600]),
            self::EVENTS_URL => Http::sequence()
                ->push(['error' => ['errors' => [['reason' => 'authError']]]], 401)
                ->push(['items' => []], 200),
        ]);
        $user = $this->user('retry@talimi.test', true);

        $this->actingAs($user)->postJson('/api/v1/calendar/sync')->assertOk();

        $this->assertNotNull($user->refresh()->google_refresh_token, 'a recoverable 401 must not disconnect');
        Http::assertSentCount(3); // events 401, token refresh, events 200
    }

    public function test_a_revoked_refresh_token_disconnects_notifies_once_and_does_not_loop(): void
    {
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'invalid_grant'], 400)]);
        $user = $this->user('gone@talimi.test', true, 'gone@gmail.example');
        $user->forceFill(['google_token_expires_at' => now()->subMinute()])->save();

        $this->actingAs($user)->postJson('/api/v1/calendar/sync')
            ->assertStatus(409)->assertJsonPath('code', 'GOOGLE_CALENDAR_REAUTH_REQUIRED');

        $user->refresh();
        $this->assertNull($user->google_refresh_token);
        $this->assertNull($user->google_email);
        $this->assertSame(1, AppNotification::where('user_id', $user->id)->where('type', 'google_disconnected')->count());
        Http::assertSentCount(1);

        // A second sync is a plain "not connected": no further Google call, no second notification.
        $this->actingAs($user)->postJson('/api/v1/calendar/sync')->assertStatus(409);
        Http::assertSentCount(1);
        $this->assertSame(1, AppNotification::where('user_id', $user->id)->where('type', 'google_disconnected')->count());
    }

    public function test_disconnect_revokes_at_google_clears_tokens_and_email(): void
    {
        Http::fake([self::REVOKE_URL => Http::response([], 200)]);
        $user = $this->user('d@talimi.test', true, 'd@gmail.example');

        $this->actingAs($user)->deleteJson('/api/v1/calendar/disconnect')->assertOk();

        Http::assertSent(fn ($r) => $r->url() === self::REVOKE_URL && $r['token'] === 'refresh-token');
        $user->refresh();
        $this->assertNull($user->google_refresh_token);
        $this->assertNull($user->google_access_token);
        $this->assertNull($user->google_email);
        $this->actingAs($user)->getJson('/api/v1/calendar/status')->assertJsonPath('connected', false);
    }

    public function test_a_failing_revoke_endpoint_still_leaves_a_clearly_disconnected_state(): void
    {
        Http::fake([self::REVOKE_URL => Http::response('boom', 500)]);
        $user = $this->user('d2@talimi.test', true, 'd2@gmail.example');

        $this->actingAs($user)->deleteJson('/api/v1/calendar/disconnect')->assertOk();

        $this->assertNull($user->refresh()->google_refresh_token);
        $this->actingAs($user)->getJson('/api/v1/calendar/status')->assertJsonPath('connected', false);
    }

    public function test_disconnect_is_per_user_and_needs_authentication(): void
    {
        $this->deleteJson('/api/v1/calendar/disconnect')->assertUnauthorized();

        Http::fake([self::REVOKE_URL => Http::response([], 200)]);
        $a = $this->user('a@talimi.test', true, 'a@g.example');
        $b = $this->user('b@talimi.test', true, 'b@g.example');

        $this->actingAs($a)->deleteJson('/api/v1/calendar/disconnect')->assertOk();

        $this->assertNotNull($b->refresh()->google_refresh_token);
        $this->assertSame('b@g.example', $b->google_email);
    }

    // --- local events: validation + isolation -------------------------------

    public function test_local_event_crud_is_validated_and_owner_only(): void
    {
        $owner = $this->user('o@talimi.test');
        $other = $this->user('x@talimi.test');

        $this->postJson('/api/v1/calendar/events', [])->assertUnauthorized();
        $this->actingAs($owner)->postJson('/api/v1/calendar/events', [])->assertStatus(422)->assertJsonValidationErrors(['title', 'starts_at', 'ends_at']);
        $this->actingAs($owner)->postJson('/api/v1/calendar/events', [
            'title' => 'Bad', 'starts_at' => '2026-05-01T10:00:00Z', 'ends_at' => '2026-05-01T09:00:00Z',
        ])->assertStatus(422)->assertJsonValidationErrors(['ends_at']);

        $id = $this->actingAs($owner)->postJson('/api/v1/calendar/events', [
            'title' => 'Study', 'starts_at' => '2026-05-01T09:00:00Z', 'ends_at' => '2026-05-01T10:00:00Z',
        ])->assertCreated()->json('event.id');

        $this->actingAs($other)->putJson("/api/v1/calendar/events/{$id}", [
            'title' => 'Hijack', 'starts_at' => '2026-05-01T09:00:00Z', 'ends_at' => '2026-05-01T10:00:00Z',
        ])->assertNotFound();
        $this->actingAs($other)->deleteJson("/api/v1/calendar/events/{$id}")->assertNotFound();
        $this->assertSame('Study', CalendarEvent::find($id)->title);

        $this->actingAs($other)->getJson('/api/v1/calendar/items?start=2026-05-01&end=2026-05-02')->assertJsonCount(0, 'data');
        $this->actingAs($owner)->getJson('/api/v1/calendar/items?start=2026-05-01&end=2026-05-02')->assertJsonCount(1, 'data');

        $this->actingAs($owner)->deleteJson("/api/v1/calendar/events/{$id}")->assertOk();
        $this->assertNull(CalendarEvent::find($id));
    }

    public function test_a_multi_day_event_is_returned_for_every_window_it_overlaps(): void
    {
        $user = $this->user();
        $this->actingAs($user)->postJson('/api/v1/calendar/events', [
            'title' => 'Exam week', 'is_all_day' => true,
            'starts_at' => '2026-06-06T21:00:00Z', 'ends_at' => '2026-06-10T20:59:59Z',
        ])->assertCreated();

        foreach (['2026-06-07', '2026-06-09', '2026-06-10'] as $day) {
            $this->actingAs($user)->getJson("/api/v1/calendar/items?start={$day}&end={$day}")->assertJsonCount(1, 'data');
        }
        $this->actingAs($user)->getJson('/api/v1/calendar/items?start=2026-06-11&end=2026-06-11')->assertJsonCount(0, 'data');
    }
}
