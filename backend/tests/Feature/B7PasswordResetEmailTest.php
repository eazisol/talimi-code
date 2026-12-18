<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * B7 item 3: the password-reset mail goes through the Talimi email integration when it is
 * configured, and through the framework notification otherwise. Http::fake only; no real
 * CRM call is made.
 */
class B7PasswordResetEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.frontend_url' => 'https://app.talimi.test/',
            'services.talimi_email.enabled' => true,
            'services.talimi_email.api_key' => 'test-dummy-webxceed-key',
        ]);
    }

    private function user(): User
    {
        return User::factory()->create(['email' => 'student+reset@example.com', 'name' => 'Reem']);
    }

    public function test_the_reset_link_is_sent_through_email_service_when_the_integration_is_configured(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        Notification::fake();
        $user = $this->user();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertExactJson(['message' => 'Reset link sent']);

        // The framework notification is NOT used on this path.
        Notification::assertNothingSent();
        Http::assertSentCount(1);

        Http::assertSent(function (Request $request) use ($user) {
            $content = (string) $request['content'];
            preg_match('/href="([^"]+)"/', $content, $match);
            $url = html_entity_decode($match[1] ?? '');
            $parts = parse_url($url);
            parse_str((string) ($parts['query'] ?? ''), $query);

            return $request->url() === 'https://crm.webxceed.com/api/send-email'
                && $request['recipients'] === $user->email
                && $request['subject'] === 'Reset your Talimi password'
                && $request['api_key'] === 'test-dummy-webxceed-key'
                // Same frontend link format AppServiceProvider builds.
                && str_starts_with($url, 'https://app.talimi.test/reset-password?')
                && $query['email'] === $user->email
                && strlen($query['token'] ?? '') > 20
                && str_contains($content, 'Hi Reem,');
        });
    }

    public function test_the_emailed_token_is_a_valid_reset_token(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        $user = $this->user();
        $captured = null;

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();

        Http::assertSent(function (Request $request) use (&$captured) {
            preg_match('/href="([^"]+)"/', (string) $request['content'], $match);
            parse_str((string) parse_url(html_entity_decode($match[1] ?? ''), PHP_URL_QUERY), $query);
            $captured = $query;

            return true;
        });

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $captured['email'],
            'token' => $captured['token'],
            'password' => 'brand-new-password-456',
            'password_confirmation' => 'brand-new-password-456',
        ])->assertOk();
    }

    public function test_it_falls_back_to_the_framework_notification_when_the_integration_is_disabled(): void
    {
        Http::fake();
        Notification::fake();
        config(['services.talimi_email.enabled' => false]);
        $user = $this->user();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();

        Notification::assertSentTo($user, ResetPassword::class);
        Http::assertNothingSent();
    }

    public function test_it_falls_back_to_the_framework_notification_when_the_api_key_is_missing(): void
    {
        Http::fake();
        Notification::fake();
        config(['services.talimi_email.api_key' => '']);
        $user = $this->user();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();

        Notification::assertSentTo($user, ResetPassword::class);
        Http::assertNothingSent();
    }

    public function test_a_crm_failure_does_not_break_the_response_or_leak_the_link_into_logs(): void
    {
        Http::fake(['*' => Http::response('SECRET-PROVIDER-BODY', 500)]);
        Log::spy();
        $user = $this->user();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertExactJson(['message' => 'Reset link sent']);

        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => $message === 'Password reset email was not delivered')->once();

        $token = null;
        Http::assertSent(function (Request $request) use (&$token) {
            preg_match('/token=([^&"]+)/', (string) $request['content'], $match);
            $token = urldecode($match[1] ?? '');

            return true;
        });
        $this->assertNotEmpty($token);

        // No log call (any level) may carry the token, the reset URL, the address or the response body in its context.
        $this->assertNoLoggedValue($token);
        $this->assertNoLoggedValue('reset-password?');
        $this->assertNoLoggedValue($user->email);
        $this->assertNoLoggedValue('SECRET-PROVIDER-BODY');
    }

    private function assertNoLoggedValue(string $needle): void
    {
        foreach (['error', 'warning', 'info', 'debug', 'notice'] as $level) {
            Log::shouldNotHaveReceived($level, [
                \Mockery::any(),
                \Mockery::on(fn ($context) => is_array($context) && str_contains(json_encode($context), $needle)),
            ]);
        }
    }

    public function test_the_default_notification_still_builds_the_frontend_url(): void
    {
        $user = $this->user();
        $url = (new ResetPassword('abc123'))->toMail($user)->actionUrl;

        $this->assertSame('https://app.talimi.test/reset-password?token=abc123&email=student%2Breset%40example.com', $url);
    }
}
