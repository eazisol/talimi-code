<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Batch 5 (E): throttling and uniformity of the credential endpoints. */
class B5AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email = 'sec@example.com'): User
    {
        return User::create(['name' => 'Sec', 'email' => $email, 'password' => 'password123', 'role' => 'student']);
    }

    public function test_login_is_throttled_per_ip_and_email_with_a_429(): void
    {
        $this->makeUser();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => 'sec@example.com', 'password' => 'wrong-pass'])
                ->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/login', ['email' => 'sec@example.com', 'password' => 'wrong-pass'])
            ->assertStatus(429);

        // Even the right password is refused while locked out for this IP+email ...
        $this->postJson('/api/v1/auth/login', ['email' => 'sec@example.com', 'password' => 'password123'])
            ->assertStatus(429);

        // ... but another email from the same IP is not locked out.
        $this->makeUser('other@example.com');
        $this->postJson('/api/v1/auth/login', ['email' => 'other@example.com', 'password' => 'password123'])
            ->assertOk();
    }

    public function test_login_email_case_does_not_bypass_the_throttle(): void
    {
        $this->makeUser();
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => 'SEC@example.com', 'password' => 'nope-nope'])->assertStatus(401);
        }
        $this->postJson('/api/v1/auth/login', ['email' => 'sec@example.com', 'password' => 'nope-nope'])->assertStatus(429);
    }

    public function test_login_failures_are_uniform_for_unknown_and_known_accounts(): void
    {
        $this->makeUser();

        $known = $this->postJson('/api/v1/auth/login', ['email' => 'sec@example.com', 'password' => 'wrong-pass']);
        $unknown = $this->postJson('/api/v1/auth/login', ['email' => 'ghost@example.com', 'password' => 'wrong-pass']);

        $known->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');
        $this->assertSame($known->json(), $unknown->json());
        $this->assertSame($known->status(), $unknown->status());
    }

    public function test_forgot_password_is_throttled_but_stays_generic_below_the_limit(): void
    {
        $this->makeUser();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/forgot-password', ['email' => 'sec@example.com'])->assertOk();
        }
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'sec@example.com'])->assertStatus(429);
        // An unknown address has its own (equal) budget and the same body.
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ghost@example.com'])
            ->assertOk()->assertJson(['message' => 'Reset link sent']);
    }

    public function test_reset_password_attempts_are_throttled(): void
    {
        $this->makeUser();
        $payload = ['email' => 'sec@example.com', 'token' => 'bad', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1'];
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/reset-password', $payload)->assertStatus(400);
        }
        $this->postJson('/api/v1/auth/reset-password', $payload)->assertStatus(429);
    }

    public function test_register_is_throttled_per_ip(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/v1/auth/register', ['name' => '', 'email' => 'x', 'password' => 'y'])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/register', ['name' => '', 'email' => 'x', 'password' => 'y'])->assertStatus(429);
    }

    public function test_password_change_guessing_is_throttled_per_user(): void
    {
        $user = $this->makeUser();
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)->putJson('/api/v1/profile/password', [
                'current_password' => 'guess-wrong', 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass',
            ])->assertStatus(400)->assertJsonPath('code', 'INVALID_PASSWORD');
        }
        $this->actingAs($user)->putJson('/api/v1/profile/password', [
            'current_password' => 'password123', 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass',
        ])->assertStatus(429);
    }

    public function test_limiters_are_independent_between_routes(): void
    {
        $this->makeUser();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/forgot-password', ['email' => 'sec@example.com'])->assertOk();
        }
        // Exhausting forgot-password does not lock login.
        $this->postJson('/api/v1/auth/login', ['email' => 'sec@example.com', 'password' => 'password123'])->assertOk();
    }
}
