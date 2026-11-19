<?php

namespace Tests\Feature;

use App\Jobs\SyncGoogleCalendarJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** B7 item 5: one SyncGoogleCalendarJob per user at a time. */
class B7GoogleCalendarOverlapTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::create(['name' => 'U', 'email' => uniqid('u').'@example.com', 'password' => 'password']);
    }

    private function middlewareFor(User $user): WithoutOverlapping
    {
        $middleware = (new SyncGoogleCalendarJob($user))->middleware();

        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware[0]);

        return $middleware[0];
    }

    public function test_the_job_declares_without_overlapping_keyed_by_user_id(): void
    {
        $user = $this->user();
        $middleware = $this->middlewareFor($user);

        $this->assertSame((string) $user->id, $middleware->key);
        // A skipped run is dropped, not released: the 15-minute schedule picks the user up again.
        $this->assertNull($middleware->releaseAfter);
        // The lock outlives the job timeout so a crashed worker cannot hold it for long.
        $this->assertGreaterThan((new SyncGoogleCalendarJob($user))->timeout, $middleware->expiresAfter);
        $this->assertLessThanOrEqual(900, $middleware->expiresAfter);
    }

    public function test_different_users_get_different_keys(): void
    {
        $this->assertNotSame(
            $this->middlewareFor($this->user())->key,
            $this->middlewareFor($this->user())->key,
        );
    }

    public function test_a_second_run_for_the_same_user_is_skipped_while_the_first_holds_the_lock(): void
    {
        $user = $this->user();
        $job = new SyncGoogleCalendarJob($user);
        $middleware = $this->middlewareFor($user);
        $lockKey = 'laravel-queue-overlap:'.SyncGoogleCalendarJob::class.':'.$user->id;

        $held = Cache::lock($lockKey, 600);
        $this->assertTrue($held->get());

        $ran = false;
        $middleware->handle($job, function () use (&$ran) {
            $ran = true;
        });

        $this->assertFalse($ran, 'An overlapping run for the same user must not execute.');

        $held->release();

        $middleware->handle($job, function () use (&$ran) {
            $ran = true;
        });

        $this->assertTrue($ran, 'Once the lock is free the job runs.');
    }

    public function test_another_users_run_is_not_blocked(): void
    {
        $busy = $this->user();
        $other = $this->user();
        $held = Cache::lock('laravel-queue-overlap:'.SyncGoogleCalendarJob::class.':'.$busy->id, 600);
        $this->assertTrue($held->get());

        $ran = false;
        $this->middlewareFor($other)->handle(new SyncGoogleCalendarJob($other), function () use (&$ran) {
            $ran = true;
        });

        $this->assertTrue($ran);
        $held->release();
    }
}
