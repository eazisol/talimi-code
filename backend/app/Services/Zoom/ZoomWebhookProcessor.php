<?php

namespace App\Services\Zoom;

use App\Jobs\SyncSessionToCalendarJob;
use App\Models\User;
use App\Models\ZoomMeeting;
use App\Models\ZoomWebhookEvent;
use App\Services\NotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Applies one stored, signature-verified Zoom event to Talimi. Every handler is idempotent and monotonic:
 *  - a duplicate or late event never moves a finished meeting backwards;
 *  - events that arrive out of order (participant events after "ended") are re-evaluated;
 *  - a meeting is COMPLETED only when it was really held: the host joined, at least one other person joined and it ran for a
 *    minimum time. Otherwise it is closed as "not held" and the booking is NOT completed (no wrongly completed unattended meeting).
 */
class ZoomWebhookProcessor
{
    public const MIN_HELD_SECONDS = 120;
    public const NOT_HELD = 'Not held: the host and the other participant did not both attend.';

    public function __construct(private readonly NotificationService $notifications)
    {
    }

    /** @return 'processed'|'ignored' */
    public function process(ZoomWebhookEvent $event): string
    {
        if (str_starts_with($event->event, 'recording.')) {
            return app(ZoomRecordingProcessor::class)->process($event);
        }
        $meeting = $event->zoom_meeting_id ? ZoomMeeting::where('zoom_meeting_id', $event->zoom_meeting_id)->first() : null;
        if (! $meeting) {
            return 'ignored'; // a meeting Talimi did not create (the Zoom account may host others)
        }
        $object = (array) ($event->payload['object'] ?? []);

        return DB::transaction(function () use ($event, $meeting, $object) {
            $meeting = ZoomMeeting::whereKey($meeting->id)->lockForUpdate()->first();
            $at = $event->event_ts ? CarbonImmutable::createFromTimestampMsUTC($event->event_ts) : now();

            match ($event->event) {
                'meeting.started' => $this->started($meeting, $object, $at),
                'meeting.participant_joined' => $this->joined($meeting, (array) ($object['participant'] ?? []), $at),
                'meeting.participant_left' => $this->left($meeting, (array) ($object['participant'] ?? []), $at),
                'meeting.ended' => $this->ended($meeting, $object, $at),
                'meeting.deleted' => $this->deleted($meeting),
                default => null,
            };

            return in_array($event->event, ['meeting.started', 'meeting.participant_joined', 'meeting.participant_left', 'meeting.ended', 'meeting.deleted'], true) ? 'processed' : 'ignored';
        });
    }

    private function started(ZoomMeeting $meeting, array $object, CarbonImmutable $at): void
    {
        $meeting->started_at ??= isset($object['start_time']) ? CarbonImmutable::parse($object['start_time']) : $at;
        if (! empty($object['uuid'])) {
            $meeting->zoom_uuid = (string) $object['uuid'];
        }
        $moved = in_array($meeting->status, ['scheduled', 'ready'], true);
        if ($moved) {
            $meeting->status = 'in_progress';
        }
        $meeting->save();
        if ($moved) {
            $this->timeline($meeting, 'started');
            $this->notifyStarted($meeting);
        }
        $this->finalize($meeting);
    }

    private function joined(ZoomMeeting $meeting, array $p, CarbonImmutable $at): void
    {
        $key = (string) ($p['participant_uuid'] ?? $p['user_id'] ?? $p['id'] ?? $p['user_name'] ?? '');
        if ($key === '') {
            return;
        }
        $isHost = $meeting->zoom_host_id !== null && (string) ($p['user_id'] ?? '') === $meeting->zoom_host_id;
        $row = DB::table('zoom_meeting_participants')->where('zoom_meeting_id', $meeting->id)->where('participant_key', mb_substr($key, 0, 120))->first();
        $joined = isset($p['join_time']) ? CarbonImmutable::parse($p['join_time']) : $at;
        if ($row) {
            DB::table('zoom_meeting_participants')->where('id', $row->id)->update(['is_host' => $row->is_host || $isHost, 'joined_at' => $row->joined_at ?? $joined, 'left_at' => null, 'updated_at' => now()]);
        } else {
            DB::table('zoom_meeting_participants')->insert(['zoom_meeting_id' => $meeting->id, 'participant_key' => mb_substr($key, 0, 120), 'is_host' => $isHost, 'joined_at' => $joined, 'created_at' => now(), 'updated_at' => now()]);
        }
        if (in_array($meeting->status, ['scheduled', 'ready'], true)) {
            $meeting->update(['status' => 'in_progress', 'started_at' => $meeting->started_at ?? $joined]);
            $this->timeline($meeting, 'started');
            $this->notifyStarted($meeting);
        }
        $this->finalize($meeting);
    }

    private function left(ZoomMeeting $meeting, array $p, CarbonImmutable $at): void
    {
        $key = (string) ($p['participant_uuid'] ?? $p['user_id'] ?? $p['id'] ?? $p['user_name'] ?? '');
        if ($key === '') {
            return;
        }
        DB::table('zoom_meeting_participants')->where('zoom_meeting_id', $meeting->id)->where('participant_key', mb_substr($key, 0, 120))
            ->update(['left_at' => isset($p['leave_time']) ? CarbonImmutable::parse($p['leave_time']) : $at, 'updated_at' => now()]);
    }

