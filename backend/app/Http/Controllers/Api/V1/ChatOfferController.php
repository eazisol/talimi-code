<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ChatOfferResource;
use App\Models\ChatOffer;
use App\Models\Conversation;
use App\Models\MentorProfile;
use App\Services\ChatOfferService;
use App\Services\MentorSlotService;
use App\Services\ProviderAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Provider booking offers and payment requests inside a conversation (see ChatOfferService). No payment is ever processed here.
 */
class ChatOfferController extends Controller
{
    public function __construct(
        private readonly ChatOfferService $offers,
        private readonly MentorSlotService $slots,
        private readonly ProviderAccess $access,
    ) {
    }

    /** GET /conversations/{id}/offers: every offer of the thread, for its two participants only. */
    public function index(Request $request, int $id): JsonResponse
    {
        $conversation = $this->conversationFor($request, $id);
        $offers = ChatOffer::where('conversation_id', $conversation->id)->orderByDesc('id')->limit(50)->get()
            ->map(fn (ChatOffer $o) => $this->offers->expireIfDue($o));

        return response()->json(['data' => ChatOfferResource::collection($offers)]);
    }

    /**
     * GET /conversations/{id}/offer-slots: the provider's real bookable slots (next 14 days) to build a booking offer from.
     * Provider only; nothing is invented, it is the same availability the booking screen uses.
     */
    public function slots(Request $request, int $id): JsonResponse
    {
        $conversation = $this->conversationFor($request, $id);
        abort_unless($request->user()->role === 'mentor' && $conversation->mentor_id === $request->user()->id, 403);
        $this->access->assertActive($request->user());

        $profile = MentorProfile::where('user_id', $request->user()->id)->firstOrFail();

        return response()->json(['data' => [
            'timezone' => $this->slots->zoneFor($profile),
            'days' => $this->slots->upcoming($profile, 14),
            'prices' => ['zoom' => (int) $profile->zoom_price_cents, 'chat' => (int) $profile->chat_price_cents],
        ]]);
    }

    /** POST /conversations/{id}/offers (provider only). Send an Idempotency-Key header to make a retry safe. */
    public function store(Request $request, int $id): JsonResponse
    {
        $conversation = $this->conversationFor($request, $id);
        if (is_string($request->input('currency'))) {
            $request->merge(['currency' => strtoupper($request->input('currency'))]);
        }
        $data = $request->validate([
            'kind' => ['required', Rule::in([ChatOffer::KIND_BOOKING, ChatOffer::KIND_PAYMENT])],
            'title' => ['nullable', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['required_if:kind,booking', 'nullable', 'in:zoom,chat'],
            'duration_minutes' => ['required_if:kind,booking', 'nullable', 'integer', 'min:15', 'max:180'],
            'slots' => ['required_if:kind,booking', 'nullable', 'array', 'min:1', 'max:'.ChatOfferService::maxSlots()],
            'slots.*' => ['string', 'max:20'],
            'amount_cents' => ['required_if:kind,payment', 'nullable', 'integer', 'min:1', 'max:'.ChatOfferService::maxAmountCents()],
            'message_quantity' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('chat_packages.max_messages', 1000)],
            'currency' => ['nullable', \Illuminate\Validation\Rule::in((array) config('billing.currencies', ['USD', 'ILS']))], // buyer currency chosen by the provider; never converted
        ]);
        $key = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');

        [$offer, $created] = $data['kind'] === ChatOffer::KIND_BOOKING
            ? $this->offers->createBookingOffer($request->user(), $conversation, $data, $key)
            : $this->offers->createPaymentOffer($request->user(), $conversation, $data, $key);

        return response()->json(['data' => new ChatOfferResource($offer)], $created ? 201 : 200);
    }

    /** POST /offers/{id}/accept (the student). Booking offers need {slot}. */
    public function accept(Request $request, int $id): JsonResponse
    {
        $offer = $this->offerFor($request, $id);
        $data = $request->validate(['slot' => ['nullable', 'string', 'max:20']]);

        return response()->json(['data' => new ChatOfferResource($this->offers->accept($offer, $request->user(), $data['slot'] ?? null)->fresh())]);
    }

    /** POST /offers/{id}/decline (the student). */
    public function decline(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => new ChatOfferResource($this->offers->decline($this->offerFor($request, $id), $request->user())->fresh())]);
    }

    /** POST /offers/{id}/cancel (the provider who sent it). */
    public function cancel(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => new ChatOfferResource($this->offers->cancel($this->offerFor($request, $id), $request->user())->fresh())]);
    }

    /** GET /offers/{id}/history: the audit trail, for the two participants. */
    public function history(Request $request, int $id): JsonResponse
    {
        $offer = $this->offerFor($request, $id);

        return response()->json(['data' => $offer->events()->with('actor:id,name')->get()->map(fn ($e) => [
            'id' => $e->id,
            'action' => $e->action,
            'from_status' => $e->from_status,
            'to_status' => $e->to_status,
            'actor' => $e->actor?->name,
            'created_at' => $e->created_at?->toIso8601String(),
        ])]);
    }

    private function conversationFor(Request $request, int $id): Conversation
    {
        $conversation = Conversation::findOrFail($id);
        abort_unless($conversation->includes($request->user()->id), 403);

        return $conversation;
    }

    private function offerFor(Request $request, int $id): ChatOffer
    {
        $offer = ChatOffer::findOrFail($id);
        abort_unless($offer->created_by === $request->user()->id || $offer->recipient_id === $request->user()->id, 403);

        return $offer;
    }
}
