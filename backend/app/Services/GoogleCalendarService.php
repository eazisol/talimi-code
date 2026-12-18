<?php

namespace App\Services;

use App\Exceptions\GoogleApiException;
use App\Jobs\SyncGoogleCalendarJob;
use App\Models\CalendarBusyBlock;
use App\Models\CalendarEvent;
use App\Models\CalendarEventLink;
use App\Models\MentorSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Two-way Google Calendar sync.
 *
 * Push  — Talimi bookings are written onto each participant's own calendar.
 * Import— the user's own Google events are cached as busy blocks so students
 *         cannot book a mentor over a time they are already committed.
 *
 * Window: one month behind to one month ahead. Anything already in the past is
 * READ ONLY — a session that has already started is never created, rewritten or
 * deleted on Google, so historic records stay exactly as they were.
 */
class GoogleCalendarService
{
    public const MONTHS_BEHIND = 1;

    public const MONTHS_AHEAD = 1;

    /**
     * How long an interactive sync may spend talking to Google before it hands
     * the rest to the queue. Kept well under a typical PHP-FPM/nginx read
     * timeout so this endpoint can never die as a gateway 502.
     */
    public const DEFAULT_BUDGET_SECONDS = 15.0;

    /** The wall clock Talimi's calendar runs on. */
    public static function timeZone(): string
    {
        return (string) config('app.calendar_timezone', 'Asia/Jerusalem');
    }

    /** Statuses that should appear on a calendar. */
    private const LIVE_STATUSES = ['pending', 'upcoming'];

    /** Statuses whose event must be pulled back off the calendar. */
    private const REMOVED_STATUSES = ['cancelled', 'declined'];

    public function __construct(private readonly GoogleService $google) {}

    public function windowStart(?CarbonImmutable $now = null): CarbonImmutable
    {
        return ($now ?? CarbonImmutable::now())->subMonthsNoOverflow(self::MONTHS_BEHIND);
    }

    public function windowEnd(?CarbonImmutable $now = null): CarbonImmutable
    {
        return ($now ?? CarbonImmutable::now())->addMonthsNoOverflow(self::MONTHS_AHEAD);
    }

    /**
     * The past is off limits. Only sessions that have not started yet — and that
     * fall inside the forward window — may be written to Google.
     */
    public function isWritable(MentorSession $session, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        if (! $session->scheduled_at) {
            return false;
        }

        $scheduled = CarbonImmutable::parse($session->scheduled_at);

        return $scheduled->gte($now) && $scheduled->lte($this->windowEnd($now));
    }

    /**
     * Full sync for one user: push their upcoming bookings, then refresh the
     * busy-time cache. Returns per-stage counters for the API response.
     *
     * $budgetSeconds bounds the time spent on Google. When it runs out the rest
     * is finished on the queue and `queued` comes back true, so an interactive
     * request always answers quickly. Zero hands everything straight to the
     * queue; null (the queue worker's own case) runs it however long it takes.
     *
     * @return array{pushed: int, removed: int, skipped: int, busy: int, queued: bool}
     */
    public function syncUser(User $user, ?CarbonImmutable $now = null, ?float $budgetSeconds = null): array
    {
        if (! $this->google->hasCalendarAccess($user)) {
            throw GoogleApiException::notConnected();
        }

        $now ??= CarbonImmutable::now();
        $stopAt = $budgetSeconds === null ? null : microtime(true) + max(0.0, $budgetSeconds);

        $push = $this->pushSessions($user, $now, $stopAt);

        // Events the student added in Talimi ride along on the same budget.
        $push['pushed'] += $this->pushEvents($user, $now, $stopAt);

        // Importing busy times is a second round of calls; only start it if
        // there is time left, otherwise the queue picks the whole thing up.
        $outOfTime = self::outOfTime($stopAt);
        $busy = $outOfTime ? 0 : $this->importBusyBlocks($user, $now, $stopAt);
        $outOfTime = $outOfTime || self::outOfTime($stopAt);

        if ($outOfTime) {
            SyncGoogleCalendarJob::dispatch($user);
        } else {
            // Only stamp a sync that actually finished, so "last synced" never
            // claims more than what is really on the calendar.
            $user->forceFill(['google_calendar_synced_at' => $now])->save();
        }

        return $push + ['busy' => $busy, 'queued' => $outOfTime];
    }

