<?php

namespace App\Services;

use App\Models\CalendarBusyBlock;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use Carbon\CarbonImmutable;

class MentorSlotService
{
    /**
     * Build bookable slots for the next $days days from the mentor's weekly rules,
     * minus blocked dates and past times.
     *
     * @return array<int, array{date: string, weekday: int, slots: array<int, string>}>
     */
    public function upcoming(MentorProfile $profile, int $days = 14): array
    {
        $profile->loadMissing(['availability', 'availabilityExceptions']);

        $tz = $this->zoneFor($profile);
        $now = CarbonImmutable::now($tz);
        $out = [];
        $taken = $this->bookedKeys($profile, $tz);
        $busy = $this->busyRanges($profile, $now, $now->addDays($days));

        for ($i = 0; $i < $days; $i++) {
            $date = $now->addDays($i)->startOfDay();
            $key = $date->toDateString();

            $exceptions = $profile->availabilityExceptions
                ->filter(fn ($e) => $e->date?->toDateString() === $key);

            if ($exceptions->contains(fn ($e) => $e->is_blocked && ! $e->start_time)) {
                continue;
            }

            $rules = $profile->availability->where('weekday', (int) $date->dayOfWeek);
            $slots = [];

            foreach ($rules as $rule) {
                $start = $this->at($date, (string) $rule->start_time);
                $end = $this->at($date, (string) $rule->end_time);
                $step = max(5, (int) $rule->slot_minutes);

                for ($cursor = $start; $cursor->lt($end); $cursor = $cursor->addMinutes($step)) {
                    if ($cursor->lte($now)) {
                        continue;
                    }
                    if ($this->blockedByException($exceptions, $cursor)) {
                        continue;
                    }
                    if (in_array($cursor->format('Y-m-d H:i'), $taken, true)) {
                        continue;
                    }
                    // Times the mentor is already committed to in Google Calendar.
                    if ($this->overlapsBusy($busy, $cursor, $step)) {
                        continue;
                    }
                    $slots[] = $cursor->format('H:i');
                }
            }

            $slots = array_values(array_unique($slots));
            sort($slots);

            if ($slots) {
                $out[] = ['date' => $key, 'weekday' => (int) $date->dayOfWeek, 'slots' => $slots];
            }
        }

        return $out;
    }

    /** The mentor's own IANA zone; falls back to the platform default when unset or invalid. */
    public function zoneFor(MentorProfile $profile): string
    {
        $tz = (string) $profile->timezone;

        return $tz !== '' && in_array($tz, \DateTimeZone::listIdentifiers(), true)
            ? $tz
            : GoogleCalendarService::timeZone();
    }

    /**
     * Is a specific datetime (in the mentor's timezone) still bookable for $durationMinutes?
     * Rejects exact slot locks and any pending/upcoming session whose [start, end) overlaps.
     */
    public function isBookable(MentorProfile $profile, CarbonImmutable $moment, int $durationMinutes = 30): bool
    {
        $profile->loadMissing(['availability', 'availabilityExceptions']);
        $tz = $this->zoneFor($profile);
        $moment = $moment->setTimezone($tz);
        $key = $moment->format('Y-m-d H:i');
        $durationMinutes = max(1, $durationMinutes);

        if ($this->overlapsBookedSessions($profile, $moment, $durationMinutes)) {
            return false;
        }

        $exceptions = $profile->availabilityExceptions
            ->filter(fn ($e) => $e->date?->toDateString() === $moment->toDateString());

        if ($exceptions->contains(fn ($e) => $e->is_blocked && ! $e->start_time)) {
            return false;
        }
        if ($this->blockedByException($exceptions, $moment)) {
            return false;
        }

        foreach ($profile->availability->where('weekday', (int) $moment->dayOfWeek) as $rule) {
            $start = $this->at($moment->startOfDay(), (string) $rule->start_time);
            $end = $this->at($moment->startOfDay(), (string) $rule->end_time);
            $step = max(5, (int) $rule->slot_minutes);

            for ($cursor = $start; $cursor->lt($end); $cursor = $cursor->addMinutes($step)) {
                if ($cursor->format('Y-m-d H:i') !== $key) {
                    continue;
                }

                $busy = $this->busyRanges($profile, $cursor->subDay(), $cursor->addDay());

                return ! $this->overlapsBusy($busy, $cursor, $durationMinutes);
            }
        }

        return false;
    }

