<?php

namespace App\Jobs;

use App\Models\StudentReminder;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Delivers one due reminder as an in-app notification and marks it sent.
 */
class SendReminderNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public StudentReminder $reminder) {}

    public function handle(NotificationService $notifications): void
    {
        $reminder = $this->reminder->fresh();
        if (! $reminder || $reminder->sent_at !== null) {
            return;
        }

        if ($reminder->remind_at === null || $reminder->remind_at->gt(now())) {
            return;
        }

        DB::transaction(function () use ($reminder, $notifications) {
            // Re-check under lock so overlapping schedule runs do not double-send.
            $locked = StudentReminder::query()->whereKey($reminder->id)->lockForUpdate()->first();
            if (! $locked || $locked->sent_at !== null) {
                return;
            }

            // Notification body: show description if set, otherwise a generic prompt.
            $body = $locked->description
                ? trim($locked->description)
                : 'Reminder from your Talimi planner.';

            // Expose the friendly relation kind (not the full class name) in notification data.
            $relatedKind = match ($locked->related_type) {
                \App\Models\StudentAssignment::class => 'assignment',
                \App\Models\StudentGoal::class => 'goal',
                \App\Models\StudentExam::class => 'exam',
                \App\Models\StudentMilestone::class => 'milestone',
                default => null,
            };

            $notifications->create(
                $locked->user_id,
                'reminder.due',
                $locked->title,
                $body,
                '/planner',
                [
                    'reminder_id' => $locked->id,
                    'related_type' => $relatedKind,
                    'related_id' => $locked->related_id,
                ],
                null,
                sendEmail: false,
            );

            $locked->forceFill(['sent_at' => now()])->save();
        });
    }
}