    private static function outOfTime(?float $stopAt): bool
    {
        return $stopAt !== null && microtime(true) >= $stopAt;
    }

    /**
     * Mirror the user's bookings onto their Google Calendar.
     *
     * @return array{pushed: int, removed: int, skipped: int}
     */
    public function pushSessions(User $user, ?CarbonImmutable $now = null, ?float $stopAt = null): array
    {
        $now ??= CarbonImmutable::now();
        $pushed = $removed = $skipped = 0;

        // Read the whole window so cancellations made to a still-future session
        // are picked up, but never touch anything that has already started.
        $sessions = MentorSession::query()
            ->with(['mentor', 'student', 'mentorProfile'])
            ->where(fn ($q) => $q->where('mentor_id', $user->id)->orWhere('student_id', $user->id))
            ->whereBetween('scheduled_at', [$this->windowStart($now), $this->windowEnd($now)])
            ->orderBy('scheduled_at')
            ->get();

        foreach ($sessions as $session) {
            // Out of budget: leave the rest for the queued run.
            if (self::outOfTime($stopAt)) {
                $skipped++;

                continue;
            }

            if (! $this->isWritable($session, $now)) {
                $skipped++;

                continue;
            }

            try {
                if (in_array($session->status, self::REMOVED_STATUSES, true)) {
                    $removed += $this->removeEvent($user, $session) ? 1 : 0;
                } elseif (in_array($session->status, self::LIVE_STATUSES, true)) {
                    $this->upsertEvent($user, $session);
                    $pushed++;
                } else {
                    $skipped++;
                }
            } catch (GoogleApiException $e) {
                // A dead grant or a Google outage will hit every remaining
                // session too, so stop rather than hammering the API.
                if (in_array($e->reason, [GoogleApiException::REAUTH_REQUIRED, GoogleApiException::RATE_LIMITED, GoogleApiException::UNAVAILABLE], true)) {
                    throw $e;
                }

                Log::warning('Calendar push failed', [
                    'user_id' => $user->id,
                    'session_id' => $session->id,
                    'error' => $e->getMessage(),
                ]);
                report($e);
            } catch (\Throwable $e) {
                // One bad event must not abort the whole sync.
                Log::warning('Calendar push failed', [
                    'user_id' => $user->id,
                    'session_id' => $session->id,
                    'error' => $e->getMessage(),
                ]);
                report($e);
            }
        }

        return ['pushed' => $pushed, 'removed' => $removed, 'skipped' => $skipped];
    }

    /**
     * Mirrors the student's own events onto Google. Only events inside the sync
     * window are touched, and one that fails is logged rather than aborting the
     * rest — the same rule the bookings follow.
     */
    public function pushEvents(User $user, ?CarbonImmutable $now = null, ?float $stopAt = null): int
    {
        $now ??= CarbonImmutable::now();
        $pushed = 0;

        $events = $user->calendarEvents()
            ->whereBetween('starts_at', [$this->windowStart($now), $this->windowEnd($now)])
            // Only what Google has not got, or what changed here since it last
            // did. Re-pushing everything would overwrite edits made in Google
            // between two runs, which is the opposite of a two-way sync.
            ->where(fn ($q) => $q
                ->whereNull('google_event_id')
                ->orWhereNull('google_synced_at')
                ->orWhereColumn('updated_at', '>', 'google_synced_at'))
            ->orderBy('starts_at')
            ->get();

        foreach ($events as $event) {
            if (self::outOfTime($stopAt)) {
                break;
            }

            try {
                $this->pushEvent($user, $event);
                $pushed++;
            } catch (GoogleApiException $e) {
                if (in_array($e->reason, [GoogleApiException::REAUTH_REQUIRED, GoogleApiException::RATE_LIMITED, GoogleApiException::UNAVAILABLE], true)) {
                    throw $e;
                }

                Log::warning('Calendar event push failed', [
                    'user_id' => $user->id,
                    'calendar_event_id' => $event->id,
                    'error' => $e->getMessage(),
                ]);
                report($e);
            }
        }

        return $pushed;
    }