    private function ended(ZoomMeeting $meeting, array $object, CarbonImmutable $at): void
    {
        $meeting->ended_at ??= isset($object['end_time']) ? CarbonImmutable::parse($object['end_time']) : $at;
        if (in_array($meeting->recording_status, ['consented', 'recording'], true)) {
            $meeting->recording_status = 'processing'; // Zoom is preparing the cloud recording
        }
        $meeting->save();
        $this->finalize($meeting);
    }

    private function deleted(ZoomMeeting $meeting): void
    {
        if (in_array($meeting->status, ['scheduled', 'ready'], true)) {
            $meeting->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'Deleted in Zoom']);
            $this->timeline($meeting, 'cancelled', ['source' => 'zoom']);
            foreach ([$meeting->provider, $meeting->student] as $user) {
                $this->notify($user, $meeting, 'meeting.cancelled', 'Video meeting cancelled', 'The video meeting is no longer available.');
            }
        }
    }

    /** Decides completed vs not held once Zoom reported the end; safe to run again when a late event arrives. */
    private function finalize(ZoomMeeting $meeting): void
    {
        if (! $meeting->ended_at) {
            return;
        }
        $notHeld = $meeting->status === 'cancelled' && $meeting->cancel_reason === self::NOT_HELD;
        if (! in_array($meeting->status, ['in_progress', 'scheduled', 'ready'], true) && ! $notHeld) {
            return; // completed, user-cancelled, failed, declined: final
        }
        $people = DB::table('zoom_meeting_participants')->where('zoom_meeting_id', $meeting->id)->get();
        $hostJoined = $people->contains(fn ($p) => (bool) $p->is_host);
        $otherJoined = $people->contains(fn ($p) => ! $p->is_host);
        $startedAt = $meeting->started_at ?? $people->min('joined_at');
        $ran = $startedAt ? CarbonImmutable::parse($startedAt)->diffInSeconds($meeting->ended_at, false) : 0;

        if ($hostJoined && $otherJoined && $ran >= self::MIN_HELD_SECONDS) {
            $meeting->update(['status' => 'completed', 'cancel_reason' => null, 'cancelled_at' => null]);
            $this->timeline($meeting, 'ended');
            $this->completeSession($meeting);

            return;
        }
        if (! $notHeld) {
            $meeting->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => self::NOT_HELD]);
            $this->timeline($meeting, 'not_held');
        }
    }

    /** The booking is completed by a really-held meeting, under the same rule as a manual completion: not before its start. */
    private function completeSession(ZoomMeeting $meeting): void
    {
        $session = $meeting->session;
        if (! $session || $session->status !== 'upcoming' || ($session->scheduled_at && $session->scheduled_at->isFuture() && $session->scheduled_at->diffInMinutes(now()) > 15)) {
            return;
        }
        $session->update(['status' => 'completed', 'completed_at' => now()]);
        $provider = User::find($meeting->provider_id);
        if ($provider) {
            $this->notifications->sessionUpdated($session->fresh()->load(['mentor', 'student', 'mentorProfile']), 'complete', $provider);
        }
        SyncSessionToCalendarJob::dispatch($session->fresh());
        app(ZoomMeetingService::class)->event($meeting, null, 'session_completed', ['session' => $session->id]);
        $this->promptRatings($meeting);
    }

    /**
     * Both sides are asked to rate a really-held, booked meeting. The ratings themselves are the EXISTING session ratings (student -> provider
     * review, provider -> student rating, private complaints): the completed booking makes them appear in the existing "pending ratings" lists, so
     * nothing is duplicated and the existing privacy rules apply. A chat-only meeting without a booking has no session to rate.
     */
    private function promptRatings(ZoomMeeting $meeting): void
    {
        if ($meeting->rating_prompted_at) {
            return;
        }
        $meeting->update(['rating_prompted_at' => now()]);
        foreach ([[$meeting->student, '/dashboard', 'Please rate your provider.'], [$meeting->provider, '/mentor', 'Please rate your student.']] as [$user, $url, $body]) {
            if ($user) {
                $this->notifications->create($user, 'meeting.rate_prompt', 'How was your video meeting?', $body, $url, ['conversation_id' => $meeting->conversation_id, 'meeting' => $meeting->public_id, 'session_id' => $meeting->mentor_session_id]);
            }
        }
    }

    private function notifyStarted(ZoomMeeting $meeting): void
    {
        $this->notify($meeting->student, $meeting, 'meeting.started', 'Video meeting started', 'Your video meeting has started. Join from the chat.');
    }

    private function notify(?User $user, ZoomMeeting $meeting, string $type, string $title, string $body): void
    {
        if (! $user) {
            return;
        }
        $url = ($user->role === 'mentor' ? '/mentor/messages?c=' : '/messages?c=').$meeting->conversation_id;
        $this->notifications->create($user, $type, $title, $body, $url, ['conversation_id' => $meeting->conversation_id, 'meeting' => $meeting->public_id]);
    }

    private function timeline(ZoomMeeting $meeting, string $type, array $meta = []): void
    {
        app(ZoomMeetingService::class)->event($meeting, null, $type, $meta);
    }
}
