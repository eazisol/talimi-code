<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Heartbeat (QA B-41): proves the Scheduler is running so Admin can show a real status instead of "unknown".
// Registering it does not start the Scheduler; that stays an owner decision on the server.
Schedule::call(fn () => \Illuminate\Support\Facades\Cache::put('scheduler.heartbeat', now()->timestamp, 3600))
    ->name('scheduler-heartbeat')->everyMinute();

// Keep connected calendars in step both ways: pushes bookings and new local
// events, and pulls back edits and deletions made in Google. Each run only
// sends what actually changed, so a short interval stays cheap.
Schedule::command('calendar:sync')->everyFifteenMinutes()->withoutOverlapping();

// Chunked uploads that were opened but never completed leave their parts on disk;
// nothing else deletes them.
Schedule::command('lectures:prune-uploads')->hourly()->withoutOverlapping();

// Workers that die mid-pipeline leave lectures in Transcribing/Summarizing until
// the heartbeat window expires. Re-queue those via LectureRetry (Queued + job
// dispatch); claimLectureForProcessing still serialises the actual work.
// withoutOverlapping avoids two recover runs double-dispatching the same rows.
// This does not start queue workers (including on Windows).
Schedule::command('lectures:recover-stalled')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Batch 9 / G5 — due planner reminders → in-app NotificationService (channel in_app only).
Schedule::job(new \App\Jobs\DispatchDueRemindersJob)
    ->everyMinute()
    ->withoutOverlapping();

// Zoom video meeting reminders (24 h and 15 min before). Registering this does not start the Scheduler.
Schedule::job(new \App\Jobs\DispatchZoomMeetingRemindersJob)
    ->everyMinute()
    ->withoutOverlapping();