    /** Creates the Google event, or patches the one already linked to it. */
    public function pushEvent(User $user, CalendarEvent $event): void
    {
        if (! $this->google->hasCalendarAccess($user)) {
            return;
        }

        // Interactive create and a concurrent sync can both see "no google_event_id"
        // and each call create — leaving a duplicate on the user's calendar.
        Cache::lock('gcal:push:'.$event->id.':'.$user->id, 30)
            ->block(10, fn () => $this->pushEventLocked($user, $event));
    }

    private function pushEventLocked(User $user, CalendarEvent $event): void
    {
        // Re-read after the lock so a concurrent push that already created the
        // Google event is visible before we decide to create again.
        $event->refresh();

        $payload = $this->personalEventPayload($event);

        if ($event->google_event_id) {
            // A false return means it was deleted in Google — recreate it below.
            if ($this->google->updateCalendarEvent($user, $event->google_event_id, $payload)) {
                $event->forceFill(['google_synced_at' => now()])->save();

                return;
            }
        }

        $event->forceFill([
            'google_event_id' => $this->google->createCalendarEvent($user, $payload),
            'google_synced_at' => now(),
        ])->save();
    }

    /** Takes the event back off Google. Safe to call when it was never pushed. */
    public function removePersonalEvent(User $user, CalendarEvent $event): void
    {
        if (! $event->google_event_id || ! $this->google->hasCalendarAccess($user)) {
            return;
        }

        $this->google->deleteCalendarEvent($user, $event->google_event_id);
        $event->forceFill(['google_event_id' => null, 'google_synced_at' => null])->save();
    }

    /** The Google event body for one of the student's own events. */
    private function personalEventPayload(CalendarEvent $event): array
    {
        $start = CarbonImmutable::parse($event->starts_at);
        $end = CarbonImmutable::parse($event->ends_at);

        // An all-day event is stored as Jerusalem midnight (in UTC), so the day
        // Google gets has to be read on that clock — a UTC date would name the
        // evening before. Google treats the end date as exclusive.
        $tz = self::timeZone();
        $window = $event->is_all_day
            ? [
                'start' => ['date' => $start->setTimezone($tz)->toDateString()],
                'end' => ['date' => $end->max($start)->setTimezone($tz)->addDay()->toDateString()],
            ]
            : [
                // The offset already pins the instant; naming the zone keeps the
                // event on Israel time if it is later moved in Google.
                'start' => ['dateTime' => $start->toRfc3339String(), 'timeZone' => self::timeZone()],
                'end' => ['dateTime' => $end->toRfc3339String(), 'timeZone' => self::timeZone()],
            ];

        return $window + [
            'summary' => $event->title,
            'description' => trim(($event->description ?? '')."\n\nAdded in Talimi."),
            'location' => $event->location ?: null,
            'status' => 'confirmed',
            'extendedProperties' => [
                'private' => [
                    'talimi_event_id' => (string) $event->id,
                ],
            ],
        ];
    }

