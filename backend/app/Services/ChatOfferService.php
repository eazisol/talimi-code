<?php

namespace App\Services;

use App\Models\ChatOffer;
use App\Models\ChatOfferEvent;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\MentorProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Provider offers inside a conversation (client decision 2026-11-27).
 *
 * BOOKING offer: the provider proposes 1 to 5 REAL slots (each must be bookable right now) for one of their existing session types
 * at their existing price. The student accepts by choosing one slot; that books through SessionBooking (the same system as the
 * booking screen: re-checked availability, row lock, unique slot lock) and the offer carries the resulting session. No availability
 * and no meeting link is ever invented.
 *
 * PAYMENT offer: a request for a provider-chosen amount for continued consultation. NOTHING is charged, no checkout exists and the
 * offer is NEVER marked paid: it can only be accepted (the student agrees), declined, cancelled or expire. Gateway, currency,
 * commission, tax, refund rules and what a payment unlocks are pending with the client; the conversation is not blocked by it.
 *
 * Both kinds: ownership and role checks, an optional idempotency key (a repeated create returns the same offer), lazy expiry,
 * a cap on pending offers, notifications and an append-only audit trail (chat_offer_events).
 */
class ChatOfferService
{
    public const MAX_PENDING_PER_CONVERSATION = 3; // fallback only: Platform Settings payments.offer_max_open

    public static function maxPending(): int
    {
        return max(1, (int) config('platform.offers.max_open_per_conversation', self::MAX_PENDING_PER_CONVERSATION));
    }

    public static function maxSlots(): int
    {
        return max(1, (int) config('platform.offers.max_booking_slots', self::MAX_SLOTS));
    }

    public static function maxAmountCents(): int
    {
        return max(100, (int) round(((float) config('platform.offers.max_payment_amount_major', self::MAX_AMOUNT_CENTS / 100)) * 100));
    }

    public const MAX_SLOTS = 5;

    /** Largest amount a payment request may ask for, in cents (a sanity bound, not a pricing rule). */
    public const MAX_AMOUNT_CENTS = 1_000_000;

    public function __construct(
        private readonly MentorSlotService $slots,
        private readonly SessionBooking $booking,
        private readonly NotificationService $notifications,
        private readonly ProviderAccess $access,
    ) {
    }

    public function expiryDays(): int
    {
        return max(1, (int) config('services.offers.expiry_days', 7));
    }

    // ------------------------------------------------------------------ create

    /**
     * @param  array{type:string,duration_minutes:int,slots:array<int,string>,title?:?string,description?:?string}  $data
     */
    public function createBookingOffer(User $provider, Conversation $conversation, array $data, ?string $idempotencyKey = null): array
    {
        $this->assertProviderMayOffer($provider, $conversation);

        $profile = MentorProfile::where('user_id', $provider->id)->first();
        if (! $profile || ! $profile->loadMissing('user')->isPubliclyVisible()) {
            throw new HttpResponseException(response()->json([
                'message' => 'You can send booking offers once your provider profile is approved, listed and active.',
                'code' => 'PROVIDER_UNAVAILABLE',
            ], 422));
        }

        $tz = $this->slots->zoneFor($profile);
        $duration = (int) $data['duration_minutes'];
        $type = $data['type'];
        $price = (int) ($type === 'chat' ? $profile->chat_price_cents : $profile->zoom_price_cents);

        $slots = collect($data['slots'])->map(fn ($s) => trim((string) $s))->filter()->unique()->values();
        if ($slots->isEmpty() || $slots->count() > self::maxSlots()) {
            throw ValidationException::withMessages(['slots' => 'Offer between 1 and '.self::maxSlots().' time slots.']);
        }

        $starts = [];
        foreach ($slots as $slot) {
            try {
                $moment = CarbonImmutable::createFromFormat('Y-m-d H:i', $slot, $tz);
            } catch (\Throwable) {
                $moment = false; // newer Carbon throws on text that is not a date at all
            }
            if ($moment === false || $moment->format('Y-m-d H:i') !== $slot) {
                throw ValidationException::withMessages(['slots' => 'Each slot must look like 2026-12-03 10:00.']);
            }
            if ($moment->isPast()) {
                throw ValidationException::withMessages(['slots' => "The slot {$slot} is in the past."]);
            }
            // Only slots that are really bookable right now can be offered.
            if (! $this->slots->isBookable($profile, $moment, $duration)) {
                throw ValidationException::withMessages(['slots' => "The slot {$slot} is not available."]);
            }
            $starts[] = $moment;
        }

        $latest = collect($starts)->max();

        return $this->persist($provider, $conversation, [
            'kind' => ChatOffer::KIND_BOOKING,
            'title' => $this->clean($data['title'] ?? null, 160),
            'description' => $this->clean($data['description'] ?? null, 2000),
            'session_type' => $type,
            'duration_minutes' => $duration,
            'price_cents' => $price,
            'slots' => $slots->all(),
            'timezone' => $tz,
            // never valid after its last slot has started
            'expires_at' => collect([CarbonImmutable::now()->addDays($this->expiryDays()), $latest])->min(),
        ], $idempotencyKey);
    }

