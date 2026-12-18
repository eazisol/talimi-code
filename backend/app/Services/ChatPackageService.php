<?php

namespace App\Services;

use App\Models\ChatMessagePackage;
use App\Models\ChatOffer;
use App\Models\ConversationMessage;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Chat message packages (paid chat offers sold as "N messages").
 *
 * Safety rules, all enforced here:
 *  - accepting an offer only creates a `pending_payment` package: nothing is granted;
 *  - `activateAfterConfirmedPayment` refuses unless payment confirmation is enabled, which stays off while real payments are disabled;
 *  - consumption is blocked until the client confirms the counting rule (config chat_packages.counting_rule);
 *  - a package never goes below zero and becomes `exhausted` at zero.
 */
class ChatPackageService
{
    public function createPendingFor(ChatOffer $offer): ?ChatMessagePackage
    {
        if ($offer->kind !== ChatOffer::KIND_PAYMENT || ! $offer->message_quantity) {
            return null;
        }

        return ChatMessagePackage::firstOrCreate(['chat_offer_id' => $offer->id], [
            'conversation_id' => $offer->conversation_id,
            'student_id' => $offer->recipient_id,
            'provider_id' => $offer->created_by,
            'total_messages' => $offer->message_quantity,
            'used_messages' => 0,
            'status' => ChatMessagePackage::PENDING_PAYMENT,
        ]);
    }

    /** Called only by a future verified payment confirmation. Never reachable from an API route today. */
    public function activateAfterConfirmedPayment(ChatMessagePackage $package, string $paymentReference): ChatMessagePackage
    {
        if (! config('chat_packages.payment_confirmation_enabled', false)) {
            throw new RuntimeException('Payments are not active: a message package cannot be activated.');
        }
        if ($package->status !== ChatMessagePackage::PENDING_PAYMENT) {
            return $package;
        }
        $package->update(['status' => ChatMessagePackage::ACTIVE, 'payment_reference' => mb_substr($paymentReference, 0, 80), 'activated_at' => now()]);

        return $package;
    }

    /**
     * A VERIFIED Stripe payment (amount and currency matched the frozen order, signature checked) activates the package. This does not
     * start any message counting: that stays blocked until the client confirms the counting rule.
     */
    public function activateAfterStripePayment(ChatMessagePackage $package, string $paymentReference): ChatMessagePackage
    {
        if ($package->status !== ChatMessagePackage::PENDING_PAYMENT) {
            return $package;
        }
        $package->update(['status' => ChatMessagePackage::ACTIVE, 'payment_reference' => mb_substr($paymentReference, 0, 80), 'activated_at' => now()]);

        return $package;
    }

    /** A fully refunded package stops being usable (nothing already used is reversed). */
    public function cancelAfterFullRefund(ChatMessagePackage $package): void
    {
        if (in_array($package->status, [ChatMessagePackage::ACTIVE, ChatMessagePackage::PENDING_PAYMENT], true)) {
            $package->update(['status' => ChatMessagePackage::CANCELLED]);
        }
    }

    /** Count one sent message against an ACTIVE package when the (client-confirmed) counting rule says it counts. */
    public function recordMessage(ConversationMessage $message): void
    {
        $rule = config('chat_packages.counting_rule');
        if (! in_array($rule, ['student_messages', 'provider_replies'], true) || $message->chat_offer_id !== null) {
            return; // blocked until confirmed, and offer cards never count
        }

        DB::transaction(function () use ($message, $rule) {
            $package = ChatMessagePackage::where('conversation_id', $message->conversation_id)->where('status', ChatMessagePackage::ACTIVE)
                ->oldest('id')->lockForUpdate()->first();
            if (! $package) {
                return;
            }
            $counts = $rule === 'student_messages' ? $message->sender_id === $package->student_id : $message->sender_id === $package->provider_id;
            if (! $counts || $package->remaining() <= 0) {
                return;
            }
            $package->used_messages++;
            if ($package->remaining() === 0) {
                $package->status = ChatMessagePackage::EXHAUSTED;
            }
            $package->save();
        });
    }

    public function describe(?ChatMessagePackage $p): ?array
    {
        if (! $p) {
            return null;
        }

        return [
            'status' => $p->status,
            'total' => $p->total_messages,
            'used' => $p->used_messages,
            'remaining' => $p->remaining(),
            'active' => $p->status === ChatMessagePackage::ACTIVE,
            'counting_rule_confirmed' => in_array(config('chat_packages.counting_rule'), ['student_messages', 'provider_replies'], true),
        ];
    }
}
