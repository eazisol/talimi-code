<?php

namespace App\Jobs;

use App\Models\MentorSession;
use App\Services\GoogleCalendarService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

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
        $calendar->syncSession($this->session);
    }
}