    /** @param  array{amount_cents:int,title?:?string,description?:?string}  $data */
    public function createPaymentOffer(User $provider, Conversation $conversation, array $data, ?string $idempotencyKey = null): array
    {
        $this->assertProviderMayOffer($provider, $conversation);

        $amount = (int) $data['amount_cents'];
        if ($amount < 1 || $amount > self::maxAmountCents()) {
            throw ValidationException::withMessages(['amount_cents' => 'The amount must be greater than zero.']);
        }

        $quantity = isset($data['message_quantity']) ? (int) $data['message_quantity'] : null;
        if ($quantity !== null && ($quantity < 1 || $quantity > (int) config('chat_packages.max_messages', 1000))) {
            throw ValidationException::withMessages(['message_quantity' => 'A message package needs between 1 and '.(int) config('chat_packages.max_messages', 1000).' messages.']);
        }

        $currency = isset($data['currency']) ? strtoupper((string) $data['currency']) : null;
        // Frozen at creation: later changes of VAT, commission or fee settings never alter this offer.
        $snapshot = $currency && in_array($currency, (array) config('billing.currencies', []), true)
            ? CheckoutCalculator::fromConfig()->breakdown($amount, $currency)
            : null;

        return $this->persist($provider, $conversation, [
            'pricing_snapshot' => $snapshot,
            'kind' => ChatOffer::KIND_PAYMENT,
            'title' => $this->clean($data['title'] ?? null, 160),
            'description' => $this->clean($data['description'] ?? null, 2000),
            'price_cents' => $amount,
            'message_quantity' => $quantity,
            'currency' => isset($data['currency']) ? strtoupper((string) $data['currency']) : null, // USD|ILS when the provider chose one; never converted
            'expires_at' => CarbonImmutable::now()->addDays($this->expiryDays()),
        ], $idempotencyKey);
    }

