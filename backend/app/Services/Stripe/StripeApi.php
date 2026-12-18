<?php

namespace App\Services\Stripe;

use App\Integrations\Security\EndpointGuard;
use Illuminate\Http\Client\Response;

/**
 * Thin Stripe REST client (no SDK dependency). Credentials are passed explicitly so the Integration Registry can test CANDIDATE
 * values; application code uses {@see self::fromConfig()}, which reads config('services.stripe.*') only (the resolver fills it).
 * Every request goes through EndpointGuard. The secret key is never logged or returned.
 *
 * Live keys are refused unless the owner has enabled live payments (services.stripe.live_allowed, a Platform Setting).
 */
class StripeApi
{
    public const HOSTS = ['api.stripe.com'];

    public const TOLERANCE_SECONDS = 300;

    public function __construct(
        private readonly string $secretKey,
        private readonly string $apiUrl = 'https://api.stripe.com',
        private readonly int $timeout = 20,
        private readonly ?EndpointGuard $guard = null,
        private readonly bool $liveAllowed = false,
    ) {
    }

    /** The client for one environment (default: the one new payments use). Existing orders/subscriptions pass their OWN mode. */
    public static function fromConfig(?string $mode = null): self
    {
        $mode = StripeEnvironment::isMode($mode) ? $mode : (StripeEnvironment::active() ?? StripeEnvironment::selected());

        return new self(StripeEnvironment::secret($mode), rtrim((string) config('services.stripe.api_url', 'https://api.stripe.com'), '/'), (int) config('services.stripe.timeout', 20), null, StripeEnvironment::liveAllowed());
    }

    /** The integration is on and the selected environment can take payments. Does not prove the key works. */
    public static function isConfigured(): bool
    {
        return StripeEnvironment::active() !== null;
    }

    /** test | live | invalid, from the key prefix (sk_/rk_ + test|live). */
    public static function modeOf(string $key): string
    {
        if (preg_match('/^(sk|rk)_test_[A-Za-z0-9]{8,}$/', $key)) {
            return 'test';
        }
        if (preg_match('/^(sk|rk)_live_[A-Za-z0-9]{8,}$/', $key)) {
            return 'live';
        }

        return 'invalid';
    }

    public function mode(): string
    {
        return self::modeOf($this->secretKey);
    }

    private function guard(): EndpointGuard
    {
        return $this->guard ?? app(EndpointGuard::class);
    }

    /**
     * @param  array<string,mixed>  $params  nested arrays are encoded the Stripe way (a[b][0][c]=d)
     */
    public function request(string $method, string $path, array $params = [], ?string $idempotencyKey = null): Response
    {
        if ($this->mode() === 'invalid') {
            throw new StripeApiException('The Stripe secret key is missing or malformed.', 0, 'invalid_key');
        }
        if ($this->mode() === 'live' && ! $this->liveAllowed) {
            throw new StripeApiException('Live Stripe payments are disabled. Use a test-mode key until the owner approves live payments.', 0, 'live_disabled');
        }
        $url = rtrim($this->apiUrl, '/').'/v1/'.ltrim($path, '/');
        $http = $this->guard()->client($url, self::HOSTS)->withToken($this->secretKey)->acceptJson()->timeout($this->timeout)
            ->withHeaders(['Stripe-Version' => '2024-06-20']);
        if ($idempotencyKey !== null) {
            $http = $http->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }
        $method = strtoupper($method);
        $response = match ($method) {
            'GET' => $http->get($url, $params),
            'POST' => $http->asForm()->post($url, $params),
            'DELETE' => $http->asForm()->delete($url, $params),
            default => throw new \InvalidArgumentException('Unsupported method.'),
        };

        return $response;
    }

    /** @return array<string,mixed> */
    private function ok(Response $r, string $what): array
    {
        if (! $r->successful()) {
            throw new StripeApiException('Stripe refused: '.$what.'.', $r->status(), (string) $r->json('error.code', $r->json('error.type', '')), mb_substr((string) $r->json('error.message', ''), 0, 200));
        }

        return (array) $r->json();
    }

    /** @return array<string,mixed> */
    public function balance(): array
    {
        return $this->ok($this->request('GET', 'balance'), 'balance');
    }

