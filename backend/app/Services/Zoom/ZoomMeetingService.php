<?php

namespace App\Services\Zoom;

use App\Events\ConversationMessageSent;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\MentorSession;
use App\Models\User;
use App\Models\ZoomMeeting;
use App\Models\ZoomMeetingEvent;
use App\Services\NotificationService;
use App\Services\ProviderAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The one place a chat Zoom meeting is created, requested, approved, rescheduled, cancelled, joined or started.
 *
 *  - A real meeting is created through the Zoom REST API only; no link is ever made up. When Zoom is disabled or not configured
 *    every action refuses with ZOOM_NOT_CONFIGURED (an honest message), nothing is simulated.
 *  - The host start URL is fetched from Zoom at the moment the authorized host presses Start and is never stored, logged or put
 *    in a chat message. The join URL is stored encrypted and returned only by the authorized join endpoint.
 *  - Duplicates are prevented by an idempotency key, one live meeting per booking, one live instant meeting per chat, and a
 *    reservation of the Zoom host slot under a lock before Zoom is called (a host runs one meeting at a time).
 */
class ZoomMeetingService
{
    /** Minutes kept free around a meeting on the same Zoom host (clean-up and start-up time). */
    private const HOST_BUFFER_MINUTES = 5;
    private const MIN_DURATION = 15;

    public function __construct(private readonly NotificationService $notifications, private readonly ProviderAccess $access)
    {
    }

    public static function ready(): bool
    {
        return ZoomApi::isConfigured() && self::hosts() !== [];
    }

    /** @return array<int,string> */
    public static function hosts(): array
    {
        return array_values(array_filter(array_map(fn ($e) => strtolower(trim($e)), explode(',', (string) config('services.zoom.host_emails', '')))));
    }

    public function assertReady(): void
    {
        if (! self::ready()) {
            throw new HttpResponseException(response()->json([
                'message' => 'Video meetings are not available yet: Zoom has not been configured by the administrator.',
                'code' => 'ZOOM_NOT_CONFIGURED',
            ], 503));
        }
    }

    // ---------------------------------------------------------------- create

    /**
     * Provider creates a meeting in a chat: instant, scheduled, or for one of their accepted bookings.
     *
     * @param  array{mode?: string, scheduled_at?: ?string, duration_minutes?: ?int, topic?: ?string, session_id?: ?int, timezone?: ?string, idempotency_key?: ?string}  $in
     * @return array{meeting: ZoomMeeting, message: ?ConversationMessage, duplicate: bool}
     */
    public function create(User $actor, Conversation $conversation, array $in, ?ZoomMeeting $request = null): array
    {
        $this->assertProvider($actor, $conversation);
        $this->assertReady();

        $key = isset($in['idempotency_key']) ? substr((string) preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $in['idempotency_key']), 0, 64) : null;
        if ($key) {
            $existing = ZoomMeeting::where('conversation_id', $conversation->id)->where('idempotency_key', $key)->first();
            if ($existing) {
                return ['meeting' => $existing->load(['provider', 'student']), 'message' => null, 'duplicate' => true];
            }
        }

        $session = null;
        if (! empty($in['session_id'])) {
            $session = $this->eligibleSession($actor, $conversation, (int) $in['session_id']);
        }
        $instant = ($in['mode'] ?? 'scheduled') === 'instant' && ! $session;
        $max = max(self::MIN_DURATION, (int) config('services.zoom.max_duration_minutes', 60));

        if ($session) {
            $start = CarbonImmutable::instance($session->scheduled_at);
            $duration = (int) ($session->duration_minutes ?: 30);
            $tz = $this->zone($session->timezone);
            $topic = $in['topic'] ?? $session->topic;
        } elseif ($instant) {
            $start = CarbonImmutable::now();
            $duration = (int) ($in['duration_minutes'] ?? 30);
            $tz = $this->zone($in['timezone'] ?? null);
            $topic = $in['topic'] ?? null;
        } else {
            $start = $request?->scheduled_at ? CarbonImmutable::instance($request->scheduled_at) : (empty($in['scheduled_at']) ? null : CarbonImmutable::parse($in['scheduled_at']));
            if (! empty($in['scheduled_at'])) {
                $start = CarbonImmutable::parse($in['scheduled_at']);
            }
            if (! $start) {
                throw ValidationException::withMessages(['scheduled_at' => 'Choose when the meeting starts.']);
            }
            $duration = (int) ($in['duration_minutes'] ?? $request?->duration_minutes ?? 30);
            $tz = $this->zone($in['timezone'] ?? $request?->timezone);
            $topic = $in['topic'] ?? $request?->topic;
        }
        if (! $instant && ! $session && ($start->lessThan(now()->subMinutes(5)) || $start->greaterThan(now()->addYear()))) {
            throw ValidationException::withMessages(['scheduled_at' => 'The meeting must start now or later, within one year.']);
        }
        if ($duration < self::MIN_DURATION || $duration > $max) {
            throw ValidationException::withMessages(['duration_minutes' => 'A meeting lasts between '.self::MIN_DURATION." and {$max} minutes."]);
        }