    /** @return array{0: ChatOffer, 1: bool} the offer and whether it was newly created */
    private function persist(User $provider, Conversation $conversation, array $attributes, ?string $idempotencyKey): array
    {
        $key = $idempotencyKey !== null && $idempotencyKey !== '' ? mb_substr($idempotencyKey, 0, 64) : null;

        if ($key !== null) {
            $existing = ChatOffer::where('created_by', $provider->id)->where('idempotency_key', $key)->first();
            if ($existing) {
                return [$existing, false];
            }
        }

        try {
            $offer = DB::transaction(function () use ($provider, $conversation, $attributes, $key) {
                // Serialise offers per conversation so the pending cap cannot be raced past.
                Conversation::whereKey($conversation->id)->lockForUpdate()->first();

                $pending = ChatOffer::where('conversation_id', $conversation->id)->where('created_by', $provider->id)
                    ->where('status', ChatOffer::PENDING)->where('expires_at', '>', now())->count();
                if ($pending >= self::maxPending()) {
                    throw new HttpResponseException(response()->json([
                        'message' => 'You already have '.self::maxPending().' open offers in this conversation. Wait for a reply or cancel one.',
                        'code' => 'TOO_MANY_OPEN_OFFERS',
                    ], 422));
                }

                $offer = ChatOffer::create(array_merge($attributes, [
                    'conversation_id' => $conversation->id,
                    'created_by' => $provider->id,
                    'recipient_id' => $conversation->student_id,
                    'status' => ChatOffer::PENDING,
                    'idempotency_key' => $key,
                ]));

                // The offer card lives in the thread as a message, so ordering, unread counts and polling just work.
                $message = ConversationMessage::create([
                    'conversation_id' => $conversation->id,
                    'sender_id' => $provider->id,
                    'body' => $this->offerLabel($offer, \App\Models\User::find($conversation->student_id)?->locale),
                    'chat_offer_id' => $offer->id,
                ]);
                $conversation->update(['last_message_at' => now()]);
                $this->record($offer, $provider, 'created', null, ChatOffer::PENDING, ['kind' => $offer->kind]);

                return [$offer, $message];
            });
        } catch (UniqueConstraintViolationException) {
            // The same idempotency key won a race: hand back that offer.
            return [ChatOffer::where('created_by', $provider->id)->where('idempotency_key', $key)->firstOrFail(), false];
        }

        [$offer, $message] = $offer;
        $this->notifications->chatOfferReceived($offer->load(['creator', 'conversation']));
        $this->notifications->messageReceived($message);

        return [$offer, true];
    }

    // --------------------------------------------------------------- responses

    /** Student accepts. Booking offers need the chosen slot; the booking is made through the normal booking system. */
    public function accept(ChatOffer $offer, User $student, ?string $slot = null): ChatOffer
    {
        $this->assertRecipient($offer, $student);

        return DB::transaction(function () use ($offer, $student, $slot) {
            $offer = ChatOffer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            $offer = $this->expireIfDue($offer);

            if ($offer->status === ChatOffer::ACCEPTED) {
                return $offer; // idempotent: accepting twice changes nothing and books nothing twice
            }
            $this->assertPending($offer);

            if ($offer->kind === ChatOffer::KIND_BOOKING) {
                $slot = trim((string) $slot);
                if ($slot === '' || ! in_array($slot, (array) $offer->slots, true)) {
                    throw ValidationException::withMessages(['slot' => 'Choose one of the offered time slots.']);
                }

                $profile = MentorProfile::where('user_id', $offer->created_by)->first();
                if (! $profile) {
                    throw new HttpResponseException(response()->json(['message' => 'This provider is not available.', 'code' => 'PROVIDER_UNAVAILABLE'], 422));
                }
                // The price on the card is the provider's price: if it changed since, the offer must be sent again.
                $live = (int) ($offer->session_type === 'chat' ? $profile->chat_price_cents : $profile->zoom_price_cents);
                if ($live !== (int) $offer->price_cents) {
                    throw new HttpResponseException(response()->json([
                        'message' => 'The price changed since this offer was sent. Ask the provider to send a new offer.',
                        'code' => 'OFFER_PRICE_CHANGED',
                    ], 409));
                }

                [$date, $time] = explode(' ', $slot, 2);
                $session = $this->booking->book(
                    $student, $profile, $date, $time, (string) $offer->session_type, (int) $offer->duration_minutes,
                    $offer->title, $offer->description, confirmed: true,
                );
                $offer->forceFill(['selected_slot' => $slot, 'session_id' => $session->id]);
            }

            $from = $offer->status;
            $offer->forceFill(['status' => ChatOffer::ACCEPTED, 'responded_at' => now()])->save();
            // A message-package offer only creates a pending_payment package: nothing is granted without a confirmed payment.
            app(ChatPackageService::class)->createPendingFor($offer);
            $this->record($offer, $student, 'accepted', $from, ChatOffer::ACCEPTED, array_filter([
                'slot' => $offer->selected_slot, 'session_id' => $offer->session_id,
            ]));
            DB::afterCommit(fn () => $this->notifications->chatOfferResponded($offer->load(['creator', 'recipient', 'conversation']), 'accepted'));

            return $offer;
        });
    }

