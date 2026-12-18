<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * AUD-P1-001: forgot-password used to 500 because the framework ResetPassword
 * notification needs a named `password.reset` route. The link must point at the
 * SPA: {FRONTEND_URL}/reset-password?token=...&email=...
 */
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_PASSWORD = 'old-password-123';

    private const NEW_PASSWORD = 'brand-new-password-456';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.frontend_url' => 'https://app.talimi.test/']);

        // B7: with the Talimi email integration on (phpunit.xml enables it) the reset link goes
        // through EmailService instead of the framework notification. These tests cover the
        // framework-notification fallback, so switch the integration off here; the integration
        // path is covered by B7PasswordResetEmailTest.
        config(['services.talimi_email.enabled' => false]);
    }

    private function makeUser(string $email = 'student+reset@example.com'): User
    {
        return User::factory()->create([
            'email' => $email,
            'password' => Hash::make(self::OLD_PASSWORD),
        ]);
    }

    /**
     * Requests a reset link and returns the plain token captured from the notification.
     */
    private function requestToken(User $user): string
    {
        Notification::fake();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use (&$token) {
            $token = $n->token;

            return true;
        });

        return $token;
    }

    private function resetPayload(User $user, string $token, array $overrides = []): array
    {
        return array_merge([
            'email' => $user->email,
            'token' => $token,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ], $overrides);
    }

    public function test_forgot_password_for_existing_user_sends_frontend_reset_link(): void
    {
        Notification::fake();
        $user = $this->makeUser();

        $response = $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email]);

        $response->assertOk()->assertExactJson(['message' => 'Reset link sent']);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $url = $notification->toMail($user)->actionUrl;

            $this->assertStringStartsWith('https://app.talimi.test/reset-password?', $url);
            $this->assertStringContainsString('token=' . rawurlencode($notification->token), $url);
            // "+" and "@" must be percent-encoded so the frontend reads the exact email.
            $this->assertStringContainsString('email=student%2Breset%40example.com', $url);

            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $this->assertSame($notification->token, $query['token']);
            $this->assertSame($user->email, $query['email']);

            return true;
        });
    }

    public function test_forgot_password_renders_real_mail_without_error(): void
    {
        // No Notification::fake(): the mail is actually built (array mailer), which is
        // where route('password.reset') used to throw and produce the 500.
        $user = $this->makeUser();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertExactJson(['message' => 'Reset link sent']);

        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_forgot_password_for_unknown_email_is_indistinguishable(): void
    {
        Notification::fake();
        $user = $this->makeUser();

        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email]);
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com']);

        $unknown->assertStatus($known->status());
        $this->assertSame($known->json(), $unknown->json());
        Notification::assertSentTimes(ResetPassword::class, 1);
    }

    public function test_forgot_password_throttled_request_returns_same_response(): void
    {
        Notification::fake();
        $user = $this->makeUser();

        $first = $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email]);
        $second = $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email]);

        $second->assertStatus($first->status());
        $this->assertSame($first->json(), $second->json());
        // The broker throttles the second request, so only one email goes out.
        Notification::assertSentTimes(ResetPassword::class, 1);
    }

    public function test_forgot_password_requires_valid_email(): void
    {
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_reset_with_valid_token_changes_password_and_login(): void
    {
        $user = $this->makeUser();
        $token = $this->requestToken($user);

        $this->postJson('/api/v1/auth/reset-password', $this->resetPayload($user, $token))
            ->assertOk()
            ->assertJson(['message' => 'Password reset successful']);

        $user->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->password));
        $this->assertFalse(Hash::check(self::OLD_PASSWORD, $user->password));

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::OLD_PASSWORD])
            ->assertStatus(401);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::NEW_PASSWORD])
            ->assertOk();
    }

    public function test_reset_revokes_existing_api_tokens(): void
    {
        $user = $this->makeUser();
        $user->createToken('old-session');
        $token = $this->requestToken($user);

        $this->postJson('/api/v1/auth/reset-password', $this->resetPayload($user, $token))->assertOk();

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_reset_with_invalid_token_is_rejected(): void
    {
        $user = $this->makeUser();
        $this->requestToken($user);

        $this->postJson('/api/v1/auth/reset-password', $this->resetPayload($user, 'wrong-token'))
            ->assertStatus(400)
            ->assertJson(['message' => 'Password reset failed', 'code' => 'PASSWORDS.TOKEN']);

        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $user->refresh()->password));
    }

    public function test_reset_for_unknown_email_looks_like_invalid_token(): void
    {
        $user = $this->makeUser();
        $token = $this->requestToken($user);

        $this->postJson('/api/v1/auth/reset-password', $this->resetPayload($user, $token, ['email' => 'nobody@example.com']))
            ->assertStatus(400)
            ->assertJson(['message' => 'Password reset failed', 'code' => 'PASSWORDS.TOKEN']);
    }

    public function test_reset_with_expired_token_is_rejected(): void
    {
        $user = $this->makeUser();
        $token = $this->requestToken($user);

        $this->travel(config('auth.passwords.users.expire') + 1)->minutes();

        $this->postJson('/api/v1/auth/reset-password', $this->resetPayload($user, $token))
            ->assertStatus(400)
            ->assertJson(['code' => 'PASSWORDS.TOKEN']);

        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $user->refresh()->password));
    }

    public function test_reset_validation_errors(): void
    {
        $user = $this->makeUser();
        $token = $this->requestToken($user);

        $this->postJson('/api/v1/auth/reset-password', $this->resetPayload($user, $token, [
            'password_confirmation' => 'something-else-entirely',
        ]))->assertStatus(422)->assertJsonValidationErrors('password');

        $this->postJson('/api/v1/auth/reset-password', $this->resetPayload($user, $token, [
            'password' => 'short',
            'password_confirmation' => 'short',
        ]))->assertStatus(422)->assertJsonValidationErrors('password');

        $this->postJson('/api/v1/auth/reset-password', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'token', 'password']);

        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $user->refresh()->password));
    }

    public function test_reset_token_is_single_use(): void
    {
        $user = $this->makeUser();
        $token = $this->requestToken($user);

        $this->postJson('/api/v1/auth/reset-password', $this->resetPayload($user, $token))->assertOk();

        $this->postJson('/api/v1/auth/reset-password', $this->resetPayload($user, $token, [
            'password' => 'third-password-789',
            'password_confirmation' => 'third-password-789',
        ]))->assertStatus(400)->assertJson(['code' => 'PASSWORDS.TOKEN']);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->refresh()->password));
    }
}
