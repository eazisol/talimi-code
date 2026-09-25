<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Keep connected calendars in step both ways: pushes bookings and new local
// events, and pulls back edits and deletions made in Google. Each run only
// sends what actually changed, so a short interval stays cheap.
Schedule::command('calendar:sync')->everyFifteenMinutes()->withoutOverlapping();

// Chunked uploads that were opened but never completed leave their parts on disk;
// nothing else deletes them.
Schedule::command('lectures:prune-uploads')->hourly()->withoutOverlapping();
