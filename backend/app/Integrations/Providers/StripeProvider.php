<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Security\Redactor;
use App\Integrations\Services\TestContext;
use App\Services\Stripe\StripeApi;
use App\Services\Stripe\StripeApiException;
use App\Services\Stripe\StripeEnvironment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stripe (Checkout, subscriptions, refunds, signed webhooks). TEST MODE FIRST: a live key is refused by StripeApi until the owner turns
 * on payments.stripe_live_allowed in Platform Settings. Business code reads config('services.stripe.*') only; the resolver fills it.
 * Provider-issued secrets (secret key, webhook signing secret) are never revealed after saving.
 */
class StripeProvider extends AbstractProvider
{
    protected ?string $enabledPath = 'services.stripe.enabled';

    public function key(): string
    {
        return 'stripe';
    }

    public function meta(): array
    {
        return [
            'name' => 'Stripe',
            'description' => 'Card payments through Stripe Checkout: student subscriptions (monthly or annual), provider session payments, refunds and signed webhooks. Separate TEST and LIVE environments; live stays disabled until the owner approves it.',
            'category' => 'payments',
            'icon' => 'credit-card',
            'order' => 115,
            'features' => ['stripe_checkout', 'stripe_subscriptions', 'stripe_refunds'],
            'criticality' => 'optional',
            'supports_enable' => true,
            'supports_test' => true,
            'documentation' => 'https://docs.stripe.com/payments/checkout',
            'runtime_updates' => true,
            'external_setup' => 'In the Stripe Dashboard (test mode) copy the secret and publishable keys, add a webhook endpoint with the Talimi URL for the listed events, copy its signing secret here, then run the tests. Repeat in live mode only when the owner approves live payments.',
            'limitations' => 'Live payments stay disabled until the owner approves them. Stripe account country, business verification, ILS settlement and Stripe Connect payouts need owner decisions (see Admin > Payments > Payouts).',
            'schema_version' => 1,
            'status' => 'supported',
            'webhook_path' => '/api/v1/webhooks/stripe',
        ];
    }

    public function fields(): array
    {
        $env = [['value' => 'test', 'label' => 'Test mode'], ['value' => 'live', 'label' => 'Live mode']];
        $f = [
            new Field('active_mode', 'Environment for new payments', 'select', 'Which Stripe environment NEW payments use. Existing payments, customers and subscriptions always stay in the environment they were created in. Live also needs the owner approval in Platform Settings, saved live credentials, a passed live connection check and a verified live webhook.', options: $env, configPath: 'services.stripe.mode', envVar: 'STRIPE_MODE', default: 'test', group: 'environment'),
        ];
        foreach (['test' => 'Test', 'live' => 'Live'] as $mode => $label) {
            $f[] = new Field($mode.'_publishable_key', $label.' publishable key', 'text', 'Safe-to-publish key of this environment (pk_…). Not used for payments; Stripe Checkout is hosted by Stripe.', rules: ['regex:/^pk_'.$mode.'_[A-Za-z0-9]{8,}$/'], configPath: 'services.stripe.'.$mode.'.publishable_key', envVar: 'STRIPE_'.strtoupper($mode).'_PUBLISHABLE_KEY', group: $mode);
            $f[] = new Field($mode.'_secret_key', $label.' secret key', 'secret', 'Stripe secret or restricted key of this environment (sk_… or rk_…). Issued by Stripe: never shown again after saving.', required: $mode === 'test', rules: ['regex:/^(sk|rk)_'.$mode.'_[A-Za-z0-9]{8,}$/'], configPath: 'services.stripe.'.$mode.'.secret_key', envVar: 'STRIPE_'.strtoupper($mode).'_SECRET_KEY', group: $mode);
            $f[] = new Field($mode.'_webhook_secret', $label.' webhook signing secret', 'secret', 'Stripe signs every webhook of this environment with this secret (whsec_…). Talimi rejects any webhook whose signature does not match.', required: $mode === 'test', activation: 'external', setup: 'Stripe Dashboard > Developers > Webhooks > your endpoint > "Signing secret" > Reveal, then paste it here. Test and live endpoints have different secrets.', rules: ['regex:/^whsec_[A-Za-z0-9]{8,}$/'], configPath: 'services.stripe.'.$mode.'.webhook_secret', envVar: 'STRIPE_'.strtoupper($mode).'_WEBHOOK_SECRET', group: $mode);
        }

        return array_merge($f, [
            new Field('statement_descriptor', 'Card statement text', 'text', 'Up to 22 characters shown on the buyer\'s card statement for session payments. Optional.', rules: ['regex:/^[A-Za-z0-9 .\-]{0,22}$/'], configPath: 'services.stripe.statement_descriptor', envVar: 'STRIPE_STATEMENT_DESCRIPTOR', group: 'checkout'),
            new Field('timeout', 'Timeout (seconds)', 'number', '', min: 5, max: 60, configPath: 'services.stripe.timeout', envVar: 'STRIPE_TIMEOUT', default: 20, group: 'limits'),
            new Field('api_url', 'API URL', 'readonly', 'Infrastructure-managed.', editable: false, envVar: 'STRIPE_API_URL', group: 'infrastructure'),
        ]);
    }

