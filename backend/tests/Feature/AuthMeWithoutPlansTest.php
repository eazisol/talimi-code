<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Staging regression: with no seeded `free` plan, /auth/me returned HTTP 500, so a
 * freshly registered account could never establish a session.
 */
class AuthMeWithoutPlansTest extends TestCase
{
    use RefreshDatabase;

    public function test_me_resolves_when_no_plans_are_seeded(): void
    {
        $this->assertSame(0, Plan::count());

        $user = User::create([
            'name' => 'No Plan',
            'email' => 'noplan@example.com',
            'password' => bcrypt('password'),
            'role' => 'student',
        ]);
        $token = $user->createToken('t')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'noplan@example.com')
            ->assertJsonPath('plan', null);
    }
}
