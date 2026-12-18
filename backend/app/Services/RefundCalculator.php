<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Refund amounts from the STORED pricing snapshot of the original transaction (CheckoutCalculator::breakdown()), so a later change of
 * VAT, commission or fee settings never alters an old transaction. Calculation and policy only: nothing is sent to a gateway.
 *
 * Reasons: provider_cancelled | buyer_requested | session_completed | chat_package (unused share via $unusedShareBps).
 * Policy comes from Platform Settings (config billing.refunds.*). Eligibility never overrides legal consumer rights: a refused result
 * for a held session is "manual_review" or "not_eligible" for an administrator to decide, never a silent denial.
 */
final class RefundCalculator
{
    public const REASONS = ['provider_cancelled', 'buyer_requested', 'session_completed', 'chat_package'];

    /**
     * @param  array<string, mixed>  $original  breakdown from CheckoutCalculator
     * @return array<string, mixed>
     */
    public function quote(array $original, string $reason, ?\DateTimeInterface $paidAt = null, ?\DateTimeInterface $now = null, int $unusedShareBps = 10000): array
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new InvalidArgumentException('Unknown refund reason.');
        }
        $now ??= now();
        $p = (array) config('billing.refunds', []);
        $decision = 'refund';
        $note = null;
        $shareBps = 10000;

        switch ($reason) {
            case 'provider_cancelled':
                if (! ($p['provider_cancel_full_refund'] ?? true)) {
                    $decision = 'manual_review';
                    $note = 'Provider cancellations are set to manual review.';
                }
                break;
            case 'session_completed':
                $decision = ($p['completed_session'] ?? 'none') === 'manual_review' ? 'manual_review' : 'not_eligible';
                $note = 'The session was held. Legal consumer rights and dispute rules are decided by an administrator.';
                break;
            case 'chat_package':
                $rule = $p['chat_package'] ?? 'manual_review';
                $decision = match ($rule) {
                    'none' => 'not_eligible',
                    'unused_proportional' => 'refund',
                    default => 'manual_review',
                };
                $shareBps = $rule === 'unused_proportional' ? max(0, min(10000, $unusedShareBps)) : 10000;
                break;
            default: // buyer_requested
                $window = (int) ($p['window_days'] ?? 7);
                if ($paidAt !== null && $now->getTimestamp() > $paidAt->getTimestamp() + $window * 86400) {
                    $decision = 'not_eligible';
                    $note = 'The refund window of '.$window.' days has passed.';
                }
        }

        $net = (int) $original['price_net_minor'];
        $vat = (int) $original['vat_minor'];
        $proc = (int) ($original['processing_fee_minor'] ?? 0) + (int) ($original['processing_fee_vat_minor'] ?? 0);
        $commission = (int) $original['platform_commission_minor'];
        $refundNet = intdiv(2 * $net * $shareBps + 10000, 20000);
        $refundVat = intdiv(2 * $vat * $shareBps + 10000, 20000);
        $refundProc = ($p['processing_fee'] ?? 'not_refunded') === 'refunded' ? intdiv(2 * $proc * $shareBps + 10000, 20000) : 0;

        $reversal = match ($p['commission_reversal'] ?? 'proportional') {
            'full' => $commission,
            'none' => 0,
            default => $net > 0 ? min($commission, intdiv(2 * $commission * $refundNet + $net, 2 * $net)) : 0,
        };

        $eligible = $decision === 'refund';

        return [
            'decision' => $decision, // refund | manual_review | not_eligible
            'note' => $note,
            'currency' => $original['currency'],
            'buyer_refund_minor' => $eligible ? $refundNet + $refundVat + $refundProc : 0,
            'refund_price_minor' => $eligible ? $refundNet : 0,
            'refund_vat_minor' => $eligible ? $refundVat : 0,
            'refund_processing_fee_minor' => $eligible ? $refundProc : 0,
            'commission_returned_minor' => $eligible ? $reversal : 0,
            'provider_clawback_minor' => $eligible ? max(0, $refundNet - $reversal) : 0,
            'share_bps' => $shareBps,
            'policy' => $p,
            'provisional' => true,
        ];
    }
}
