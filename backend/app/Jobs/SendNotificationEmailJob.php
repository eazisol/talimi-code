<?php

namespace App\Jobs;

use App\Exceptions\EmailDeliveryException;
use App\Models\AppNotification;
use App\Services\EmailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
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

        if (! self::categoryEnabled($notification->type)) {
            Log::info('Notification email skipped: category turned off in Platform Settings', ['type' => $notification->type]);

            return;
        }

        if (! self::wantsEmail($user->notification_preferences, $notification->type)) {
            Log::info('Notification email skipped by preference', [
                'user_id' => $user->id,
                'type' => $notification->type,
            ]);

            return;
        }

        try {
            $email->sendToUser($user, $notification->title, [
                'title' => $notification->title,
                'body' => $notification->body,
                'action_url' => $notification->action_url,
                'action_label' => self::actionLabel($notification->type),
            ], throwOnFailure: $this->runsOnRealQueue());
        } catch (EmailDeliveryException $e) {
            if (! $e->retryable) {
                // A 4xx other than throttling will not change on retry.
                $this->fail($e);

                return;
            }

            // Rethrown so the queue retries it ($tries / $backoff above).
            throw $e;
        }
    }

    /**
     * Only a worker-processed job may throw. dispatchSync / dispatchAfterResponse
     * run inside (or right after) a user request, which must never see a CRM outage,
     * and a direct handle() call has no queue job attached at all.
     */
    private function runsOnRealQueue(): bool
    {
        return $this->job !== null && ! $this->job instanceof SyncJob;
    }

    /**
     * Honour the switches a user already has in their settings. Types with no
     * matching switch (messages, forum activity, verification) always send.
     */
    /** Platform-wide switch (Admin > Platform Settings > communication.email_categories). */
    public static function categoryEnabled(string $type): bool
    {
        $category = match (true) {
            str_starts_with($type, 'lecture.') => 'summaries',
            str_starts_with($type, 'booking.'), str_starts_with($type, 'session.'), str_starts_with($type, 'meeting.') => 'sessions',
            str_starts_with($type, 'message.'), str_starts_with($type, 'offer.') => 'messages',
            str_starts_with($type, 'forum.') => 'community',
            default => 'account',
        };

        return in_array($category, (array) config('platform.communication.email_categories', []), true);
    }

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
