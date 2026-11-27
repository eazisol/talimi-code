<?php

namespace Tests\Feature;

use App\Jobs\SendPasswordResetEmailJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class PasswordResetQueuedTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_reset_email_is_queued_not_sent_inside_the_request(): void
    {
        Bus::fake();
        $user = User::create(['name' => 'R', 'email' => 'reset@example.com', 'password' => 'password']);

        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])
            ->assertOk()->assertJsonPath('message', 'Reset link sent');

        Bus::assertDispatched(SendPasswordResetEmailJob::class, fn ($job) => $job->userId === $user->id);
    }

    public function test_unknown_and_known_addresses_get_the_same_answer_and_only_the_known_one_queues(): void
    {
        Bus::fake();
        User::create(['name' => 'R', 'email' => 'known@example.com', 'password' => 'password']);

        $a = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'known@example.com']);
        $b = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com']);

        $this->assertSame($a->status(), $b->status());
        $this->assertSame($a->json(), $b->json());
        Bus::assertDispatchedTimes(SendPasswordResetEmailJob::class, 1);
    }
}