    /** @return array<string,mixed> */
    public function createCustomer(string $email, string $name, array $metadata, string $idempotencyKey): array
    {
        return $this->ok($this->request('POST', 'customers', ['email' => $email, 'name' => $name, 'metadata' => $metadata], $idempotencyKey), 'customer');
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public function createCheckoutSession(array $params, string $idempotencyKey): array
    {
        return $this->ok($this->request('POST', 'checkout/sessions', $params, $idempotencyKey), 'checkout session');
    }

    /** @return array<string,mixed> */
    public function retrieveCheckoutSession(string $id): array
    {
        return $this->ok($this->request('GET', 'checkout/sessions/'.rawurlencode($id), ['expand' => ['payment_intent.latest_charge', 'invoice']]), 'checkout session');
    }

    /** @return array<string,mixed> */
    public function expireCheckoutSession(string $id): array
    {
        return $this->ok($this->request('POST', 'checkout/sessions/'.rawurlencode($id).'/expire'), 'expire session');
    }

    /** @return array<string,mixed> */
    public function createRefund(string $paymentIntentId, int $amountMinor, string $idempotencyKey, array $metadata = []): array
    {
        return $this->ok($this->request('POST', 'refunds', ['payment_intent' => $paymentIntentId, 'amount' => $amountMinor, 'metadata' => $metadata], $idempotencyKey), 'refund');
    }

    /** @return array<string,mixed> Connect Express account for a provider (only called while payouts are enabled). */
    public function createConnectAccount(string $email, ?string $country, array $metadata, string $idempotencyKey): array
    {
        $params = ['type' => 'express', 'email' => $email, 'metadata' => $metadata, 'capabilities' => ['transfers' => ['requested' => true]]];
        if ($country) {
            $params['country'] = $country;
        }

        return $this->ok($this->request('POST', 'accounts', $params, $idempotencyKey), 'connect account');
    }

    /** @return array<string,mixed> */
    public function retrieveConnectAccount(string $id): array
    {
        return $this->ok($this->request('GET', 'accounts/'.rawurlencode($id)), 'connect account');
    }

    /** @return array<string,mixed> */
    public function createAccountLink(string $accountId, string $returnUrl, string $refreshUrl): array
    {
        return $this->ok($this->request('POST', 'account_links', ['account' => $accountId, 'type' => 'account_onboarding', 'return_url' => $returnUrl, 'refresh_url' => $refreshUrl]), 'account link');
    }

    /** @return array<string,mixed> */
    public function createTransfer(string $accountId, int $amountMinor, string $currency, string $idempotencyKey, array $metadata = []): array
    {
        return $this->ok($this->request('POST', 'transfers', ['destination' => $accountId, 'amount' => $amountMinor, 'currency' => strtolower($currency), 'metadata' => $metadata], $idempotencyKey), 'transfer');
    }

    /** @return array<string,mixed> */
    public function retrieveSubscription(string $id): array
    {
        return $this->ok($this->request('GET', 'subscriptions/'.rawurlencode($id)), 'subscription');
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public function updateSubscription(string $id, array $params, string $idempotencyKey): array
    {
        return $this->ok($this->request('POST', 'subscriptions/'.rawurlencode($id), $params, $idempotencyKey), 'subscription update');
    }

    /** @return array<string,mixed> */
    public function cancelSubscription(string $id): array
    {
        return $this->ok($this->request('DELETE', 'subscriptions/'.rawurlencode($id)), 'subscription cancel');
    }

    /** @return array<string,mixed> */
    public function createPortalSession(string $customerId, string $returnUrl): array
    {
        return $this->ok($this->request('POST', 'billing_portal/sessions', ['customer' => $customerId, 'return_url' => $returnUrl]), 'billing portal');
    }

    /**
     * Verifies a Stripe-Signature header ("t=...,v1=...") against the raw body. Constant time; rejects stale timestamps and
     * replays outside the tolerance window. Several v1 values are allowed (secret rotation).
     */
    public static function verifySignature(string $rawBody, string $header, string $secret, ?int $now = null): bool
    {
        if ($secret === '' || $header === '') {
            return false;
        }
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't' && ctype_digit($v)) {
                $timestamp = (int) $v;
            } elseif ($k === 'v1' && $v !== '') {
                $signatures[] = $v;
            }
        }
        if ($timestamp === null || $signatures === [] || abs(($now ?? time()) - $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
        foreach ($signatures as $sig) {
            if (hash_equals($expected, $sig)) {
                return true;
            }
        }

        return false;
    }

    /** Builds a header for tests and the self-test of Admin > Integrations. */
    public static function signatureHeader(string $rawBody, string $secret, ?int $timestamp = null): string
    {
        $t = $timestamp ?? time();

        return 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$rawBody, $secret);
    }
}