        // One live meeting per booking and one live instant meeting per chat: a repeated click or a retry never creates a second.
        if ($session) {
            $dup = ZoomMeeting::where('mentor_session_id', $session->id)->whereIn('status', ZoomMeeting::LIVE)->first();
            if ($dup) {
                return ['meeting' => $dup->load(['provider', 'student']), 'message' => null, 'duplicate' => true];
            }
        }
        if ($instant) {
            $dup = ZoomMeeting::where('conversation_id', $conversation->id)->where('provider_id', $actor->id)->where('kind', 'instant')
                ->whereIn('status', ZoomMeeting::LIVE)->where('created_at', '>=', now()->subMinutes(30))->first();
            if ($dup) {
                return ['meeting' => $dup->load(['provider', 'student']), 'message' => null, 'duplicate' => true];
            }
        }

        $meeting = $this->reserve($actor, $conversation, $request, [
            'kind' => $instant ? 'instant' : 'scheduled', 'topic' => $topic, 'scheduled_at' => $start, 'duration_minutes' => $duration,
            'timezone' => $tz, 'idempotency_key' => $key, 'mentor_session_id' => $session?->id,
        ]);

        $this->materialize($meeting, $actor, $start, $duration, $tz, $instant);

        if ($session && $meeting->join_url) {
            $session->update(['meeting_url' => $meeting->join_url]);
            \App\Jobs\SyncSessionToCalendarJob::dispatch($session->fresh());
        }
        $message = $request ? null : $this->postCard($meeting, $actor);
        $this->event($meeting, $actor, 'created', ['kind' => $meeting->kind, 'session' => $session?->id]);
        $this->notify($meeting->student, $meeting, 'meeting.created', 'Video meeting', $actor->name.' scheduled a video meeting with you.', $actor);

