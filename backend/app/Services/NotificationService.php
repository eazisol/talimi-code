<?php

namespace App\Services;

use App\Events\AppNotificationCreated;
use App\Jobs\SendNotificationEmailJob;
use App\Models\AppNotification;
use App\Models\ConversationMessage;
use App\Models\ForumReply;
use App\Models\ForumThread;
use App\Models\Lecture;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\Summary;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    public function create(
        User|int $user,
        string $type,
        string $title,
        ?string $body = null,
        ?string $actionUrl = null,
        array $data = [],
        User|int|null $actor = null,
        bool $sendEmail = true,
    ): ?AppNotification {
        $userId = $user instanceof User ? $user->id : $user;
        $actorId = $actor instanceof User ? $actor->id : $actor;

        try {
            $notification = AppNotification::create([
                'user_id' => $userId,
                'actor_id' => $actorId,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'action_url' => $actionUrl,
                'data' => $data,
            ]);

            // Realtime delivery is best-effort: the notification is already stored
            // and emailed. If Reverb is down, say so once per event without a
            // stack trace, so the log stays readable.
            try {
                broadcast(new AppNotificationCreated($notification));
            } catch (\Throwable $e) {
                Log::warning('Could not broadcast notification (is the Reverb websocket server running?)', [
                    'notification_id' => $notification->id,
                    'error' => $e->getMessage(),
                ]);
            }

            // Email is optional (e.g. planner reminders are in-app only for Batch 9).
            // Isolated so a mail problem can never fail the interaction that produced it.
            if ($sendEmail) {
                try {
                    $this->deliverEmail($notification);
                } catch (\Throwable $e) {
                    Log::warning('Could not send notification email', [
                        'notification_id' => $notification->id,
                        'error' => $e->getMessage(),
                    ]);
                    report($e);
                }
            }

            return $notification;
        } catch (\Throwable $e) {
            Log::warning('Could not create notification', [
                'user_id' => $userId,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
            report($e);

            return null;
        }
    }

    /**
     * Email delivery has to work whether or not a queue worker is running, and
     * `create()` is called from web requests, queued jobs and console commands
     * alike:
     *
     *  - a real queue, only when explicitly enabled (retries, needs a worker);
     *  - after the response in a web request, so the CRM call costs no latency;
     *  - inline everywhere else — a worker never fires terminating callbacks,
     *    so "after response" would strand summary emails inside ProcessLectureJob.
     */
    private function deliverEmail(AppNotification $notification): void
    {
        if (config('services.talimi_email.queue')) {
            SendNotificationEmailJob::dispatch($notification);

            return;
        }

        if ($this->runningInConsole()) {
            SendNotificationEmailJob::dispatchSync($notification);

            return;
        }

        SendNotificationEmailJob::dispatchAfterResponse($notification);
    }

    /** Seam so both delivery paths stay testable — PHPUnit itself runs in console. */
    protected function runningInConsole(): bool
    {
        return app()->runningInConsole();
    }

    public function messageReceived(ConversationMessage $message): void
    {
        $message->loadMissing(['conversation', 'sender']);
        $conversation = $message->conversation;
        if (! $conversation) {
            return;
        }

        $recipientId = $conversation->student_id === $message->sender_id
            ? $conversation->mentor_id
            : $conversation->student_id;

        if ($recipientId === $message->sender_id) {
            return;
        }

        $recipient = User::find($recipientId);
        if (! $recipient) {
            return;
        }

        $actionUrl = $recipient->role === 'mentor'
            ? '/mentor/messages?c='.$conversation->id
            : '/messages?c='.$conversation->id;

        $this->create(
            $recipient,
            'message.received',
            'New message',
            ($message->sender?->name ?? 'Someone').' sent you a message.',
            $actionUrl,
            [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'sender_id' => $message->sender_id,
            ],
            $message->sender,
        );
    }

    /** A provider sent the student a booking offer or a payment request inside the conversation. */
    public function chatOfferReceived(\App\Models\ChatOffer $offer): void
    {
        $booking = $offer->kind === \App\Models\ChatOffer::KIND_BOOKING;
        $this->create(
            $offer->recipient_id,
            $booking ? 'offer.booking' : 'offer.payment',
            $booking ? 'New booking offer' : 'New payment request',
            ($offer->creator?->name ?? 'A provider').($booking ? ' sent you a booking offer.' : ' sent you a payment request.'),
            '/messages?c='.$offer->conversation_id,
            ['offer_id' => $offer->id, 'conversation_id' => $offer->conversation_id, 'kind' => $offer->kind],
            $offer->creator,
        );
    }

    /** The student answered an offer (to the provider), or the provider withdrew it (to the student). */
    public function chatOfferResponded(\App\Models\ChatOffer $offer, string $action): void
    {
        $toStudent = $action === 'cancelled';
        $recipientId = $toStudent ? $offer->recipient_id : $offer->created_by;
        $actor = $toStudent ? $offer->creator : $offer->recipient;
        $kind = $offer->kind === \App\Models\ChatOffer::KIND_BOOKING ? 'booking offer' : 'payment request';
        $url = $toStudent ? '/messages?c='.$offer->conversation_id : '/mentor/messages?c='.$offer->conversation_id;

        $this->create(
            $recipientId,
            'offer.'.$action,
            'Offer '.$action,
            ($actor?->name ?? 'Someone').' '.$action.' your '.$kind.'.',
            $url,
            ['offer_id' => $offer->id, 'conversation_id' => $offer->conversation_id, 'action' => $action],
            $actor,
        );
    }

    public function bookingRequested(MentorSession $session): void
    {
        $session->loadMissing(['student', 'mentor']);
        $this->create(
            $session->mentor_id,
            'booking.requested',
            'New booking request',
            ($session->student?->name ?? 'A student').' requested a '.$this->sessionTypeLabel($session).' session.',
            '/mentor/sessions',
            [
                'session_id' => $session->id,
                'student_id' => $session->student_id,
                'scheduled_at' => $session->scheduled_at?->toIso8601String(),
            ],
            $session->student,
        );
    }

    public function sessionUpdated(MentorSession $session, string $action, User $actor): void
    {
        $session->loadMissing(['student', 'mentor']);
        $recipientId = $actor->id === $session->student_id ? $session->mentor_id : $session->student_id;

        if ($recipientId === $actor->id) {
            return;
        }

        [$type, $title, $body] = match ($action) {
            'accept' => [
                'booking.accepted',
                'Booking accepted',
                ($session->mentor?->name ?? 'Your provider').' accepted your session request.',
            ],
            'decline' => [
                'booking.declined',
                'Booking declined',
                ($session->mentor?->name ?? 'Your provider').' declined your session request.',
            ],
            'complete' => [
                'session.completed',
                'Session completed',
                ($session->mentor?->name ?? 'Your provider').' marked your session as complete.',
            ],
            default => [
                'session.cancelled',
                'Session cancelled',
                ($actor->name ?? 'Someone').' cancelled a session.',
            ],
        };

        $recipient = User::find($recipientId);
        $actionUrl = $recipient?->role === 'mentor' ? '/mentor/sessions' : '/sessions';

        $this->create(
            $recipientId,
            $type,
            $title,
            $body,
            $actionUrl,
            [
                'session_id' => $session->id,
                'status' => $session->status,
                'scheduled_at' => $session->scheduled_at?->toIso8601String(),
            ],
            $actor,
        );
    }

    public function lectureUploaded(Lecture $lecture): void
    {
        $this->create(
            $lecture->user_id,
            'lecture.uploaded',
            'Recording uploaded',
            'Your recording was uploaded and queued for processing.',
            '/record',
            ['lecture_id' => $lecture->id],
        );
    }

    public function lectureReady(Lecture $lecture, Summary $summary): void
    {
        $this->create(
            $lecture->user_id,
            'lecture.ready',
            'Summary ready',
            'Your recording has been summarized.',
            '/summaries/'.$summary->id,
            [
                'lecture_id' => $lecture->id,
                'summary_id' => $summary->id,
            ],
        );
    }

    public function lectureFailed(Lecture $lecture): void
    {
        $this->create(
            $lecture->user_id,
            'lecture.failed',
            'Recording failed',
            $lecture->safeFailureReason() ?: 'Talimi could not process this recording.',
            '/record',
            ['lecture_id' => $lecture->id],
        );
    }

    /** A reply landed on a discussion the recipient started. */
    public function forumReplied(ForumReply $reply): void
    {
        $reply->loadMissing(['thread.user', 'user']);
        $thread = $reply->thread;

        if (! $thread || $thread->user_id === $reply->user_id) {
            return;
        }

        $this->create(
            $thread->user_id,
            'forum.replied',
            'New reply on your discussion',
            ($reply->user?->name ?? 'Someone').' replied to "'.$thread->title.'".',
            '/community?thread='.$thread->id,
            [
                'thread_id' => $thread->id,
                'reply_id' => $reply->id,
                'category' => $thread->category,
            ],
            $reply->user,
        );
    }

    /** Someone upvoted or liked the recipient's discussion. */
    public function forumReacted(ForumThread $thread, string $type, User $actor): void
    {
        $thread->loadMissing('user');

        if ($thread->user_id === $actor->id || ! in_array($type, ['upvote', 'like'], true)) {
            return;
        }

        $verb = $type === 'upvote' ? 'upvoted' : 'liked';

        $this->create(
            $thread->user_id,
            'forum.'.$type,
            'Your discussion was '.$verb,
            ($actor->name ?? 'Someone').' '.$verb.' "'.$thread->title.'".',
            '/community?thread='.$thread->id,
            [
                'thread_id' => $thread->id,
                'reaction' => $type,
            ],
            $actor,
        );
    }

    /** An admin approved or rejected a mentor's verification. */
    public function mentorVerificationUpdated(MentorProfile $profile, string $status, User $actor): void
    {
        $profile->loadMissing('user');

        if (! $profile->user_id) {
            return;
        }

        [$type, $title, $body] = $status === 'approved'
            ? [
                'mentor.approved',
                'You are verified',
                'Your provider profile was approved — students can now find and book you.',
            ]
            : [
                'mentor.rejected',
                'Verification needs changes',
                $profile->rejection_reason
                    ? 'Your provider profile was not approved: '.$profile->rejection_reason
                    : 'Your provider profile was not approved.',
            ];

        $this->create(
            $profile->user_id,
            $type,
            $title,
            $body,
            '/mentor/profile',
            [
                'mentor_profile_id' => $profile->id,
                'verification_status' => $status,
            ],
            $actor,
        );
    }

    private function sessionTypeLabel(MentorSession $session): string
    {
        return $session->type === 'zoom' ? 'video' : 'chat';
    }

    /**
     * A moderator hid or removed the recipient's forum content, or banned them
     * because of it. Only the content's author is told — never the reporter.
     */
    public function forumModerationAction(User $author, string $action, string $targetType, ?string $title, ?string $reason): void
    {
        $noun = $targetType === 'reply' ? 'reply' : 'discussion';
        $label = $title ? ' "'.$title.'"' : '';

        [$type, $heading, $body] = match ($action) {
            'ban' => [
                'forum.banned',
                'Your account was suspended',
                'A moderator removed your '.$noun.$label.' for breaking the community guidelines, and your account has been suspended.',
            ],
            'delete' => [
                'forum.removed',
                'Your '.$noun.' was removed',
                'A moderator removed your '.$noun.$label.' for breaking the community guidelines.',
            ],
            default => [
                'forum.hidden',
                'Your '.$noun.' was hidden',
                'A moderator hid your '.$noun.$label.' from the community.',
            ],
        };

        $reasonLabel = match ($reason) {
            'spam' => 'spam or misleading content',
            'harassment' => 'harassment or bullying',
            'hate' => 'hate speech',
            'misinformation' => 'misinformation',
            'inappropriate' => 'inappropriate content',
            null, '' => null,
            default => $reason,
        };

        if ($reasonLabel && $reason !== 'other') {
            $body .= ' Reason: '.$reasonLabel.'.';
        }

        $this->create(
            $author,
            $type,
            $heading,
            $body,
            $action === 'ban' ? null : '/community',
            [
                'action' => $action,
                'target_type' => $targetType,
                'title' => $title,
                'reason' => $reason,
            ],
        );
    }

    /** QA B-38: the person is told when an administrator signs in as them (support access), so it never happens silently. */
    public function supportAccessStarted(User $user, ?string $reason = null): void
    {
        $this->create(
            $user,
            'account.support_access',
            'Talimi support accessed your account',
            $reason ? 'Reason given: '.$reason : 'A Talimi administrator signed in to your account to help with a request. You can see these events in your security log.',
            '/profile/settings',
            [],
            null,
            false,
        );
    }

    /** An admin switched on the mentor's provider plan: they can now be booked. */
    public function providerPlanActivated(User $user, ?User $actor = null): void
    {
        $this->create(
            $user,
            'provider.plan_activated',
            'Your provider plan is active',
            'Your provider plan has been activated. Set your availability and students can start booking you.',
            '/mentor/settings',
            ['provider_plan_active' => true],
            $actor,
        );
    }
}
