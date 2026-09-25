<?php

namespace App\Jobs;

use App\Models\AppNotification;
use App\Services\EmailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Emails one in-app notification to its recipient. Queued so the CRM round trip
 * never slows down the request that triggered the notification.
 */
class SendNotificationEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    public int $timeout = 60;

    public function __construct(public AppNotification $notification) {}

    public function handle(EmailService $email): void
    {
        $notification = $this->notification->loadMissing('user');
        $user = $notification->user;

        if (! $user || ! $user->email) {
            return;
        }

        if (! self::wantsEmail($user->notification_preferences, $notification->type)) {
            Log::info('Notification email skipped by preference', [
                'user_id' => $user->id,
                'type' => $notification->type,
            ]);

            return;
        }

        $email->sendToUser($user, $notification->title, [
            'title' => $notification->title,
            'body' => $notification->body,
            'action_url' => $notification->action_url,
            'action_label' => self::actionLabel($notification->type),
        ]);
    }

    /**
     * Honour the switches a user already has in their settings. Types with no
     * matching switch (messages, forum activity, verification) always send.
     */
    public static function wantsEmail(?array $preferences, string $type): bool
    {
        $key = match (true) {
            str_starts_with($type, 'lecture.') => 'email_summaries',
            str_starts_with($type, 'booking.'), str_starts_with($type, 'session.') => 'email_sessions',
            default => null,
        };

        if ($key === null) {
            return true;
        }

        $preferences ??= [];

        return (bool) ($preferences[$key] ?? true);
    }

    private static function actionLabel(string $type): string
    {
        return match (true) {
            $type === 'lecture.ready' => 'Read the summary',
            str_starts_with($type, 'lecture.') => 'Open my recordings',
            str_starts_with($type, 'booking.'), str_starts_with($type, 'session.') => 'View the session',
            $type === 'message.received' => 'Reply',
            str_starts_with($type, 'forum.') => 'View the discussion',
            str_starts_with($type, 'mentor.') => 'Open my profile',
            default => 'Open Talimi',
        };
    }
}
