<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\User;
use App\Services\GoogleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/** Mocked-provider contract tests for Google Drive (no real Google call). */
class B5GoogleDriveTest extends TestCase
{
    use RefreshDatabase;

    private const FILES_URL = 'https://www.googleapis.com/drive/v3/files*';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        config()->set('app.frontend_url', 'https://app.test');
    }

    private function user(string $email, bool $drive = true, string $accessToken = 'access-token', array $scopes = GoogleService::DRIVE_SCOPES): User
    {
        $user = User::create(['name' => 'U '.$email, 'email' => $email, 'password' => 'password']);

        if ($drive) {
            $user->forceFill([
                'google_id' => 'g-'.$user->id,
                'google_email' => 'g.'.$email,
                'google_refresh_token' => Crypt::encryptString('refresh-'.$user->id),
                'google_access_token' => Crypt::encryptString($accessToken),
                'google_token_expires_at' => now()->addHour(),
                'google_scopes' => $scopes,
            ])->save();
        }

        return $user->refresh();
    }

    private function file(string $id, string $name = 'Notes.pdf', string $mime = 'application/pdf'): array
    {
        return ['id' => $id, 'name' => $name, 'mimeType' => $mime, 'size' => '2048', 'modifiedTime' => '2026-11-01T10:00:00Z',
            'webViewLink' => 'https://drive.google.com/file/d/'.$id, 'owners' => [['displayName' => 'Owner', 'me' => true]]];
    }

    public function test_it_requires_login_for_every_drive_route(): void
    {
        $this->getJson('/api/v1/drive/status')->assertUnauthorized();
        $this->getJson('/api/v1/drive/files')->assertUnauthorized();
        $this->deleteJson('/api/v1/drive/disconnect')->assertUnauthorized();
        $this->postJson('/api/v1/auth/google/drive-url')->assertUnauthorized();
    }

    public function test_status_shows_the_google_account_email_not_the_talimi_login(): void
    {
        $user = $this->user('login@talimi.test');

        $this->actingAs($user)->getJson('/api/v1/drive/status')
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('email', 'g.login@talimi.test');

        $off = $this->user('off@talimi.test', drive: false);
        $this->actingAs($off)->getJson('/api/v1/drive/status')
            ->assertJsonPath('connected', false)
            ->assertJsonPath('email', null);
    }

    public function test_a_calendar_only_grant_is_not_drive_access(): void
    {
        Http::fake();
        $user = $this->user('cal@talimi.test', scopes: GoogleService::CALENDAR_SCOPES);

        $this->actingAs($user)->getJson('/api/v1/drive/status')->assertJsonPath('connected', false);
        $this->actingAs($user)->getJson('/api/v1/drive/files')
            ->assertStatus(409)
            ->assertJsonPath('code', 'GOOGLE_DRIVE_NOT_CONNECTED');
        Http::assertNothingSent();
    }

    public function test_it_lists_files_with_paging_and_forwards_the_page_token(): void
    {
        Http::fake([
            self::FILES_URL => Http::sequence()
                ->push(['files' => [$this->file('f1'), $this->file('d1', 'Folder', 'application/vnd.google-apps.folder')], 'nextPageToken' => 'tok-2'])
                ->push(['files' => [$this->file('f3', 'Slides', 'application/vnd.google-apps.presentation')]]),
        ]);
        $user = $this->user('a@talimi.test');

        $this->actingAs($user)->getJson('/api/v1/drive/files')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'f1')
            ->assertJsonPath('data.0.kind', 'pdf')
            ->assertJsonPath('data.1.kind', 'folder')
            ->assertJsonPath('next_page_token', 'tok-2');

        $this->actingAs($user)->getJson('/api/v1/drive/files?paged=1&page_token=tok-2')
            ->assertOk()
            ->assertJsonPath('data.files.0.kind', 'slide')
            ->assertJsonPath('data.next_page_token', null);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'pageToken=tok-2') && $r->hasHeader('Authorization', 'Bearer access-token'));
    }

    public function test_search_and_folder_values_cannot_break_out_of_the_drive_query(): void
    {
        Http::fake([self::FILES_URL => Http::response(['files' => []])]);
        $user = $this->user('a@talimi.test');
        $bs = chr(92);

        // A trailing backslash + quote used to close the literal and append clauses.
        $this->actingAs($user)->getJson('/api/v1/drive/files?'.http_build_query([
            'search' => "x{$bs}' or name contains '",
            'folder_id' => "f{$bs}' in parents or 'root",
        ]))->assertOk();

        Http::assertSent(function (Request $r) use ($bs) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return str_contains($q['q'], "name contains 'x{$bs}{$bs}{$bs}' or name contains {$bs}''")
                && str_contains($q['q'], "'f{$bs}{$bs}{$bs}' in parents or {$bs}'root' in parents");
        });
    }

    public function test_escape_helper_doubles_backslashes_before_quotes(): void
    {
        $bs = chr(92);
        $this->assertSame("a{$bs}{$bs}{$bs}'b", GoogleService::escapeDriveQuery("a{$bs}'b"));
        $this->assertSame('plain', GoogleService::escapeDriveQuery('plain'));
    }

    public function test_a_401_refreshes_once_and_retries(): void
    {
        Http::fake([
            self::FILES_URL => Http::sequence()
                ->push(['error' => ['code' => 401]], 401)
                ->push(['files' => [$this->file('f1')]]),
            self::TOKEN_URL => Http::response(['access_token' => 'fresh-token', 'expires_in' => 3600]),
        ]);
        $user = $this->user('a@talimi.test');

        $this->actingAs($user)->getJson('/api/v1/drive/files')->assertOk()->assertJsonPath('data.0.id', 'f1');

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/drive/v3/files') && $r->hasHeader('Authorization', 'Bearer fresh-token'));
    }

    public function test_a_second_401_means_the_grant_is_gone_it_disconnects_and_notifies_once(): void
    {
        Http::fake([
            self::FILES_URL => Http::response(['error' => ['code' => 401]], 401),
            self::TOKEN_URL => Http::response(['access_token' => 'fresh-token', 'expires_in' => 3600]),
        ]);
        $user = $this->user('a@talimi.test');

        $this->actingAs($user)->getJson('/api/v1/drive/files')
            ->assertStatus(409)
            ->assertJsonPath('code', 'GOOGLE_DRIVE_REAUTH_REQUIRED');

        $user->refresh();
        $this->assertNull($user->google_refresh_token);
        $this->assertNull($user->google_email);
        $this->assertSame(1, AppNotification::where('user_id', $user->id)->where('type', 'google_disconnected')->count());
        $this->actingAs($user)->getJson('/api/v1/drive/status')->assertJsonPath('connected', false);
    }

    public function test_a_revoked_refresh_token_disconnects_and_notifies(): void
    {
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'invalid_grant'], 400)]);
        $user = $this->user('a@talimi.test');
        $user->forceFill(['google_token_expires_at' => now()->subMinute()])->save();

        $this->actingAs($user)->getJson('/api/v1/drive/files')
            ->assertStatus(409)
            ->assertJsonPath('code', 'GOOGLE_DRIVE_REAUTH_REQUIRED');

        $this->assertNull($user->refresh()->google_refresh_token);
        $this->assertSame(1, AppNotification::where('user_id', $user->id)->where('type', 'google_disconnected')->count());
    }

    public function test_a_missing_drive_permission_at_google_drops_only_the_drive_scope(): void
    {
        Http::fake([self::FILES_URL => Http::response(['error' => ['errors' => [['reason' => 'insufficientPermissions']]]], 403)]);
        $user = $this->user('a@talimi.test', scopes: array_merge(GoogleService::DRIVE_SCOPES, GoogleService::CALENDAR_SCOPES));

        $this->actingAs($user)->getJson('/api/v1/drive/files')->assertStatus(409);

        $user->refresh();
        $this->assertSame(GoogleService::CALENDAR_SCOPES, $user->google_scopes);
        $this->assertNotNull($user->google_refresh_token, 'calendar keeps working');
    }

    public function test_throttling_and_outages_are_mapped_without_a_502_and_keep_the_connection(): void
    {
        Http::fake([self::FILES_URL => Http::sequence()
            ->push(['error' => ['code' => 429]], 429, ['Retry-After' => '7'])
            ->push('boom', 503),
        ]);
        $user = $this->user('a@talimi.test');

        $this->actingAs($user)->getJson('/api/v1/drive/files')
            ->assertStatus(429)
            ->assertHeader('Retry-After', '7')
            ->assertJsonPath('code', 'GOOGLE_DRIVE_RATE_LIMITED');
        $this->actingAs($user)->getJson('/api/v1/drive/files')
            ->assertStatus(503)
            ->assertJsonPath('code', 'GOOGLE_DRIVE_UNAVAILABLE');

        $this->assertNotNull($user->refresh()->google_refresh_token);
    }

    public function test_a_network_failure_is_a_503_not_a_server_error(): void
    {
        Http::fake([self::FILES_URL => fn () => throw new ConnectionException('timeout')]);
        $user = $this->user('a@talimi.test');

        $this->actingAs($user)->getJson('/api/v1/drive/files')->assertStatus(503)->assertJsonPath('code', 'GOOGLE_DRIVE_UNAVAILABLE');
    }

    public function test_a_rejected_request_is_a_422_that_never_echoes_googles_body(): void
    {
        Http::fake([self::FILES_URL => Http::response('SECRET-INTERNAL-DETAIL File not found: nope', 404)]);
        $user = $this->user('a@talimi.test');

        $response = $this->actingAs($user)->getJson('/api/v1/drive/files?folder_id=nope');
        $response->assertStatus(422)->assertJsonPath('code', 'GOOGLE_DRIVE_FAILED');
        $this->assertStringNotContainsString('SECRET-INTERNAL-DETAIL', $response->getContent());
    }

    public function test_input_is_validated(): void
    {
        Http::fake();
        $user = $this->user('a@talimi.test');

        $this->actingAs($user)->getJson('/api/v1/drive/files?search='.str_repeat('a', 121))->assertStatus(422);
        $this->actingAs($user)->getJson('/api/v1/drive/files?page_token='.str_repeat('a', 2049))->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_every_user_only_ever_uses_their_own_token_and_sees_only_their_own_files(): void
    {
        Http::fake(function (Request $r) {
            $token = $r->header('Authorization')[0] ?? '';

            return Http::response(['files' => [$this->file($token === 'Bearer tok-a' ? 'file-of-a' : 'file-of-b')]]);
        });
        $a = $this->user('a@talimi.test', accessToken: 'tok-a');
        $b = $this->user('b@talimi.test', accessToken: 'tok-b');
        $none = $this->user('none@talimi.test', drive: false);

        $this->actingAs($a)->getJson('/api/v1/drive/files')->assertJsonPath('data.0.id', 'file-of-a');
        $this->actingAs($b)->getJson('/api/v1/drive/files')->assertJsonPath('data.0.id', 'file-of-b');
        $this->actingAs($none)->getJson('/api/v1/drive/files')->assertStatus(409);

        Http::assertSentCount(2);
    }

    public function test_denied_drive_consent_stores_nothing(): void
    {
        $user = $this->user('a@talimi.test', drive: false);
        $other = $this->user('b@talimi.test', drive: false);
        Cache::put('google:state:d1', ['intent' => 'drive', 'user_id' => $user->id, 'mobile' => false], now()->addMinutes(10));

        $this->get('/api/v1/auth/google/callback?state=d1&error=access_denied')->assertRedirect();

        $this->assertNull($user->refresh()->google_refresh_token);
        $this->assertNull($other->refresh()->google_refresh_token);
    }

    public function test_the_drive_callback_connects_the_state_owner_only_and_a_withheld_scope_is_an_error(): void
    {
        $user = $this->user('a@talimi.test', drive: false);
        $other = $this->user('b@talimi.test', drive: false);

        $googleUser = Mockery::mock(SocialiteUser::class);
        $googleUser->shouldReceive('getId')->andReturn('g-x');
        $googleUser->shouldReceive('getEmail')->andReturn('Drive.Person@Gmail.Example');
        $googleUser->token = 'access-token';
        $googleUser->refreshToken = 'refresh-token';
        $googleUser->expiresIn = 3600;
        $googleUser->approvedScopes = ['openid', 'email'];
        $driver = Mockery::mock();
        $driver->shouldReceive('stateless')->andReturnSelf();
        $driver->shouldReceive('user')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

        Cache::put('google:state:d2', ['intent' => 'drive', 'user_id' => $user->id, 'mobile' => false], now()->addMinutes(10));
        $withheld = $this->get('/api/v1/auth/google/callback?state=d2')->assertRedirect();
        $withheldCode = $this->confirmLinkCodeFromRedirect((string) $withheld->headers->get('Location'));

        $this->actingAs($user)->postJson('/api/v1/auth/google/confirm-link', ['code' => $withheldCode])
            ->assertStatus(400)
            ->assertJsonPath('code', 'PERMISSION_DENIED');
        $this->assertFalse(app(GoogleService::class)->hasDriveAccess($user->refresh()));

        $googleUser->approvedScopes = array_merge(['openid'], GoogleService::DRIVE_SCOPES);
        Cache::put('google:state:d3', ['intent' => 'drive', 'user_id' => $user->id, 'mobile' => false], now()->addMinutes(10));
        $ok = $this->get('/api/v1/auth/google/callback?state=d3')->assertRedirect();
        $code = $this->confirmLinkCodeFromRedirect((string) $ok->headers->get('Location'));

        $this->actingAs($other)->postJson('/api/v1/auth/google/confirm-link', ['code' => $code])
            ->assertForbidden();
        $this->actingAs($user)->postJson('/api/v1/auth/google/confirm-link', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('connected', 'drive');

        $this->assertTrue(app(GoogleService::class)->hasDriveAccess($user->refresh()));
        $this->assertSame('drive.person@gmail.example', $user->google_email);
        $this->assertNull($other->refresh()->google_refresh_token);
        $this->assertFalse(app(GoogleService::class)->hasDriveAccess($other));
    }

    private function confirmLinkCodeFromRedirect(string $location): string
    {
        $this->assertStringStartsWith('https://app.test/auth/google/complete?code=', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return (string) ($query['code'] ?? '');
    }

    public function test_disconnecting_drive_revokes_at_google_when_it_is_the_last_feature_and_clears_the_email(): void
    {
        Http::fake(['https://oauth2.googleapis.com/revoke' => Http::response([], 200)]);
        $user = $this->user('a@talimi.test');

        $this->actingAs($user)->deleteJson('/api/v1/drive/disconnect')->assertOk();

        Http::assertSent(fn (Request $r) => $r->url() === 'https://oauth2.googleapis.com/revoke');
        $user->refresh();
        $this->assertNull($user->google_refresh_token);
        $this->assertNull($user->google_email);
        $this->assertSame([], $user->google_scopes);
    }

    public function test_disconnecting_drive_keeps_the_calendar_grant_and_does_not_revoke(): void
    {
        Http::fake();
        $user = $this->user('a@talimi.test', scopes: array_merge(GoogleService::DRIVE_SCOPES, GoogleService::CALENDAR_SCOPES));

        $this->actingAs($user)->deleteJson('/api/v1/drive/disconnect')->assertOk();

        Http::assertNothingSent();
        $user->refresh();
        $this->assertNotNull($user->google_refresh_token);
        $this->assertSame(GoogleService::CALENDAR_SCOPES, $user->google_scopes);
        $this->assertSame('g.a@talimi.test', $user->google_email);
    }
}
