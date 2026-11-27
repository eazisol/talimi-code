<?php

namespace App\Services;

use App\Jobs\SendReminderNotificationJob;
use App\Models\StudentReminder;
use App\Models\UserAssistantPreference;
use Illuminate\Support\Facades\Log;

/**
 * Delivers a student's own due reminders while they use the app.
 *
 * The scheduled DispatchDueRemindersJob is the normal path, but it only runs when the
 * scheduler is enabled (it is off on staging until approved). Without a fallback a reminder
 * would simply never fire. This runs the same delivery job for ONE user, bounded, at the moment
 * the app asks for notifications or reminders, so reminders work with or without the scheduler.
 * SendReminderNotificationJob re-checks under a row lock, so the scheduler and this path can
 * never double-send.
 */
class ReminderDelivery
{
    private const MAX_PER_CALL = 20;

    public function deliverDueFor(int $userId): int
    {
        $optedOut = UserAssistantPreference::query()
            ->where('user_id', $userId)
            ->where('reminders_enabled', false)
            ->exists();

        if ($optedOut) {
            return 0;
        }

        $due = StudentReminder::query()
            ->where('user_id', $userId)
            ->whereNull('sent_at')
            ->where('channel', StudentReminder::CHANNEL_IN_APP)
            ->where('remind_at', '<=', now())
            ->orderBy('remind_at')
            ->limit(self::MAX_PER_CALL)
            ->get();

        $delivered = 0;
        foreach ($due as $reminder) {
            try {
                SendReminderNotificationJob::dispatchSync($reminder);
                $delivered++;
            } catch (\Throwable $e) {
                // A failing reminder must never break the notifications request that triggered it.
                Log::warning('Lazy reminder delivery failed', ['reminder_id' => $reminder->id, 'error' => $e->getMessage()]);
            }
        }

        return $delivered;
    }
}
