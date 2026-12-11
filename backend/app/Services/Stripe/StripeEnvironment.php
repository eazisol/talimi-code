<?php

namespace App\Services\Stripe;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The two Stripe environments (test and live) and the rules that keep them apart.
 *
 * Credentials live in config('services.stripe.test.*') and config('services.stripe.live.*') (filled by the Integration Registry
 * from two separate encrypted field sets). services.stripe.mode is the environment NEW payments use; every existing order,
 * subscription, customer and refund keeps the environment it was created in. LIVE is usable only when ALL hold:
 *   1. the owner switched on Platform Setting "Allow LIVE Stripe payments" (services.stripe.live_allowed),
 *   2. all live credentials are saved,
 *   3. the live key passed a connection check and a signed live webhook was received (verification rows bound to the key fingerprints).
 */
final class StripeEnvironment
{
    public const MODES = ['test', 'live'];

    public static function isMode(?string $mode): bool
    {
        return in_array($mode, self::MODES, true);
    }

    public static function secret(string $mode): string
    {
        return (string) config("services.stripe.$mode.secret_key", '');
    }

    public static function webhookSecret(string $mode): string
    {
        return (string) config("services.stripe.$mode.webhook_secret", '');
    }

    public static function publishable(string $mode): string
    {
        return (string) config("services.stripe.$mode.publishable_key", '');
    }

    /** The environment the administrator selected for new payments (never live-by-accident: anything else is test). */
    public static function selected(): string
    {
        return config('services.stripe.mode') === 'live' ? 'live' : 'test';
    }

    public static function liveAllowed(): bool
    {
        return (bool) config('services.stripe.live_allowed', false);
    }

    public static function fingerprint(string $value): string
    {
        return substr(hash_hmac('sha256', $value, (string) config('app.key')), 0, 32);
    }

    /** The credentials for the mode exist and are of that mode. */
    public static function credentialsPresent(string $mode): bool
    {
        return StripeApi::modeOf(self::secret($mode)) === $mode && self::webhookSecret($mode) !== '';
    }

    public static function recordVerification(string $mode, string $kind, string $secretValue): void
    {
        if (! self::isMode($mode) || $secretValue === '' || ! Schema::hasTable('stripe_verifications')) {
            return;
        }
        DB::table('stripe_verifications')->updateOrInsert(['mode' => $mode, 'kind' => $kind], ['fingerprint' => self::fingerprint($secretValue), 'passed_at' => now(), 'updated_at' => now(), 'created_at' => now()]);
    }

    /** A check passed for the CURRENT credential of this mode (changing the key or the webhook secret invalidates it). */
    public static function verified(string $mode, string $kind): bool
    {
        if (! Schema::hasTable('stripe_verifications')) {
            return false;
        }
        $row = DB::table('stripe_verifications')->where('mode', $mode)->where('kind', $kind)->first();
        $value = $kind === 'webhook' ? self::webhookSecret($mode) : self::secret($mode);

        return $row !== null && $value !== '' && hash_equals((string) $row->fingerprint, self::fingerprint($value));
    }

    /** Why live cannot be used yet (empty = ready). @return array<int,string> */
    public static function liveBlockers(): array
    {
        $b = [];
        if (! self::liveAllowed()) {
            $b[] = 'live_not_approved';
        }
        if (! self::credentialsPresent('live')) {
            $b[] = 'live_credentials_missing';
        }
        if (! self::verified('live', 'connection')) {
            $b[] = 'live_connection_unverified';
        }
        if (! self::verified('live', 'webhook')) {
            $b[] = 'live_webhook_unverified';
        }

        return $b;
    }

    /** Can new payments be taken in this environment right now? */
    public static function ready(string $mode): bool
    {
        if (! config('services.stripe.enabled', false) || ! self::credentialsPresent($mode)) {
            return false;
        }

        return $mode === 'test' ? true : self::liveBlockers() === [];
    }

    /** The environment new payments use, or null when it is not ready (never falls back to the other environment). */
    public static function active(): ?string
    {
        $m = self::selected();

        return self::ready($m) ? $m : null;
    }

    /** May an EXISTING object of this environment still be managed (refund, cancel, read)? Needs credentials; live also needs approval. */
    public static function canManage(string $mode): bool
    {
        if (! config('services.stripe.enabled', false) || ! self::credentialsPresent($mode)) {
            return false;
        }

        return $mode === 'test' || self::liveAllowed();
    }
}
