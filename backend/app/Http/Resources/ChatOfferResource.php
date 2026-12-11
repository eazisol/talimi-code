<?php

namespace App\Http\Resources;

use App\Models\ChatOffer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** What a participant sees of an offer card. No payment fields exist: an offer is never "paid". */
class ChatOfferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var ChatOffer $o */
        $o = $this->resource;
        $viewer = $request->user()?->id;

        return [
            'id' => $o->id,
            'conversation_id' => $o->conversation_id,
            'kind' => $o->kind,
            // An overdue pending offer reads as expired even before the next write marks it.
            'status' => $o->status === ChatOffer::PENDING && $o->expires_at?->isPast() ? ChatOffer::EXPIRED : $o->status,
            'title' => $o->title,
            'description' => $o->description,
            'session_type' => $o->session_type,
            'duration_minutes' => $o->duration_minutes,
            'amount_cents' => $o->price_cents,
            'message_quantity' => $o->message_quantity,
            'package' => $o->message_quantity ? app(\App\Services\ChatPackageService::class)->describe($o->package) : null,
            'currency' => $o->currency,
            'currency_confirmed' => $o->currency !== null,
            'slots' => $o->kind === ChatOffer::KIND_BOOKING ? $o->slots : null,
            'timezone' => $o->timezone,
            'selected_slot' => $o->selected_slot,
            'session_id' => $o->session_id,
            'expires_at' => $o->expires_at?->toIso8601String(),
            'responded_at' => $o->responded_at?->toIso8601String(),
            'created_at' => $o->created_at?->toIso8601String(),
            'created_by' => $o->created_by,
            'can_respond' => $viewer === $o->recipient_id && $o->status === ChatOffer::PENDING && ! $o->expires_at?->isPast(),
            'can_cancel' => $viewer === $o->created_by && $o->status === ChatOffer::PENDING && ! $o->expires_at?->isPast(),
            // the payment rules are not decided yet: say so in the data, not only in the UI
            // true only after a verified Stripe payment of this offer
            'payment_processed' => $paid = $o->kind === ChatOffer::KIND_PAYMENT && \App\Models\Order::where('chat_offer_id', $o->id)->whereIn('status', ['paid', 'partially_refunded', 'refunded'])->exists(),
            'paid' => $paid,
            'can_pay' => $viewer === $o->recipient_id && $o->kind === ChatOffer::KIND_PAYMENT && $o->status === ChatOffer::ACCEPTED && ! $paid
                && (bool) config('billing.stripe.chat_packages', true) && \App\Services\Stripe\StripeEnvironment::active() !== null,
        ];
    }
}
