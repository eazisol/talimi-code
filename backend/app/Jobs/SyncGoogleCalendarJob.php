<?php

namespace App\Jobs;

use App\Exceptions\GoogleApiException;
use App\Models\User;
use App\Services\GoogleCalendarService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/** Full window sync for one user: push bookings, then refresh busy times. */
class SyncGoogleCalendarJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $backoff = 60;

    public int $timeout = 300;

    public function __construct(public User $user) {}

    /**
     * The scheduler dispatches this for every user every 15 minutes, so a slow run
     * must not be joined by the next one for the same user. A skipped run is simply
     * dropped (dontRelease): the next scheduled run picks the user up again. The
     * lock outlives $timeout so a crashed worker cannot hold it for long.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping((string) $this->user->getKey()))
                ->dontRelease()
                ->expireAfter($this->timeout + 60),
        ];
    }

    public function handle(GoogleCalendarService $calendar): void
    {
        try {
            $calendar->syncUser($this->user);
        } catch (GoogleApiException $e) {
            Log::warning('Google Calendar sync failed', [
                'user_id' => $this->user->id,
                'reason' => $e->reason,
                'error' => $e->getMessage(),
            ]);

            // Google was busy or briefly unreachable, so let the queue try again.
            // A revoked grant or a rejected request would fail the same way twice.
            if (in_array($e->reason, [GoogleApiException::UNAVAILABLE, GoogleApiException::RATE_LIMITED], true)) {
                throw $e;
            }

            report($e);
        } catch (\Throwable $e) {
            Log::warning('Google Calendar sync failed', [
                'user_id' => $this->user->id,
                'error' => $e->getMessage(),
            ]);
            report($e);
        }
    }

    /** Retries are exhausted; the next scheduled run (every 15 minutes) tries again. */
    public function failed(\Throwable $e): void
    {
        Log::warning('Google Calendar sync gave up after retries', [
            'user_id' => $this->user->id,
            'error' => $e->getMessage(),
        ]);
    }
}
