<?php

namespace App\Jobs;

use App\Exceptions\GoogleApiException;
use App\Models\MentorSession;
use App\Services\GoogleCalendarService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mirrors one booking onto the calendars of both participants after it is
 * created, accepted, declined or cancelled. Queued so booking stays fast.
 */
class SyncSessionToCalendarJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    public int $timeout = 120;

    public function __construct(public MentorSession $session) {}

    public function handle(GoogleCalendarService $calendar): void
    {
        try {
            $calendar->syncSession($this->session);
        } catch (GoogleApiException $e) {
            // On the sync connection there is no retry, and the booking request that
            // dispatched this must not fail because Google was briefly down. The
            // scheduled calendar:sync reconciles it.
            if ($this->job && $this->job->getConnectionName() === 'sync') {
                Log::warning('Booking calendar sync deferred to the scheduler', [
                    'session_id' => $this->session->id,
                    'reason' => $e->reason,
                ]);

                return;
            }

            throw $e;
        }
    }

    /** Retries are exhausted; the periodic calendar:sync will still reconcile this booking. */
    public function failed(Throwable $e): void
    {
        Log::warning('Booking calendar sync gave up after retries', [
            'session_id' => $this->session->id,
            'error' => $e->getMessage(),
        ]);
    }
}
