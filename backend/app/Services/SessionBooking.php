<?php

namespace App\Services;

use App\Jobs\SyncSessionToCalendarJob;
use App\Models\Conversation;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The one place a student's booking of a provider's slot is created, used by the booking screen and by a provider's
 * booking offer in chat. The availability check and the insert run in one transaction on the provider's row, and the unique
 * (mentor_profile_id, slot_lock) index is the final guard, so two people racing for a slot never double-book it.
 * Nothing is invented: availability comes from MentorSlotService, the price from the provider's own profile, and no meeting link
 * is made up (the provider adds a real https link when accepting).
 */
class SessionBooking
{
    public function __construct(
        private readonly MentorSlotService $slots,
        private readonly NotificationService $notifications,
    ) {
    }

    /**
     * @throws ValidationException when the slot is in the past, overlaps another booking or is no longer available
     * @throws HttpResponseException when the provider cannot take bookings
     */
    public function book(
        User $student,
        MentorProfile $profile,
        string $date,
        string $time,
        string $type,
        ?int $durationMinutes = null,
        ?string $topic = null,
        ?string $note = null,
        bool $confirmed = false,
    ): MentorSession {
        // Unverified, unlisted, deactivated or plan-inactive providers cannot take bookings.
        if (! $profile->loadMissing('user')->isPubliclyVisible()) {
            throw new HttpResponseException(response()->json([
                'message' => 'This provider is not accepting bookings right now.',
                'code' => 'PROVIDER_UNAVAILABLE',
            ], 422));
        }

        if ($profile->user_id === $student->id) {
            throw ValidationException::withMessages(['mentor' => 'You cannot book yourself.']);
        }

        $tz = $this->slots->zoneFor($profile);
        $scheduled = CarbonImmutable::createFromFormat('Y-m-d H:i', "{$date} {$time}", $tz);

        if ($scheduled->isPast()) {
            throw ValidationException::withMessages(['time' => 'That slot is in the past.']);
        }

        $price = $type === 'chat' ? $profile->chat_price_cents : $profile->zoom_price_cents;
        $durationMinutes = (int) ($durationMinutes ?? 30);

        try {
            $session = DB::transaction(function () use ($profile, $scheduled, $type, $student, $tz, $price, $durationMinutes, $topic, $note, $confirmed) {
                MentorProfile::query()->whereKey($profile->id)->lockForUpdate()->first();

                // Duration-aware overlap (slot_lock alone only covers identical starts).
                if ($this->slots->overlapsBookedSessions($profile, $scheduled, $durationMinutes)) {
                    throw ValidationException::withMessages([
                        'time' => 'That time overlaps an existing booking for this mentor.',
                    ]);
                }

                if (! $this->slots->isBookable($profile, $scheduled, $durationMinutes)) {
                    throw ValidationException::withMessages(['time' => 'That slot is no longer available.']);
                }

                return MentorSession::create([
                    'mentor_profile_id' => $profile->id,
                    'mentor_id' => $profile->user_id,
                    'student_id' => $student->id,
                    'type' => $type,
                    // A booking the provider offered themselves needs no second approval from them.
                    'status' => $confirmed ? 'upcoming' : 'pending',
                    'scheduled_at' => $scheduled->utc(),
                    'duration_minutes' => $durationMinutes,
                    'timezone' => $tz,
                    'topic' => $topic,
                    'note' => $note,
                    'price_cents' => (int) $price,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['time' => 'That slot is no longer available.']);
        }

        // Make sure a conversation exists so both sides can chat about the booking.
        Conversation::firstOrCreate(
            ['student_id' => $student->id, 'mentor_id' => $profile->user_id],
            ['mentor_profile_id' => $profile->id, 'subject' => $topic]
        );

        $this->notifications->bookingRequested($session);
        SyncSessionToCalendarJob::dispatch($session);

        return $session;
    }
}
