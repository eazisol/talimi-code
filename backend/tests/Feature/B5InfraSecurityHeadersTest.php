<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class B5InfraSecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_responses_carry_baseline_security_headers(): void
    {
        foreach ([$this->getJson('/api/v1/plans'), $this->getJson('/api/v1/courses'), $this->get('/up')] as $res) {
            $res->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('Referrer-Policy', 'no-referrer');
            $this->assertNull($res->headers->get('Strict-Transport-Security'), 'HSTS only over HTTPS');
        }
    }

    public function test_hsts_is_sent_over_https_only(): void
    {
        $this->getJson('https://localhost/api/v1/plans')->assertHeader('Strict-Transport-Security');
    }

    public function test_error_responses_also_have_headers(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'student']));

        $this->getJson('/api/v1/courses/99999')->assertNotFound()->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_login_is_throttled_per_email_and_ip(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'x'])
                ->assertStatus(401);
        }
        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'x'])->assertStatus(429);
        // A different email from the same IP has its own bucket.
        $this->postJson('/api/v1/auth/login', ['email' => 'other@example.com', 'password' => 'x'])->assertStatus(401);
    }
}