        return ['meeting' => $meeting->fresh(['provider', 'student']), 'message' => $message, 'duplicate' => false];
    }

    /** Reserves a Zoom host for the window (under a lock) and stores the row before Zoom is called. */
    private function reserve(User $actor, Conversation $conversation, ?ZoomMeeting $request, array $attrs): ZoomMeeting
    {
        $lock = Cache::lock('zoom:host-allocation', 15);
        try {
            $lock->block(8);
        } catch (\Throwable) {
            throw new HttpResponseException(response()->json(['message' => 'The meeting service is busy, try again in a moment.', 'code' => 'ZOOM_BUSY'], 429));
        }
        try {
            $end = $attrs['scheduled_at']->copy()->addMinutes($attrs['duration_minutes']);
            $host = $this->pickHost($attrs['scheduled_at'], $end, $request?->id);
            if ($host === null) {
                throw new HttpResponseException(response()->json([
                    'message' => 'All Zoom hosts are busy at that time. Choose another time or ask the administrator to add a host.',
                    'code' => 'ZOOM_NO_HOST_AVAILABLE',
                ], 422));
            }
            $fields = array_merge($attrs, ['host_email' => $host, 'status' => 'scheduled', 'failure_reason' => null]);
            if ($request) {
                $request->update($fields);

                return $request;
            }

            return ZoomMeeting::create(array_merge($fields, [
                'public_id' => (string) Str::ulid(), 'conversation_id' => $conversation->id, 'provider_id' => $conversation->mentor_id,
                'student_id' => $conversation->student_id, 'created_by' => $actor->id,
            ]));
        } finally {
            $lock->release();
        }
    }

    private function pickHost(\Carbon\CarbonInterface $start, \Carbon\CarbonInterface $end, ?int $ignoreId = null): ?string
    {
        $from = $start->copy()->subMinutes(self::HOST_BUFFER_MINUTES);
        $to = $end->copy()->addMinutes(self::HOST_BUFFER_MINUTES);
        $busy = ZoomMeeting::whereIn('status', ZoomMeeting::LIVE)->whereNotNull('host_email')
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('scheduled_at', '<', $to)->where('scheduled_at', '>', $from->copy()->subHours(24))
            ->get()->filter(fn ($m) => $m->endsAt()->greaterThan($from))->pluck('host_email')->all();
        foreach (self::hosts() as $host) {
            if (! in_array($host, $busy, true)) {
                return $host;
            }
        }

        return null;
    }

    /** Calls Zoom for a reserved row; a failure frees the reservation and is reported honestly. */
    private function materialize(ZoomMeeting $meeting, User $actor, \Carbon\CarbonInterface $start, int $duration, string $tz, bool $instant): void
    {
        $api = ZoomApi::fromConfig();
        $created = null;
        try {
            $created = $api->createMeeting($meeting->host_email, $meeting->topic ?: 'Talimi meeting', $instant ? null : $start->copy()->utc()->format('Y-m-d\TH:i:s\Z'), $duration, $tz, [
                'auto_recording' => 'none', // recording is only ever started after consent; never by default
            ], $instant);
            if ($created['id'] === '' || ! str_starts_with($created['join_url'], 'https://')) {
                throw new ZoomApiException('Zoom returned no meeting.', 502, 'empty');
            }
            DB::transaction(fn () => $meeting->update([
                'zoom_meeting_id' => $created['id'], 'zoom_uuid' => $created['uuid'], 'zoom_host_id' => $created['host_id'], 'join_url' => $created['join_url'],
            ]));
        } catch (\Throwable $e) {
            // never leave a real Zoom meeting behind that Talimi cannot track
            if ($created && $created['id'] !== '') {
                try {
                    $api->deleteMeeting($created['id']);
                } catch (\Throwable) {
                }
            }
            $meeting->update(['status' => 'failed', 'failure_reason' => $e instanceof ZoomApiException ? mb_substr($e->reason ?: $e->getMessage(), 0, 180) : 'Zoom is unavailable.', 'idempotency_key' => null]);
            $this->event($meeting, $actor, 'failed', ['status' => $e instanceof ZoomApiException ? $e->status : 0]);
            report($e);
            $limited = $e instanceof ZoomApiException && $e->isRateLimited();
            throw new HttpResponseException(response()->json([
                'message' => $limited ? 'Zoom is receiving too many requests. Try again in a moment.' : 'The Zoom meeting could not be created. Nothing was sent to the student. Please try again.',
                'code' => $limited ? 'ZOOM_RATE_LIMITED' : 'ZOOM_UNAVAILABLE',
            ], $limited ? 429 : 502));
        }
    }

    // ---------------------------------------------------------------- student request

    /** @return array{meeting: ZoomMeeting, message: ?ConversationMessage, duplicate: bool} */
    public function request(User $student, Conversation $conversation, array $in): array
    {
        abort_unless($conversation->student_id === $student->id, 403, 'Only the student of this chat can request a meeting.');
        $this->assertCounterpartActive($student, $conversation);
        $this->assertReady();
        if (ZoomMeeting::where('conversation_id', $conversation->id)->where('status', 'requested')->exists()) {
            throw ValidationException::withMessages(['meeting' => 'You already have an open meeting request in this chat.']);
        }
        $start = empty($in['scheduled_at']) ? null : CarbonImmutable::parse($in['scheduled_at']);
        if ($start && $start->lessThan(now())) {
            throw ValidationException::withMessages(['scheduled_at' => 'Choose a time in the future.']);
        }
        $meeting = ZoomMeeting::create([
            'public_id' => (string) Str::ulid(), 'conversation_id' => $conversation->id, 'provider_id' => $conversation->mentor_id, 'student_id' => $student->id,
            'created_by' => $student->id, 'kind' => 'scheduled', 'status' => 'requested', 'topic' => $in['topic'] ?? null, 'scheduled_at' => $start,
            'duration_minutes' => (int) ($in['duration_minutes'] ?? 30), 'timezone' => $this->zone($in['timezone'] ?? null),
        ]);
        $message = $this->postCard($meeting, $student);
        $this->event($meeting, $student, 'requested');
        $this->notify($meeting->provider, $meeting, 'meeting.requested', 'Video meeting request', $student->name.' asked for a video meeting.', $student);

        return ['meeting' => $meeting->load(['provider', 'student']), 'message' => $message, 'duplicate' => false];
    }

    /** @return array{meeting: ZoomMeeting, message: ?ConversationMessage, duplicate: bool} */
    public function approve(User $provider, ZoomMeeting $meeting, array $in): array
    {
        $this->assertProviderOf($provider, $meeting);
        if ($meeting->status !== 'requested') {
            throw ValidationException::withMessages(['meeting' => 'This request was already answered.']);
        }
        $in += ['mode' => 'scheduled', 'scheduled_at' => $meeting->scheduled_at?->toIso8601String(), 'duration_minutes' => $meeting->duration_minutes, 'topic' => $meeting->topic];
        $result = $this->create($provider, $meeting->conversation, $in, $meeting);
        $this->event($meeting, $provider, 'request_approved');

        return $result;
    }

    public function decline(User $provider, ZoomMeeting $meeting, ?string $reason): ZoomMeeting
    {
        $this->assertProviderOf($provider, $meeting);
        if ($meeting->status !== 'requested') {
            throw ValidationException::withMessages(['meeting' => 'This request was already answered.']);
        }
        $meeting->update(['status' => 'declined', 'cancel_reason' => $reason ? mb_substr($reason, 0, 300) : null, 'cancelled_at' => now()]);
        $this->event($meeting, $provider, 'request_declined');
        $this->notify($meeting->student, $meeting, 'meeting.declined', 'Video meeting request declined', $provider->name.' could not accept your meeting request.', $provider);

        return $meeting->fresh(['provider', 'student']);
    }

    // ---------------------------------------------------------------- reschedule / cancel

    public function reschedule(User $provider, ZoomMeeting $meeting, string $newStart, ?int $duration): ZoomMeeting
    {
        $this->assertProviderOf($provider, $meeting);
        $this->assertReady();
        if (! in_array($meeting->status, ['scheduled', 'ready'], true) || $meeting->kind === 'instant' || ! $meeting->zoom_meeting_id) {
            throw ValidationException::withMessages(['meeting' => 'Only an upcoming scheduled meeting can be rescheduled.']);
        }
        if ($meeting->mentor_session_id) {
            throw ValidationException::withMessages(['meeting' => 'This meeting belongs to a booking: reschedule the booking instead.']);
        }
        $start = CarbonImmutable::parse($newStart);
        $max = max(self::MIN_DURATION, (int) config('services.zoom.max_duration_minutes', 60));
        $duration ??= $meeting->duration_minutes;
        if ($start->lessThan(now()) || $duration < self::MIN_DURATION || $duration > $max) {
            throw ValidationException::withMessages(['scheduled_at' => 'Choose a future time and a valid duration.']);
        }
        $lock = Cache::lock('zoom:host-allocation', 15);
        $lock->block(8);
        try {
            if ($this->hostFree($meeting, $start, $duration) === null) {
                throw new HttpResponseException(response()->json(['message' => 'The Zoom host is busy at the new time. Choose another time.', 'code' => 'ZOOM_NO_HOST_AVAILABLE'], 422));
            }
            try {
                ZoomApi::fromConfig()->updateMeeting($meeting->zoom_meeting_id, ['start_time' => $start->utc()->format('Y-m-d\TH:i:s\Z'), 'duration' => $duration, 'timezone' => $meeting->timezone]);
            } catch (ZoomApiException $e) {
                report($e);
                throw new HttpResponseException(response()->json(['message' => 'Zoom could not move the meeting. It was not changed.', 'code' => 'ZOOM_UNAVAILABLE'], 502));
            }
            $meeting->update(['scheduled_at' => $start, 'duration_minutes' => $duration]);
        } finally {
            $lock->release();
        }
        $this->event($meeting, $provider, 'rescheduled', ['to' => $start->toIso8601String()]);
        $this->postNotice($meeting, $provider, 'rescheduled');
        $this->notify($meeting->student, $meeting, 'meeting.rescheduled', 'Video meeting rescheduled', $provider->name.' moved your video meeting.', $provider);

        return $meeting->fresh(['provider', 'student']);
    }

    /** The meeting's own host when it is free for the new window (ignoring the meeting itself), else null. */
    private function hostFree(ZoomMeeting $meeting, \Carbon\CarbonInterface $start, int $duration): ?string
    {
        $from = $start->copy()->subMinutes(self::HOST_BUFFER_MINUTES);
        $to = $start->copy()->addMinutes($duration + self::HOST_BUFFER_MINUTES);
        $clash = ZoomMeeting::whereIn('status', ZoomMeeting::LIVE)->where('host_email', $meeting->host_email)->where('id', '!=', $meeting->id)
            ->where('scheduled_at', '<', $to)->where('scheduled_at', '>', $from->copy()->subHours(24))->get()
            ->contains(fn ($m) => $m->endsAt()->greaterThan($from));

        return $clash ? null : $meeting->host_email;
    }

    public function cancel(User $actor, ZoomMeeting $meeting, ?string $reason): ZoomMeeting
    {
        abort_unless($meeting->includes($actor->id), 403);
        if ($meeting->status === 'requested' && $actor->id === $meeting->student_id) {
            $meeting->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason ? mb_substr($reason, 0, 300) : null]);
            $this->event($meeting, $actor, 'request_cancelled');

            return $meeting->fresh(['provider', 'student']);
        }
        if (! in_array($meeting->status, ['scheduled', 'ready'], true)) {
            throw ValidationException::withMessages(['meeting' => 'This meeting can no longer be cancelled.']);
        }
        // Zoom first: if it fails the meeting stays as it was and the person is told. A 404 means it is already gone.
        if ($meeting->zoom_meeting_id) {
            try {
                ZoomApi::fromConfig()->deleteMeeting($meeting->zoom_meeting_id);
            } catch (\Throwable $e) {
                report($e);
                throw new HttpResponseException(response()->json(['message' => 'Zoom could not cancel the meeting right now. It was not changed.', 'code' => 'ZOOM_UNAVAILABLE'], 502));
            }
        }
        $meeting->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason ? mb_substr($reason, 0, 300) : null]);
        if ($meeting->mentor_session_id && ($s = $meeting->session) && $s->meeting_url === $meeting->join_url) {
            $s->update(['meeting_url' => null]);
            \App\Jobs\SyncSessionToCalendarJob::dispatch($s->fresh());
        }
        $this->event($meeting, $actor, 'cancelled');
        $this->postNotice($meeting, $actor, 'cancelled');
        $other = $actor->id === $meeting->provider_id ? $meeting->student : $meeting->provider;
        $this->notify($other, $meeting, 'meeting.cancelled', 'Video meeting cancelled', $actor->name.' cancelled the video meeting.', $actor);

        return $meeting->fresh(['provider', 'student']);
    }

    // ---------------------------------------------------------------- join / start

    /** The participant join link, only inside the join window and never for a finished or cancelled meeting. */
    public function joinUrl(User $actor, ZoomMeeting $meeting): string
    {
        abort_unless($meeting->includes($actor->id), 403);
        $this->assertCounterpartActive($actor, $meeting->conversation);
        $this->assertWindow($meeting);
        $this->event($meeting, $actor, 'join_requested');

        return (string) $meeting->join_url;
    }

    /** The host (provider) link: fetched from Zoom now, never stored, never returned to anybody else. */
    public function startUrl(User $actor, ZoomMeeting $meeting): string
    {
        abort_unless($meeting->provider_id === $actor->id, 403, 'Only the host can start the meeting.');
        $this->access->assertActive($actor);
        $this->assertReady();
        $this->assertWindow($meeting);
        try {
            $url = (string) (ZoomApi::fromConfig()->getMeeting((string) $meeting->zoom_meeting_id)['start_url'] ?? '');
        } catch (ZoomApiException $e) {
            report($e);
            throw new HttpResponseException(response()->json(['message' => 'Zoom could not give the host link right now. Please try again.', 'code' => 'ZOOM_UNAVAILABLE'], 502));
        }
        if (! str_starts_with($url, 'https://')) {
            throw new HttpResponseException(response()->json(['message' => 'Zoom returned no host link.', 'code' => 'ZOOM_UNAVAILABLE'], 502));
        }
        $this->event($meeting, $actor, 'start_requested');

        return $url;
    }

    private function assertWindow(ZoomMeeting $meeting): void
    {
        if (! in_array($meeting->status, ['scheduled', 'ready', 'in_progress'], true) || ! $meeting->zoom_meeting_id || ! $meeting->join_url) {
            throw ValidationException::withMessages(['meeting' => 'This meeting is not available.']);
        }
        if ($meeting->scheduled_at && now()->lessThan($meeting->scheduled_at->copy()->subMinutes(ZoomMeeting::EARLY_JOIN_MINUTES))) {
            throw new HttpResponseException(response()->json([
                'message' => 'The meeting opens '.ZoomMeeting::EARLY_JOIN_MINUTES.' minutes before it starts.', 'code' => 'ZOOM_TOO_EARLY',
                'opens_at' => $meeting->scheduled_at->copy()->subMinutes(ZoomMeeting::EARLY_JOIN_MINUTES)->toIso8601String(),
            ], 422));
        }
        if ($meeting->status !== 'in_progress' && $meeting->endsAt() && now()->greaterThan($meeting->endsAt()->copy()->addMinutes(30))) {
            throw ValidationException::withMessages(['meeting' => 'This meeting is over.']);
        }
    }

    // ---------------------------------------------------------------- helpers

    private function eligibleSession(User $provider, Conversation $conversation, int $sessionId): MentorSession
    {
        $session = MentorSession::where('id', $sessionId)->where('mentor_id', $provider->id)->where('student_id', $conversation->student_id)->first();
        if (! $session) {
            throw ValidationException::withMessages(['session_id' => 'That booking does not belong to this chat.']);
        }
        if ($session->status !== 'upcoming' || ! $session->scheduled_at) {
            throw ValidationException::withMessages(['session_id' => 'Only an accepted upcoming booking can get a video meeting.']);
        }
        if ($session->scheduled_at->lessThan(now()->subMinutes(30))) {
            throw ValidationException::withMessages(['session_id' => 'That booking is already in the past.']);
        }

        return $session;
    }

    private function assertProvider(User $actor, Conversation $conversation): void
    {
        abort_unless($conversation->mentor_id === $actor->id, 403, 'Only the provider of this chat can create a meeting.');
        $this->access->assertActive($actor);
        $this->assertCounterpartActive($actor, $conversation);
    }

    private function assertProviderOf(User $actor, ZoomMeeting $meeting): void
    {
        abort_unless($meeting->provider_id === $actor->id, 403, 'Only the provider can do this.');
        $this->access->assertActive($actor);
    }

    private function assertCounterpartActive(User $actor, Conversation $conversation): void
    {
        $other = $conversation->student_id === $actor->id ? $conversation->mentor_id : $conversation->student_id;
        abort_unless(User::whereKey($other)->where('status', 'active')->exists(), 403, 'This account is no longer available.');
    }

    private function zone(?string $tz): string
    {
        return $tz && in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';
    }

    public function event(ZoomMeeting $meeting, ?User $actor, string $type, array $meta = []): void
    {
        ZoomMeetingEvent::create(['zoom_meeting_id' => $meeting->id, 'actor_id' => $actor?->id, 'type' => $type, 'meta' => $meta ?: null]);
    }

    private function postCard(ZoomMeeting $meeting, User $sender): ConversationMessage
    {
        $label = match ($sender->locale) {
            'ar' => 'اجتماع فيديو عبر Zoom', 'he' => 'פגישת וידאו ב-Zoom', default => 'Zoom video meeting',
        };
        $message = $meeting->conversation->messages()->create(['sender_id' => $sender->id, 'body' => $label, 'zoom_meeting_id' => $meeting->id]);
        $meeting->conversation->update(['last_message_at' => now()]);
        $this->broadcast($message);

        return $message;
    }

    private function postNotice(ZoomMeeting $meeting, User $sender, string $what): void
    {
        $text = match ($what) {
            'cancelled' => ['en' => 'The video meeting was cancelled.', 'ar' => 'أُلغي اجتماع الفيديو.', 'he' => 'פגישת הווידאו בוטלה.'],
            default => ['en' => 'The video meeting was rescheduled.', 'ar' => 'تمت إعادة جدولة اجتماع الفيديو.', 'he' => 'פגישת הווידאו נקבעה מחדש.'],
        };
        $message = $meeting->conversation->messages()->create(['sender_id' => $sender->id, 'body' => $text[$sender->locale] ?? $text['en']]);
        $meeting->conversation->update(['last_message_at' => now()]);
        $this->broadcast($message);
    }

    private function broadcast(ConversationMessage $message): void
    {
        try {
            broadcast(new ConversationMessageSent($message->load('meeting')));
        } catch (\Throwable $e) {
            report($e); // the card is stored; clients fall back to polling
        }
    }

    private function notify(?User $user, ZoomMeeting $meeting, string $type, string $title, string $body, User $actor): void
    {
        if (! $user) {
            return;
        }
        $url = ($user->role === 'mentor' ? '/mentor/messages?c=' : '/messages?c=').$meeting->conversation_id;
        $this->notifications->create($user, $type, $title, $body, $url, ['conversation_id' => $meeting->conversation_id, 'meeting' => $meeting->public_id], $actor);
    }
}