    public function extraValidation(array $values): array
    {
        $errors = [];
        foreach (['test', 'live'] as $mode) {
            $sk = (string) ($values[$mode.'_secret_key'] ?? '');
            $pk = (string) ($values[$mode.'_publishable_key'] ?? '');
            if ($sk !== '' && StripeApi::modeOf($sk) !== $mode) {
                $errors[$mode.'_secret_key'] = 'This must be a '.$mode.'-mode key. Test and live keys are never mixed.';
            }
            if ($pk !== '' && ! str_starts_with($pk, 'pk_'.$mode.'_')) {
                $errors[$mode.'_publishable_key'] = 'This must be a '.$mode.'-mode key. Test and live keys are never mixed.';
            }
        }
        if (($values['active_mode'] ?? 'test') === 'live') {
            foreach (['live_secret_key', 'live_webhook_secret'] as $required) {
                if (($values[$required] ?? '') === '') {
                    $errors[$required] = 'Live mode needs the live credentials.';
                }
            }
        }

        return $errors;
    }

    /** Status of each environment, from the ACTIVE configuration (what the platform really uses). */
    public function environments(): array
    {
        $out = [];
        foreach (['test', 'live'] as $mode) {
            $creds = StripeEnvironment::credentialsPresent($mode);
            $rows = [
                ['code' => 'credentials', 'state' => $creds ? 'ok' : 'off'],
                ['code' => 'connection', 'state' => StripeEnvironment::verified($mode, 'connection') ? 'ok' : ($creds ? 'warn' : 'off')],
                ['code' => 'webhook', 'state' => StripeEnvironment::verified($mode, 'webhook') ? 'ok' : ($creds ? 'warn' : 'off')],
            ];
            if ($mode === 'live') {
                array_splice($rows, 1, 0, [['code' => 'approval', 'state' => StripeEnvironment::liveAllowed() ? 'ok' : 'warn']]);
            }
            $out[] = [
                'id' => $mode, 'selected' => StripeEnvironment::selected() === $mode, 'ready' => StripeEnvironment::ready($mode),
                'rows' => $rows, 'blockers' => $mode === 'live' ? StripeEnvironment::liveBlockers() : [],
                'webhook_url' => rtrim((string) config('app.url'), '/').'/api/v1/webhooks/stripe', 'groups' => [$mode],
            ];
        }

        return $out;
    }

    private function modeOfInput(TestContext $context, array $input = []): string
    {
        $m = (string) ($input['mode'] ?? $context->value('active_mode', 'test'));

        return StripeEnvironment::isMode($m) ? $m : 'test';
    }

    private function api(TestContext $context, string $mode): StripeApi
    {
        return new StripeApi((string) $context->value($mode.'_secret_key', ''), rtrim((string) config('services.stripe.api_url', 'https://api.stripe.com'), '/'), (int) $context->value('timeout', 20), $context->guard, StripeEnvironment::liveAllowed());
    }