    /** Sync a single session for both participants — used right after a booking changes. */
    public function syncSession(MentorSession $session, ?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();

        if (! $this->isWritable($session, $now)) {
            return;
        }

        $session->loadMissing(['mentor', 'student', 'mentorProfile']);

        // A transient Google failure for one participant must not stop the other
        // from being synced, but the queued job still has to see it so it retries.
        $transient = null;

        foreach ([$session->mentor, $session->student] as $participant) {
            if (! $participant || ! $this->google->hasCalendarAccess($participant)) {
                continue;
            }

            try {
                if (in_array($session->status, self::REMOVED_STATUSES, true)) {
                    $this->removeEvent($participant, $session);
                } elseif (in_array($session->status, self::LIVE_STATUSES, true)) {
                    $this->upsertEvent($participant, $session);
                }
            } catch (GoogleApiException $e) {
                Log::warning('Calendar session sync failed', [
                    'user_id' => $participant->id,
                    'session_id' => $session->id,
                    'reason' => $e->reason,
                ]);

                if (in_array($e->reason, [GoogleApiException::UNAVAILABLE, GoogleApiException::RATE_LIMITED], true)) {
                    $transient ??= $e;
                } elseif ($e->shouldReport()) {
                    report($e);
                }
            } catch (\Throwable $e) {
                Log::warning('Calendar session sync failed', [
                    'user_id' => $participant->id,
                    'session_id' => $session->id,
                    'error' => $e->getMessage(),
                ]);
                report($e);
            }
        }

        if ($transient) {
            throw $transient;
        }
    }

    /** Create the event, or patch it when we already have a link. */
    private function upsertEvent(User $user, MentorSession $session): void
    {
        // The booking job and the periodic sync can reach the same session at the
        // same moment. Without a lock both see "no link" and each create an event,
        // leaving a duplicate on the person's Google calendar.
        Cache::lock('gcal:upsert:'.$session->id.':'.$user->id, 30)
            ->block(10, fn () => $this->upsertEventLocked($user, $session));
    }

    private function upsertEventLocked(User $user, MentorSession $session): void
    {
        $link = CalendarEventLink::where('mentor_session_id', $session->id)
            ->where('user_id', $user->id)
            ->first();

        $payload = $this->eventPayload($session, $user);

        if ($link) {
            // A false return means the user deleted it in Google — recreate it.
            if ($this->google->updateCalendarEvent($user, $link->google_event_id, $payload)) {
                $link->update(['synced_at' => now()]);

                return;
            }

            $link->delete();
        }

        $eventId = $this->google->createCalendarEvent($user, $payload);

        CalendarEventLink::updateOrCreate(
            ['mentor_session_id' => $session->id, 'user_id' => $user->id],
            ['google_event_id' => $eventId, 'google_calendar_id' => 'primary', 'synced_at' => now()],
        );
    }

    private function removeEvent(User $user, MentorSession $session): bool
    {
        $link = CalendarEventLink::where('mentor_session_id', $session->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $link) {
            return false;
        }

        $this->google->deleteCalendarEvent($user, $link->google_event_id);
        $link->delete();

        return true;
    }

    /** The Google event body for a session, as seen by one participant. */
    private function eventPayload(MentorSession $session, User $viewer): array
    {
        $isMentor = $session->mentor_id === $viewer->id;
        $counterpart = $isMentor ? $session->student : $session->mentor;
        $counterpartName = $counterpart?->name ?? ($isMentor ? 'a student' : 'your provider');

        $tz = $session->timezone ?: ($session->mentorProfile?->timezone ?: self::timeZone());
        $start = CarbonImmutable::parse($session->scheduled_at)->setTimezone($tz);
        $end = $start->addMinutes(max(5, (int) $session->duration_minutes));

        $kind = $session->type === 'zoom' ? 'Video session' : 'Chat session';

        $description = array_filter([
            $session->topic ? 'Topic: '.$session->topic : null,
            $session->note ? 'Note: '.$session->note : null,
            $session->meeting_url ? 'Join: '.$session->meeting_url : null,
            $session->status === 'pending' ? 'This booking is still awaiting confirmation.' : null,
            'Booked through Talimi.',
        ]);

        return [
            'summary' => sprintf('%s: %s with %s', 'Talimi', strtolower($kind), $counterpartName),
            'description' => implode("\n", $description),
            'start' => ['dateTime' => $start->toRfc3339String(), 'timeZone' => $tz],
            'end' => ['dateTime' => $end->toRfc3339String(), 'timeZone' => $tz],
            'location' => $session->meeting_url ?: null,
            // Pending bookings show as free so an unconfirmed request does not
            // block the rest of the user's day.
            'transparency' => $session->status === 'upcoming' ? 'opaque' : 'transparent',
            'status' => 'confirmed',
            'extendedProperties' => [
                'private' => [
                    'talimi_session_id' => (string) $session->id,
                ],
            ],
        ];
    }

