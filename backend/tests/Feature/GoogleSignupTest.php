<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\TestCase;

class GoogleSignupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Google tokens are encrypted at rest, which needs an app key in this env.
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }

    private function fakeGoogleUser(string $id, string $email, string $name): void
    {
        $googleUser = Mockery::mock(SocialiteUser::class);
        $googleUser->shouldReceive('getId')->andReturn($id);
        $googleUser->shouldReceive('getEmail')->andReturn($email);
        $googleUser->shouldReceive('getName')->andReturn($name);
        $googleUser->shouldReceive('getAvatar')->andReturn('https://example.com/a.png');
        $googleUser->user = ['email_verified' => true];
        $googleUser->token = 'access-token';
        $googleUser->refreshToken = 'refresh-token';
        $googleUser->expiresIn = 3600;

        $driver = Mockery::mock();
        $driver->shouldReceive('stateless')->andReturnSelf();
        $driver->shouldReceive('user')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);
    }

    private function pending(): array
    {
        return [
            'google_id' => 'g-123',
            'email' => 'new@example.com',
            'name' => 'New Student',
            'avatar' => null,
            'token' => 'access',
            'refresh_token' => 'refresh',
            'expires_in' => 3600,
            'scopes' => ['openid', 'email'],
        ];
    }

    public function test_an_unknown_google_account_is_sent_to_registration_instead_of_being_created(): void
    {
        config()->set('app.frontend_url', 'https://app.test');
        Cache::put('google:state:abc', ['intent' => 'login', 'user_id' => null, 'mobile' => false], now()->addMinutes(10));
        $this->fakeGoogleUser('g-123', 'new@example.com', 'New Student');

        $response = $this->get('/api/v1/auth/google/callback?state=abc&scope=openid%20email');

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertStringStartsWith('https://app.test/auth/callback?signup=', $location);
        $this->assertSame(0, User::count());

        $code = substr($location, strlen('https://app.test/auth/callback?signup='));

        $this->getJson('/api/v1/auth/google/signup?code='.$code)
            ->assertOk()
            ->assertJsonPath('email', 'new@example.com')
            ->assertJsonPath('name', 'New Student');
    }

    public function test_an_existing_google_account_still_logs_straight_in(): void
    {
        config()->set('app.frontend_url', 'https://app.test');
        User::create(['name' => 'Old', 'email' => 'old@example.com', 'password' => 'password']);
        Cache::put('google:state:abc', ['intent' => 'login', 'user_id' => null, 'mobile' => false], now()->addMinutes(10));
        $this->fakeGoogleUser('g-9', 'old@example.com', 'Old');

        $location = $this->get('/api/v1/auth/google/callback?state=abc')->headers->get('Location');

        $this->assertStringStartsWith('https://app.test/auth/callback?code=', $location);
        $this->assertSame(1, User::count());
    }

    public function test_completing_the_signup_creates_the_account_with_the_google_identity(): void
    {
        Cache::put('google:signup:pending1', $this->pending(), now()->addMinutes(30));

        $this->postJson('/api/v1/auth/google/signup', ['code' => 'pending1', 'age_confirmed' => true, 'name' => 'Edited Name', 'role' => 'student'])
            ->assertCreated()
            ->assertJsonPath('user.email', 'new@example.com')
            ->assertJsonPath('user.name', 'Edited Name')
            ->assertJsonPath('needs_onboarding', true)
            ->assertJsonStructure(['token']);

        $user = User::first();
        $this->assertSame('g-123', $user->google_id);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNotNull($user->google_refresh_token);

        // The code is single-use.
        $this->postJson('/api/v1/auth/google/signup', ['code' => 'pending1', 'age_confirmed' => true, 'name' => 'Again'])->assertStatus(400);
    }

    public function test_a_provider_can_register_through_google(): void
    {
        Cache::put('google:signup:pending2', $this->pending(), now()->addMinutes(30));

        $this->postJson('/api/v1/auth/google/signup', ['code' => 'pending2', 'age_confirmed' => true, 'name' => 'Dr Mentor', 'role' => 'mentor', 'phone' => '+972501234567'])
            ->assertCreated()
            ->assertJsonPath('user.role', 'mentor')
            ->assertJsonPath('needs_onboarding', false);
    }

    public function test_signup_refuses_when_the_email_was_registered_meanwhile(): void
    {
        Cache::put('google:signup:pending3', $this->pending(), now()->addMinutes(30));
        User::create(['name' => 'Taken', 'email' => 'new@example.com', 'password' => 'password']);

        $this->postJson('/api/v1/auth/google/signup', ['code' => 'pending3', 'age_confirmed' => true, 'name' => 'New'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ALREADY_REGISTERED');
        $this->assertSame(1, User::count());
    }

    public function test_an_unknown_code_is_rejected(): void
    {
        $this->getJson('/api/v1/auth/google/signup?code=nope')->assertStatus(400);
        $this->postJson('/api/v1/auth/google/signup', ['code' => 'nope', 'age_confirmed' => true, 'name' => 'X'])->assertStatus(400);
    }
}