    public function decline(ChatOffer $offer, User $student): ChatOffer
    {
        $this->assertRecipient($offer, $student);

        return $this->close($offer, $student, ChatOffer::DECLINED, 'declined');
    }

    /** The provider withdraws their own pending offer. */
    public function cancel(ChatOffer $offer, User $provider): ChatOffer
    {
        abort_unless($offer->created_by === $provider->id, 403, 'Only the provider who sent this offer can cancel it.');

        return $this->close($offer, $provider, ChatOffer::CANCELLED, 'cancelled');
    }

    private function close(ChatOffer $offer, User $actor, string $to, string $action): ChatOffer
    {
        return DB::transaction(function () use ($offer, $actor, $to, $action) {
            $offer = ChatOffer::whereKey($offer->id)->lockForUpdate()->firstOrFail();
            $offer = $this->expireIfDue($offer);

            if ($offer->status === $to) {
                return $offer; // idempotent
            }
            $this->assertPending($offer);

            $from = $offer->status;
            $offer->forceFill(['status' => $to, 'responded_at' => now()])->save();
            $this->record($offer, $actor, $action, $from, $to);
            DB::afterCommit(fn () => $this->notifications->chatOfferResponded($offer->load(['creator', 'recipient', 'conversation']), $action));

            return $offer;
        });
    }

    /** Offers have no background job (the Scheduler is off): a due offer is expired the moment anyone looks at it. */
    public function expireIfDue(ChatOffer $offer): ChatOffer
    {
        if ($offer->status === ChatOffer::PENDING && $offer->expires_at && $offer->expires_at->isPast()) {
            $offer->forceFill(['status' => ChatOffer::EXPIRED, 'responded_at' => now()])->save();
            $this->record($offer, null, 'expired', ChatOffer::PENDING, ChatOffer::EXPIRED);
        }

        return $offer;
    }

    // ------------------------------------------------------------------ guards

    private function assertProviderMayOffer(User $provider, Conversation $conversation): void
    {
        abort_unless($provider->role === 'mentor' && $conversation->mentor_id === $provider->id, 403, 'Only the provider in this conversation can send offers.');
        $this->access->assertActive($provider);
        abort_unless(
            User::whereKey($conversation->student_id)->where('status', 'active')->exists(),
            403,
            'This account is no longer available.',
        );
    }

    private function assertRecipient(ChatOffer $offer, User $user): void
    {
        abort_unless($offer->recipient_id === $user->id, 403, 'This offer was not sent to you.');
    }

    private function assertPending(ChatOffer $offer): void
    {
        if ($offer->status !== ChatOffer::PENDING) {
            throw new HttpResponseException(response()->json([
                'message' => 'This offer is '.$offer->status.' and can no longer be changed.',
                'code' => 'OFFER_NOT_PENDING',
                'status' => $offer->status,
            ], 409));
        }
    }

    private function record(ChatOffer $offer, ?User $actor, string $action, ?string $from, ?string $to, array $meta = []): void
    {
        ChatOfferEvent::create([
            'chat_offer_id' => $offer->id,
            'actor_id' => $actor?->id,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'meta' => $meta ?: null,
            'created_at' => now(),
        ]);
    }

    private function clean(?string $value, int $max): ?string
    {
        $value = trim(strip_tags((string) $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** Short thread label for an offer, in the recipient's language. */
    private function offerLabel(ChatOffer $offer, ?string $locale): string
    {
        $key = $offer->kind === ChatOffer::KIND_BOOKING ? 'booking' : ($offer->message_quantity ? 'package' : 'payment');
        $labels = [
            'ar' => ['booking' => 'عرض حجز', 'package' => 'باقة رسائل', 'payment' => 'طلب دفع'],
            'he' => ['booking' => 'הצעת הזמנה', 'package' => 'חבילת הודעות', 'payment' => 'בקשת תשלום'],
            'en' => ['booking' => 'Booking offer', 'package' => 'Message package', 'payment' => 'Payment request'],
        ];

        return ($labels[$locale] ?? $labels['en'])[$key];
    }
}