    /**
     * True when [$moment, $moment + $durationMinutes) collides with a live booking
     * (pending/upcoming), including the same start covered by slot_lock.
     */
    public function overlapsBookedSessions(MentorProfile $profile, CarbonImmutable $moment, int $durationMinutes): bool
    {
        $tz = $this->zoneFor($profile);
        $moment = $moment->setTimezone($tz);
        $durationMinutes = max(1, $durationMinutes);
        $slotStart = $moment->utc();
        $slotEnd = $slotStart->addMinutes($durationMinutes);

        // Live rows hold slot_lock; interval check also covers identical starts that the
        // unique (mentor_profile_id, slot_lock) index guards at insert time.
        $sessions = MentorSession::query()
            ->where('mentor_profile_id', $profile->id)
            ->whereIn('status', ['pending', 'upcoming'])
            ->where('scheduled_at', '>=', now()->subDay())
            ->get(['scheduled_at', 'duration_minutes']);

        foreach ($sessions as $session) {
            $existingStart = CarbonImmutable::parse($session->scheduled_at)->utc();
            $existingMinutes = max(1, (int) ($session->duration_minutes ?: 30));
            $existingEnd = $existingStart->addMinutes($existingMinutes);

            if ($slotStart->lt($existingEnd) && $slotEnd->gt($existingStart)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> "Y-m-d H:i" keys already taken by live bookings. */
    private function bookedKeys(MentorProfile $profile, string $tz): array
    {
        return MentorSession::query()
            ->where('mentor_profile_id', $profile->id)
            ->whereIn('status', ['pending', 'upcoming'])
            ->where('scheduled_at', '>=', now()->subDay())
            ->pluck('scheduled_at')
            ->map(fn ($d) => CarbonImmutable::parse($d)->setTimezone($tz)->format('Y-m-d H:i'))
            ->all();
    }

    /**
     * Busy periods imported from the mentor's Google Calendar, as [start, end] pairs.
     *
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function busyRanges(MentorProfile $profile, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! $profile->user_id) {
            return [];
        }

        return CalendarBusyBlock::query()
            ->where('user_id', $profile->user_id)
            ->where('ends_at', '>', $from)
            ->where('starts_at', '<', $to)
            ->get(['starts_at', 'ends_at'])
            ->map(fn ($block) => [
                CarbonImmutable::parse($block->starts_at),
                CarbonImmutable::parse($block->ends_at),
            ])
            ->all();
    }

    /** Does a slot of $minutes starting at $cursor collide with any busy period? */
    private function overlapsBusy(array $busy, CarbonImmutable $cursor, int $minutes): bool
    {
        if (! $busy) {
            return false;
        }

        $slotStart = $cursor->utc();
        $slotEnd = $slotStart->addMinutes($minutes);

        foreach ($busy as [$start, $end]) {
            if ($slotStart->lt($end) && $slotEnd->gt($start)) {
                return true;
            }
        }

        return false;
    }

    private function at(CarbonImmutable $date, string $time): CarbonImmutable
    {
        [$h, $m] = array_pad(explode(':', $time), 2, '0');

        return $date->setTime((int) $h, (int) $m);
    }

    private function blockedByException($exceptions, CarbonImmutable $cursor): bool
    {
        foreach ($exceptions as $exception) {
            if (! $exception->is_blocked || ! $exception->start_time) {
                continue;
            }
            $start = $this->at($cursor->startOfDay(), (string) $exception->start_time);
            $end = $exception->end_time
                ? $this->at($cursor->startOfDay(), (string) $exception->end_time)
                : $start->addMinutes(30);

            if ($cursor->gte($start) && $cursor->lt($end)) {
                return true;
            }
        }

        return false;
    }
}