    /**
     * Refresh the cached busy blocks for a user from their Google Calendar.
     * Talimi's own events are ignored so a booking never blocks its own slot.
     */
    public function importBusyBlocks(User $user, ?CarbonImmutable $now = null, ?float $stopAt = null): int
    {
        $now ??= CarbonImmutable::now();
        $from = $this->windowStart($now);
        $to = $this->windowEnd($now);

        $startedAt = CarbonImmutable::now();
        $truncated = false;
        $events = $this->google->listCalendarEvents($user, $from, $to, $stopAt, $truncated);
        $seen = [];
        $seenOwnEvents = [];

        foreach ($events as $event) {
            // Something Talimi put there. Adopt any edit the student made to it
            // in Google rather than treating it as somebody else's busy time.
            $ownEventId = $event['extendedProperties']['private']['talimi_event_id'] ?? null;
            if ($ownEventId !== null) {
                $seenOwnEvents[] = (string) ($event['id'] ?? '');
                $this->adoptGoogleEdit($user, $event, (int) $ownEventId);

                continue;
            }

            if (! $this->isBusy($event)) {
                continue;
            }

            $parsed = $this->parseEventWindow($event);
            if (! $parsed) {
                continue;
            }

            [$startsAt, $endsAt, $allDay] = $parsed;

            CalendarBusyBlock::updateOrCreate(
                ['user_id' => $user->id, 'google_event_id' => (string) $event['id']],
                [
                    'summary' => $event['summary'] ?? null,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'is_all_day' => $allDay,
                ],
            );

            $seen[] = (string) $event['id'];
        }

        // "Google did not return it" only means "deleted" when the listing was
        // complete. A run cut short by its time budget must prune nothing.
        if (! $truncated) {
            $stale = CalendarBusyBlock::where('user_id', $user->id)
                ->whereBetween('starts_at', [$from, $to]);

            if ($seen) {
                $stale->whereNotIn('google_event_id', $seen);
            }

            $stale->delete();

            $this->pruneEventsDeletedInGoogle($user, $from, $to, $seenOwnEvents, $startedAt);
        }

        // Forget blocks that have drifted entirely out of the window.
        CalendarBusyBlock::where('user_id', $user->id)
            ->where(fn ($q) => $q->where('ends_at', '<', $from)->orWhere('starts_at', '>', $to))
            ->delete();

        return count($seen);
    }

    /**
     * Copies an edit made in Google onto the Talimi event it belongs to, so the
     * two agree whichever side the student changed.
     */
    private function adoptGoogleEdit(User $user, array $event, int $localId): void
    {
        $local = CalendarEvent::where('user_id', $user->id)->find($localId);

        if (! $local || $local->google_event_id !== (string) ($event['id'] ?? '')) {
            return;
        }

        // A cancelled event is a deletion the student made in Google.
        if (($event['status'] ?? 'confirmed') === 'cancelled') {
            $local->delete();

            return;
        }

        $parsed = $this->parseEventWindow($event);

        if (! $parsed) {
            return;
        }

        [$startsAt, $endsAt, $allDay] = $parsed;

        // Google's all-day end date is the morning after; Talimi stores the last
        // second the event actually covers.
        if ($allDay) {
            $endsAt = $endsAt->subSecond();
        }

        $title = trim((string) ($event['summary'] ?? '')) ?: $local->title;
        $location = $event['location'] ?? null;

        // All-day events are compared as Jerusalem calendar days rather than
        // instants, so a row saved under an older convention is matched once
        // and rewritten instead of flip-flopping on every sync.
        $tz = self::timeZone();
        $sameWindow = $allDay
            ? $local->starts_at?->setTimezone($tz)->toDateString() === $startsAt->setTimezone($tz)->toDateString()
                && $local->ends_at?->setTimezone($tz)->toDateString() === $endsAt->setTimezone($tz)->toDateString()
            : $local->starts_at?->startOfSecond()->equalTo($startsAt->startOfSecond())
                && $local->ends_at?->startOfSecond()->equalTo($endsAt->startOfSecond());

        $unchanged = $local->title === $title
            && $local->location === $location
            && (bool) $local->is_all_day === $allDay
            && $sameWindow;

        if ($unchanged) {
            return;
        }

        // google_synced_at moves with updated_at so the next push does not send
        // this straight back to Google as if it were a local change.
        $local->forceFill([
            'title' => $title,
            'location' => $location,
            'is_all_day' => $allDay,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'google_synced_at' => now(),
        ])->save();
    }

