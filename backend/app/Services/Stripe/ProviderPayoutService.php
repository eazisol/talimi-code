<?php

namespace App\Services\Stripe;

use App\Models\ProviderLedgerEntry;
use App\Models\ProviderPayoutAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Stripe Connect payout PREPARATION. Everything that moves money or creates an account at Stripe is refused while
 * billing.payouts.enabled is off (the default). Eligibility (account country, KYC, who is paid, when) and the financial
 * policy are open owner decisions: nothing here decides them. Test and live accounts are separate (stripe_mode).
 * A transfer is idempotent: one ledger 'payout' row per provider+currency+sequence, and the Stripe call carries the same key.
 */
class ProviderPayoutService
{
    public function __construct(private readonly ProviderLedger $ledger) {}

    /** Why no payout action can run right now (empty = allowed). @return array<int,string> */
    public function blockers(): array
    {
        $b = [];
        if (! config('billing.payouts.enabled')) {
            $b[] = 'payouts_disabled';
        }
        if (StripeEnvironment::active() === null) {
            $b[] = 'stripe_environment_not_ready';
        }

        return $b;
    }

    public function account(User $provider, string $mode): ?ProviderPayoutAccount
    {
        return ProviderPayoutAccount::where('user_id', $provider->id)->where('stripe_mode', $mode)->first();
    }

    /** @return array{url: string} a one-time Stripe onboarding link for the provider's own connected account */
    public function onboardingLink(User $provider, ?string $country = null): array
    {
        if ($this->blockers() !== []) {
            throw new StripeApiException('Provider payouts are not enabled.');
        }
        $mode = (string) StripeEnvironment::active();
        $api = StripeApi::fromConfig($mode);
        $acct = $this->account($provider, $mode);
        if (! $acct || ! $acct->stripe_account_id) {
            $created = $api->createConnectAccount((string) $provider->email, $country, ['user_id' => (string) $provider->id], 'connect-account-'.$mode.'-'.$provider->id);
            $acct = ProviderPayoutAccount::updateOrCreate(['user_id' => $provider->id, 'stripe_mode' => $mode], ['stripe_account_id' => (string) $created['id'], 'country' => $created['country'] ?? $country, 'status' => 'onboarding']);
        }
        $base = rtrim((string) config('app.frontend_url'), '/');
        $link = $api->createAccountLink((string) $acct->stripe_account_id, $base.'/mentor/earnings?connect=return', $base.'/mentor/earnings?connect=refresh');

        return ['url' => (string) $link['url']];
    }

    /** Apply an `account.updated` event (or a retrieved account) to the matching local account. Never creates one. */
    public function syncAccount(array $stripeAccount, string $mode): bool
    {
        $acct = ProviderPayoutAccount::where('stripe_account_id', (string) ($stripeAccount['id'] ?? ''))->where('stripe_mode', $mode)->first();
        if (! $acct) {
            return false;
        }
        $submitted = (bool) ($stripeAccount['details_submitted'] ?? false);
        $payouts = (bool) ($stripeAccount['payouts_enabled'] ?? false);
        $acct->update([
            'details_submitted' => $submitted,
            'charges_enabled' => (bool) ($stripeAccount['charges_enabled'] ?? false),
            'payouts_enabled' => $payouts,
            'country' => $stripeAccount['country'] ?? $acct->country,
            'status' => $submitted && $payouts ? 'active' : ($submitted ? 'restricted' : 'onboarding'),
        ]);

        return true;
    }

    /**
     * Transfer the provider's available balance in one currency. Returns the amount sent (minor units); 0 when nothing is due.
     *
     * Safe against concurrency and ambiguous failures:
     *  1. In ONE short transaction the provider's account row is locked (serialises concurrent requests for the same provider),
     *     an already PENDING payout of that currency is reused (same amount, same idempotency key), otherwise a pending payout row
     *     is booked for the whole available balance (a pending row already reserves the money, so it can never be paid twice).
     *  2. The Stripe call runs AFTER the commit with the row's entry_key as the Idempotency-Key.
     *  3. Success -> paid (+ transfer id). A definite refusal (4xx) -> failed: the reservation is released.
     *     Anything ambiguous (timeout, connection error, 5xx, 429/409) leaves the row pending: a retry sends the SAME key and amount,
     *     so Stripe returns the original transfer instead of creating a second one.
     */
    public function transferAvailable(User $provider, string $currency): int
    {
        if ($this->blockers() !== []) {
            throw new StripeApiException('Provider payouts are not enabled.');
        }
        $mode = (string) StripeEnvironment::active();
        $currency = strtoupper($currency);
        $payout = DB::transaction(function () use ($provider, $currency, $mode) {
            $acct = ProviderPayoutAccount::where('user_id', $provider->id)->where('stripe_mode', $mode)->lockForUpdate()->first();
            if (! $acct || $acct->status !== 'active' || ! $acct->payouts_enabled || ! $acct->stripe_account_id) {
                throw new StripeApiException('The provider payout account is not active.');
            }
            $pending = ProviderLedgerEntry::where('provider_id', $provider->id)->where('currency', $currency)->where('type', 'payout')->where('status', 'pending')
                ->where('entry_key', 'like', 'payout-'.$mode.'-%')->first();
            if ($pending) {
                return [$pending, $acct];
            }
            $balance = $this->ledger->balance($provider->id, $currency);
            if ($balance['available'] <= 0) {
                return [null, $acct];
            }
            $row = ProviderLedgerEntry::create(['provider_id' => $provider->id, 'order_id' => null, 'type' => 'payout', 'amount_minor' => -$balance['available'], 'currency' => $currency,
                'status' => 'pending', 'available_at' => now(), 'entry_key' => 'payout-'.$mode.'-'.$provider->id.'-'.$currency.'-'.bin2hex(random_bytes(6))]);

            return [$row, $acct];
        });
        [$row, $acct] = $payout;
        if (! $row) {
            return 0;
        }
        $amount = -(int) $row->amount_minor;
        try {
            $t = StripeApi::fromConfig($mode)->createTransfer((string) $acct->stripe_account_id, $amount, $currency, (string) $row->entry_key, ['provider_id' => (string) $provider->id]);
        } catch (StripeApiException $e) {
            if ($e->status >= 400 && $e->status < 500 && ! in_array($e->status, [409, 429], true)) {
                $row->update(['status' => 'failed']); // definite refusal: release the reservation
            }
            throw $e; // ambiguous failures keep the pending row so a retry is idempotent
        }
        $row->update(['status' => 'paid', 'stripe_transfer_id' => (string) ($t['id'] ?? '')]);

        return $amount;
    }
}
