<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Live staging showed GET /courses/abc and /folders/undefined returning HTTP 500. */
class NonNumericIdRouteTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_numeric_ids_are_404_not_500(): void
    {
        Plan::create(['code' => 'free', 'name' => 'Free', 'price_cents' => 0, 'interval' => 'monthly', 'features' => ['uploads_per_month' => 3]]);
        $user = User::create(['name' => 'T', 'email' => 't@example.com', 'password' => bcrypt('password'), 'role' => 'student']);
        $token = $user->createToken('t')->plainTextToken;

        foreach (['/courses/abc', '/folders/undefined', '/books/x', '/summaries/null', '/forum/threads/abc'] as $path) {
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/v1'.$path)
                ->assertNotFound();
        }

        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/courses/99999')->assertNotFound();
    }
}