    /**
     * Events Talimi pushed that Google no longer lists were deleted there, so
     * they go here too. Anything pushed during this run is left alone: it may
     * simply not have appeared in the listing yet.
     *
     * @param  array<int, string>  $seenOwnEvents
     */
    private function pruneEventsDeletedInGoogle(User $user, CarbonImmutable $from, CarbonImmutable $to, array $seenOwnEvents, CarbonImmutable $startedAt): void
    {
        $user->calendarEvents()
            ->whereNotNull('google_event_id')
            ->whereBetween('starts_at', [$from, $to])
            ->where('google_synced_at', '<', $startedAt)
            ->when($seenOwnEvents !== [], fn ($q) => $q->whereNotIn('google_event_id', $seenOwnEvents))
            ->get()
            ->each(fn (CalendarEvent $event) => $event->delete());
    }

    /** Events the user is not actually committed to should not block slots. */
    private function isBusy(array $event): bool
    {
        if (($event['status'] ?? 'confirmed') === 'cancelled') {
            return false;
        }

        // "Free" events are not a commitment.
        if (($event['transparency'] ?? 'opaque') === 'transparent') {
            return false;
        }

        // Never let something Talimi itself put on the calendar — a booking or an
        // event the student added here — come back as a duplicate busy block.
        $private = $event['extendedProperties']['private'] ?? [];
        if (isset($private['talimi_session_id']) || isset($private['talimi_event_id'])) {
            return false;
        }

        // An invitation the user declined is not a commitment either.
        foreach ($event['attendees'] ?? [] as $attendee) {
            if (($attendee['self'] ?? false) && ($attendee['responseStatus'] ?? '') === 'declined') {
                return false;
            }
        }

        return true;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: bool}|null */
    private function parseEventWindow(array $event): ?array
    {
        $start = $event['start'] ?? [];
        $end = $event['end'] ?? [];

        if (isset($start['dateTime'], $end['dateTime'])) {
            // Google may return a wall-clock dateTime without an offset when it
            // supplies the IANA zone separately. Parsing that value in the
            // server's UTC zone shifts a 13:00 Jerusalem event to 16:00 in the
            // app. Use Google's accompanying zone, then persist the instant in
            // UTC. An offset embedded in dateTime still takes precedence.
            $startTz = (string) ($start['timeZone'] ?? self::timeZone());
            $endTz = (string) ($end['timeZone'] ?? $startTz);

            return [
                CarbonImmutable::parse($start['dateTime'], $startTz)->utc(),
                CarbonImmutable::parse($end['dateTime'], $endTz)->utc(),
                false,
            ];
        }

        // All-day events carry a plain date; Google's end date is exclusive.
        if (isset($start['date'], $end['date'])) {
            // A plain date means a local calendar day; anchor it to the app's
            // zone so an all-day block does not land three hours off.
            $tz = self::timeZone();

            return [
                CarbonImmutable::parse($start['date'], $tz)->startOfDay()->utc(),
                CarbonImmutable::parse($end['date'], $tz)->startOfDay()->utc(),
                true,
            ];
        }

        return null;
    }
}