    /** Check ONE environment's key. Records the passed check against the key's fingerprint. */
    private function checkEnvironment(TestContext $context, string $mode): TestResult
    {
        $key = (string) $context->value($mode.'_secret_key', '');
        $secret = (string) $context->value($mode.'_webhook_secret', '');
        $name = $mode === 'live' ? 'Live' : 'Test';
        if ($key === '') {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check($mode.'_configuration', 'failed', 'The '.$name.' secret key is required.')], null, ErrorCategory::INVALID_CONFIGURATION, 'Missing Stripe credentials.');
        }
        if (StripeApi::modeOf($key) !== $mode) {
            return TestResult::make(HealthStatus::INVALID_CREDENTIALS, [TestResult::check($mode.'_configuration', 'failed', 'The '.$name.' key is not a '.$mode.'-mode Stripe secret or restricted key.')], null, ErrorCategory::INVALID_CONFIGURATION, 'Malformed Stripe key.');
        }
        $checks = [TestResult::check($mode.'_configuration', 'ok', $name.' secret key present.')];
        if ($mode === 'live' && ! StripeEnvironment::liveAllowed()) {
            $checks[] = TestResult::check('mode', 'failed', 'Live payments are disabled: the owner has not approved them in Platform Settings. Nothing was sent to Stripe.');

            return TestResult::make(HealthStatus::PERMISSION_DENIED, $checks, null, ErrorCategory::PERMISSION_DENIED, 'Live payments are not approved yet.');
        }
        $checks[] = $secret === '' ? TestResult::check($mode.'_webhook_secret', 'warning', 'No '.$name.' webhook signing secret saved yet: Stripe events will be rejected.') : TestResult::check($mode.'_webhook_secret', 'ok', $name.' webhook signing secret present.');
        $start = microtime(true);
        try {
            $balance = $this->api($context, $mode)->balance();
        } catch (StripeApiException $e) {
            $perm = in_array($e->status, [401, 403], true);
            $checks[] = TestResult::check($mode.'_authentication', 'failed', Redactor::clean($e->getMessage().' '.$e->reason, $context->secretValues, 160));

            return TestResult::make($perm ? HealthStatus::INVALID_CREDENTIALS : HealthStatus::DEGRADED, $checks, $this->ms($start), $perm ? ErrorCategory::AUTHENTICATION_FAILED : ErrorCategory::PROVIDER_UNAVAILABLE, 'Stripe did not accept the key.');
        } catch (\Throwable $e) {
            return $this->fromException($e, $checks, $this->ms($start), $context->secretValues);
        }
        if (isset($balance['livemode']) && (bool) $balance['livemode'] !== ($mode === 'live')) {
            $checks[] = TestResult::check($mode.'_authentication', 'failed', 'Stripe reports the other environment for this key.');

            return TestResult::make(HealthStatus::INVALID_CREDENTIALS, $checks, $this->ms($start), ErrorCategory::INVALID_CONFIGURATION, 'The key belongs to the other environment.');
        }
        $checks[] = TestResult::check($mode.'_authentication', 'ok', 'Stripe accepted the '.$name.' key (balance readable).');
        StripeEnvironment::recordVerification($mode, 'connection', $key);
        $received = $this->lastWebhook($mode);
        $checks[] = TestResult::check('end_to_end', $received ? 'ok' : 'warning', $received ? 'Last signed '.$name.' Stripe webhook received: '.$received : 'No signed '.$name.' Stripe webhook has been received yet (webhook not proven).');

        return TestResult::make($received ? HealthStatus::CONNECTED : HealthStatus::EXTERNAL_SETUP_REQUIRED, $checks, $this->ms($start), null, $received ? null : 'The key works; the webhook has not delivered an event yet.');
    }

    public function test(TestContext $context): TestResult
    {
        // The standard test checks the environment selected for new payments; the functional tests check either one on demand.
        return $this->checkEnvironment($context, $this->modeOfInput($context));
    }

    private function lastWebhook(string $mode): ?string
    {
        if (! Schema::hasTable('stripe_events')) {
            return null;
        }
        $v = DB::table('stripe_events')->where('livemode', $mode === 'live')->where('status', '!=', 'failed')->max('received_at');

        return $v ? (string) $v : null;
    }

    public function functionalTests(array $values = []): array
    {
        $mode = ['name' => 'mode', 'label' => 'Environment', 'type' => 'select', 'required' => true, 'options' => [['value' => 'test', 'label' => 'Test mode'], ['value' => 'live', 'label' => 'Live mode']], 'default' => 'test'];

        return [
            [
                'id' => 'connection_check', 'title' => 'Test connection of one environment', 'kind' => 'server', 'writes' => false, 'proves_end_to_end' => false, 'trigger' => 'func:stripe-conn',
                'targets' => ['active', 'pending'], 'limit' => ['attempts' => 10, 'minutes' => 10],
                'description' => 'Checks that the saved key of the chosen environment is accepted by Stripe (a read-only balance check) and records the result for that environment only. Live can only be checked after the owner approved live payments.',
                'inputs' => [$mode],
            ],
            [
                'id' => 'checkout_session', 'title' => 'Create and expire a test Checkout page', 'kind' => 'server', 'writes' => true, 'proves_end_to_end' => false, 'trigger' => 'func:stripe-co',
                'targets' => ['active', 'pending'], 'limit' => ['attempts' => 6, 'minutes' => 10],
                'description' => 'Creates one Stripe Checkout page for a tiny test amount in test mode, checks that Stripe returns a payment link, then expires it immediately. Nobody is charged and nothing is stored.',
                'inputs' => [],
            ],
            [
                'id' => 'signature_selftest', 'title' => 'Verify webhook signature handling', 'kind' => 'server', 'writes' => false, 'proves_end_to_end' => false, 'trigger' => 'func:stripe-sig',
                'targets' => ['active', 'pending'], 'limit' => ['attempts' => 20, 'minutes' => 10],
                'description' => 'Signs a sample payload with the saved signing secret and checks that Talimi accepts a correct signature and rejects a wrong secret, a changed body and an old timestamp. Contacts no one.',
                'inputs' => [$mode],
            ],
            [
                'id' => 'webhook_receipt', 'title' => 'Check the last Stripe webhook receipt', 'kind' => 'server', 'writes' => false, 'proves_end_to_end' => true, 'trigger' => 'func:stripe-hook',
                'targets' => ['active'], 'limit' => ['attempts' => 20, 'minutes' => 10],
                'description' => 'Reads when Stripe last delivered a correctly signed webhook (so the signing secret is right and Stripe reaches Talimi). In Stripe use "Send test webhook" or pay a test checkout first.',
                'inputs' => [$mode],
            ],
        ];
    }

    public function runFunctional(string $id, TestContext $context, array $input, \App\Models\User $admin): TestResult
    {
        $mode = $this->modeOfInput($context, $input);

        return match ($id) {
            'connection_check' => $this->checkEnvironment($context, $mode),
            'checkout_session' => $this->checkoutSession($context),
            'signature_selftest' => $this->signatureSelfTest($context, $mode),
            'webhook_receipt' => $this->webhookReceipt($mode),
            default => parent::runFunctional($id, $context, $input, $admin),
        };
    }

    private function checkoutSession(TestContext $context): TestResult
    {
        $mode = 'test'; // a Checkout page is only ever created in the TEST environment by this check
        $key = (string) $context->value('test_secret_key', '');
        if (StripeApi::modeOf($key) !== 'test') {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('mode', 'failed', 'This test only runs with a TEST-mode key.')], null, ErrorCategory::INVALID_CONFIGURATION, 'A test key is required.');
        }
        $api = $this->api($context, $mode);
        $t = microtime(true);
        $checks = [];
        $sessionId = null;
        try {
            $front = rtrim((string) config('app.frontend_url'), '/') ?: 'https://example.com';
            $s = $api->createCheckoutSession([
                'mode' => 'payment', 'success_url' => $front.'/checkout?status=success', 'cancel_url' => $front.'/checkout?status=canceled',
                'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'usd', 'unit_amount' => 100, 'product_data' => ['name' => '[Talimi integration test]']]]],
                'metadata' => ['talimi_test' => '1'],
            ], 'itest-'.bin2hex(random_bytes(8)));
            $sessionId = (string) $s['id'];
            $checks[] = TestResult::check('session_create', 'ok', 'Stripe created an isolated test Checkout page.');
            $checks[] = TestResult::check('payment_link', str_starts_with((string) ($s['url'] ?? ''), 'https://') ? 'ok' : 'failed', 'Stripe returned a payment link (not displayed).');
        } catch (StripeApiException $e) {
            $checks[] = TestResult::check('session_create', 'failed', Redactor::clean($e->reason ?: $e->getMessage(), $context->secretValues, 140));

            return TestResult::make(HealthStatus::DEGRADED, $checks, $this->ms($t), ErrorCategory::PROVIDER_UNAVAILABLE, 'The test Checkout page could not be created.');
        } catch (\Throwable $e) {
            return $this->fromException($e, $checks, $this->ms($t), $context->secretValues);
        } finally {
            if ($sessionId) {
                try {
                    $api->expireCheckoutSession($sessionId);
                    $checks[] = TestResult::check('session_expire', 'ok', 'The test Checkout page was expired.');
                } catch (\Throwable) {
                    $checks[] = TestResult::check('session_expire', 'warning', 'The test page could not be expired; it expires by itself within 24 hours and cannot be paid by anyone.');
                }
            }
        }
        $failed = collect($checks)->contains(fn ($c) => $c['status'] === 'failed');

        return TestResult::make($failed ? HealthStatus::DEGRADED : HealthStatus::CONNECTED, $checks, $this->ms($t), $failed ? ErrorCategory::UNKNOWN_ERROR : null, $failed ? 'The Checkout round trip did not fully succeed.' : null);
    }

    private function signatureSelfTest(TestContext $context, string $mode): TestResult
    {
        $secret = (string) $context->value($mode.'_webhook_secret', '');
        if ($secret === '') {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('webhook_secret', 'failed', 'Save the webhook signing secret first.')], null, ErrorCategory::INVALID_CONFIGURATION, 'No signing secret.');
        }
        $body = '{"id":"evt_selftest","type":"ping"}';
        $good = StripeApi::verifySignature($body, StripeApi::signatureHeader($body, $secret), $secret);
        $wrongSecret = ! StripeApi::verifySignature($body, StripeApi::signatureHeader($body, $secret.'x'), $secret);
        $tampered = ! StripeApi::verifySignature($body.' ', StripeApi::signatureHeader($body, $secret), $secret);
        $old = ! StripeApi::verifySignature($body, StripeApi::signatureHeader($body, $secret, time() - 3600), $secret);
        $checks = [
            TestResult::check('valid_signature', $good ? 'ok' : 'failed', $good ? 'A correct signature is accepted.' : 'A correct signature was refused.'),
            TestResult::check('wrong_secret', $wrongSecret ? 'ok' : 'failed', $wrongSecret ? 'A signature made with another secret is rejected.' : 'A wrong secret was accepted.'),
            TestResult::check('changed_body', $tampered ? 'ok' : 'failed', $tampered ? 'A changed body is rejected.' : 'A changed body was accepted.'),
            TestResult::check('old_timestamp', $old ? 'ok' : 'failed', $old ? 'An old (replayed) timestamp is rejected.' : 'An old timestamp was accepted.'),
        ];
        $ok = $good && $wrongSecret && $tampered && $old;

        return TestResult::make($ok ? HealthStatus::CONNECTED : HealthStatus::DEGRADED, $checks, null, $ok ? null : ErrorCategory::UNKNOWN_ERROR, $ok ? null : 'Signature handling failed.');
    }

    private function webhookReceipt(string $mode): TestResult
    {
        $name = $mode === 'live' ? 'Live' : 'Test';
        $last = Schema::hasTable('stripe_events') ? DB::table('stripe_events')->where('livemode', $mode === 'live')->whereIn('status', ['processed', 'ignored'])->max('received_at') : null;
        if (! $last) {
            return TestResult::make(HealthStatus::EXTERNAL_SETUP_REQUIRED, [TestResult::check('webhook', 'warning', 'No signed '.$name.' Stripe webhook has been received yet (webhook not proven).')], null, null, 'The webhook has not delivered an event yet.');
        }
        $day = DB::table('stripe_events')->where('livemode', $mode === 'live')->where('received_at', '>=', now()->subDay())->count();

        return TestResult::make(HealthStatus::CONNECTED, [TestResult::check('webhook', 'ok', 'Last signed '.$name.' Stripe webhook: '.$last.' ('.$day.' in the last 24 hours).')]);
    }
}
