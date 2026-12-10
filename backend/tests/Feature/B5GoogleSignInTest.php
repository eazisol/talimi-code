<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/** Mocked-provider tests for "Sign in with Google" (no real Google call). */
class B5GoogleSignInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        config()->set('app.frontend_url', 'https://app.test');
        Http::preventStrayRequests();
    }

    /** A real Socialite user object, exactly as the Google driver returns it. */
    private function googleReturns(string $id, string $email, bool|null $verified = true, string $name = 'Gina Google'): void
    {
        $raw = ['sub' => $id, 'email' => $email, 'name' => $name];
        if ($verified !== null) {
            $raw['email_verified'] = $verified;
        }

        $user = (new SocialiteUser)->setRaw($raw)->map(['id' => $id, 'name' => $name, 'email' => $email, 'avatar' => null]);
        $user->token = 'access-token';
        $user->refreshToken = 'refresh-token';
        $user->expiresIn = 3600;

        $driver = Mockery::mock();
        $driver->shouldReceive('stateless')->andReturnSelf();
        $driver->shouldReceive('user')->andReturn($user);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);
    }

    private function state(string $name = 's', string $intent = 'login'): void
    {
        Cache::put('google:state:'.$name, ['intent' => $intent, 'user_id' => null, 'mobile' => false], now()->addMinutes(10));
    }

    private function location(string $state = 's', string $query = ''): string
    {
        return (string) $this->get('/api/v1/auth/google/callback?state='.$state.$query)->headers->get('Location');
    }

    public function test_the_redirect_returns_a_google_url_with_a_one_time_state_and_login_scopes_only(): void
    {
        config()->set('services.google.client_id', 'cid');
        config()->set('services.google.client_secret', 'sec');
        config()->set('services.google.redirect', 'https://api.test/api/v1/auth/google/callback');

        $url = $this->getJson('/api/v1/auth/google/redirect')->assertOk()->json('authorization_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        $this->assertStringStartsWith('https://accounts.google.com/', $url);
        $this->assertSame(40, strlen($q['state']));
        $this->assertTrue(Cache::has('google:state:'.$q['state']));
        $this->assertStringNotContainsString('drive', $q['scope']);
        $this->assertStringNotContainsString('calendar', $q['scope']);
    }

    public function test_a_first_time_google_user_is_parked_for_registration_then_created_and_logged_in(): void
    {
        $this->googleReturns('g-1', 'newbie@gmail.example');
        $this->state();

        $location = $this->location();
        $this->assertStringStartsWith('https://app.test/auth/callback?signup=', $location);
        $this->assertStringNotContainsString('token', $location);
        $this->assertSame(0, User::count(), 'nothing is created before the person confirms');

        $code = substr($location, strlen('https://app.test/auth/callback?signup='));
        $this->postJson('/api/v1/auth/google/signup', ['code' => $code, 'age_confirmed' => true, 'name' => 'Newbie', 'role' => 'student'])
            ->assertCreated()
            ->assertJsonPath('user.email', 'newbie@gmail.example')
            ->assertJsonStructure(['token']);

        $user = User::firstOrFail();
        $this->assertSame('g-1', $user->google_id);
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_an_existing_google_identity_logs_in_through_a_single_use_code_and_the_token_never_appears_in_the_url(): void
    {
        $user = User::create(['name' => 'Gina', 'email' => 'gina@gmail.example', 'password' => 'password', 'email_verified_at' => now()]);
        $user->forceFill(['google_id' => 'g-2'])->save();
        $this->googleReturns('g-2', 'gina@gmail.example');
        $this->state();

        $location = $this->location();
        $this->assertStringStartsWith('https://app.test/auth/callback?code=', $location);
        $code = substr($location, strlen('https://app.test/auth/callback?code='));

        $first = $this->postJson('/api/v1/auth/google/exchange', ['code' => $code])->assertOk();
        $this->assertNotEmpty($first->json('token'));
        $this->assertStringNotContainsString($first->json('token'), $location);

        $this->postJson('/api/v1/auth/google/exchange', ['code' => $code])->assertStatus(400)->assertJsonPath('code', 'INVALID_CODE');
    }

    public function test_the_same_google_identity_still_signs_in_after_the_email_changed_at_google(): void
    {
        $user = User::create(['name' => 'Gina', 'email' => 'gina@gmail.example', 'password' => 'password', 'email_verified_at' => now()]);
        $user->forceFill(['google_id' => 'g-2'])->save();
        $this->googleReturns('g-2', 'gina.new@gmail.example', verified: false);
        $this->state();

        $this->assertStringStartsWith('https://app.test/auth/callback?code=', $this->location());
        $this->assertSame(1, User::count());
    }

    public function test_an_unverified_google_email_cannot_sign_in_to_an_existing_account_by_email(): void
    {
        $victim = User::create(['name' => 'Victim', 'email' => 'victim@example.com', 'password' => 'password', 'email_verified_at' => now()]);
        $this->googleReturns('attacker-g', 'victim@example.com', verified: false);
        $this->state();

        $location = $this->location();

        $this->assertStringContainsString('auth/callback?error=', $location);
        $this->assertStringNotContainsString('code=', $location);
        $this->assertNull($victim->refresh()->google_id, 'the account was not linked to the attacker');
    }

    public function test_a_missing_email_verified_claim_is_treated_as_unverified(): void
    {
        $victim = User::create(['name' => 'Victim', 'email' => 'victim@example.com', 'password' => 'password', 'email_verified_at' => now()]);
        $this->googleReturns('attacker-g', 'victim@example.com', verified: null);
        $this->state();

        $this->assertStringContainsString('auth/callback?error=', $this->location());
        $this->assertNull($victim->refresh()->google_id);
    }

    public function test_an_unverified_google_email_cannot_even_start_a_registration(): void
    {
        $this->googleReturns('g-9', 'nobody@example.com', verified: false);
        $this->state();

        $location = $this->location();

        $this->assertStringContainsString('auth/callback?error=', $location);
        $this->assertStringNotContainsString('signup=', $location);
        $this->assertSame(0, User::count());
    }

    public function test_a_verified_google_email_links_to_the_existing_account(): void
    {
        $user = User::create(['name' => 'Existing', 'email' => 'exists@gmail.example', 'password' => 'password', 'email_verified_at' => now()]);
        $this->googleReturns('g-3', 'exists@gmail.example');
        $this->state();

        $this->assertStringStartsWith('https://app.test/auth/callback?code=', $this->location());
        $this->assertSame('g-3', $user->refresh()->google_id);
        $this->assertSame(1, User::count());
        $this->assertTrue(Hash::check('password', $user->password), 'a verified owner keeps their password');
    }

    public function test_an_email_already_linked_to_another_google_identity_is_never_re_pointed(): void
    {
        $user = User::create(['name' => 'Existing', 'email' => 'exists@gmail.example', 'password' => 'password', 'email_verified_at' => now()]);
        $user->forceFill(['google_id' => 'g-original'])->save();
        $this->googleReturns('g-other', 'exists@gmail.example');
        $this->state();

        $location = $this->location();

        $this->assertStringContainsString('auth/callback?error=', $location);
        $this->assertSame('g-original', $user->refresh()->google_id);
    }

    public function test_taking_over_an_unverified_pre_registered_account_cuts_off_the_planted_password_and_sessions(): void
    {
        $planted = User::create(['name' => 'Planted', 'email' => 'owner@gmail.example', 'password' => 'attacker-pass']);
        $this->assertNull($planted->email_verified_at);
        $planted->createToken('attacker');
        $this->googleReturns('g-owner', 'owner@gmail.example');
        $this->state();

        $this->assertStringStartsWith('https://app.test/auth/callback?code=', $this->location());

        $planted->refresh();
        $this->assertFalse(Hash::check('attacker-pass', $planted->password));
        $this->assertSame(0, $planted->tokens()->count());
        $this->assertNotNull($planted->email_verified_at);
        $this->assertSame('g-owner', $planted->google_id);
    }

    public function test_a_suspended_account_cannot_sign_in_with_google(): void
    {
        $user = User::create(['name' => 'Sus', 'email' => 'sus@gmail.example', 'password' => 'password', 'email_verified_at' => now()]);
        $user->forceFill(['status' => 'suspended', 'google_id' => 'g-s'])->save();
        $this->googleReturns('g-s', 'sus@gmail.example');
        $this->state();

        $location = $this->location();

        $this->assertStringContainsString('error=Account+suspended', $location);
        $this->assertStringNotContainsString('code=', $location);
    }

    public function test_denied_consent_redirects_with_a_friendly_error_and_creates_nothing(): void
    {
        $this->state();

        $location = $this->location('s', '&error=access_denied');

        $this->assertStringStartsWith('https://app.test/auth/callback?error=', $location);
        $this->assertStringContainsString('not+granted', $location);
        $this->assertSame(0, User::count());
    }

    public function test_an_arbitrary_google_error_is_generic_and_does_not_echo_the_query(): void
    {
        $this->state();

        $location = $this->location('s', '&error='.urlencode('<script>alert(1)</script>'));

        $this->assertStringNotContainsString('script', $location);
        $this->assertStringContainsString('sign-in+failed', $location);
    }

    public function test_a_missing_forged_or_replayed_state_is_rejected_before_google_is_contacted(): void
    {
        Socialite::shouldReceive('driver')->never();

        foreach (['', '?state=forged&code=abc', '?code=abc'] as $query) {
            $this->assertStringContainsString(
                'Expired+or+invalid+OAuth+state',
                (string) $this->get('/api/v1/auth/google/callback'.$query)->headers->get('Location'),
            );
        }
    }

    public function test_the_state_is_single_use(): void
    {
        $this->state('once');
        $this->get('/api/v1/auth/google/callback?state=once&error=access_denied');

        $this->assertStringContainsString('Expired+or+invalid', $this->location('once', '&error=access_denied'));
    }

    public function test_a_token_exchange_failure_returns_a_generic_error_and_no_account(): void
    {
        $driver = Mockery::mock();
        $driver->shouldReceive('stateless')->andReturnSelf();
        $driver->shouldReceive('user')->andThrow(new \RuntimeException('client_secret=TOP-SECRET leaked in message'));
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);
        $this->state();

        $location = $this->location();

        $this->assertStringContainsString('error=', $location);
        $this->assertStringNotContainsString('TOP-SECRET', $location);
        $this->assertSame(0, User::count());
    }

    public function test_an_unknown_exchange_code_is_rejected_and_validation_is_enforced(): void
    {
        $this->postJson('/api/v1/auth/google/exchange', ['code' => 'nope'])->assertStatus(400)->assertJsonPath('code', 'INVALID_CODE');
        $this->postJson('/api/v1/auth/google/exchange', [])->assertStatus(422);
    }

    public function test_the_callback_does_not_write_codes_tokens_or_secrets_to_the_log(): void
    {
        $logged = [];
        Log::shouldReceive('channel', 'stack', 'debug', 'info', 'notice', 'warning', 'error')->andReturnUsing(function (...$args) use (&$logged) {
            $logged[] = json_encode($args);

            return null;
        });

        $user = User::create(['name' => 'Gina', 'email' => 'gina@gmail.example', 'password' => 'password', 'email_verified_at' => now()]);
        $user->forceFill(['google_id' => 'g-2'])->save();
        $this->googleReturns('g-2', 'gina@gmail.example');
        $this->state();

        $location = $this->location();
        $code = substr($location, strlen('https://app.test/auth/callback?code='));

        $dump = implode("\n", $logged);
        $this->assertStringNotContainsString($code, $dump);
        $this->assertStringNotContainsString('refresh-token', $dump);
    }

    public function test_the_signup_prefill_reveals_only_name_email_and_avatar(): void
    {
        Cache::put('google:signup:c1', [
            'google_id' => 'g-1', 'email' => 'new@example.com', 'name' => 'New', 'avatar' => null,
            'token' => 'SECRET-ACCESS', 'refresh_token' => 'SECRET-REFRESH', 'expires_in' => 3600, 'scopes' => [],
        ], now()->addMinutes(30));

        $body = $this->getJson('/api/v1/auth/google/signup?code=c1')->assertOk()->getContent();

        $this->assertStringNotContainsString('SECRET', $body);
        $this->assertStringNotContainsString('g-1', $body);
    }
}
