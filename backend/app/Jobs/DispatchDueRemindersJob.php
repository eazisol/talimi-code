<?php

namespace App\Jobs;

use App\Models\StudentReminder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Batch 9 / G5 — finds due in-app reminders and delivers each via NotificationService.
 */
class DispatchDueRemindersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public function handle(): void
    {
        StudentReminder::query()
            ->whereNull('sent_at')
            ->where('channel', StudentReminder::CHANNEL_IN_APP)
            ->where('remind_at', '<=', now())
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->each(function (StudentReminder $reminder) {
                try {
                    SendReminderNotificationJob::dispatchSync($reminder);
                } catch (\Throwable $e) {
                    Log::warning('Reminder dispatch failed', [
                        'reminder_id' => $reminder->id,
                        'error' => $e->getMessage(),
                    ]);
                    report($e);
                }
            });
    }
}
