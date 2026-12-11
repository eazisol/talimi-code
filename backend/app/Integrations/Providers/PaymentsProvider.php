<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Services\TestContext;

/**
 * Payments are OUT OF SCOPE until the client approves a provider. This definition exists so the page shows
 * the honest state ("disabled, awaiting approval") and so a future provider registers beside it. It has no
 * fields, nothing can be enabled or tested, and it invents no provider credentials.
 */
class PaymentsProvider extends AbstractProvider
{
    public function key(): string
    {
        return 'payments';
    }

    public function meta(): array
    {
        return [
            'name' => 'Payments',
            'description' => 'Placeholder for any payment gateway other than Stripe. Stripe has its own entry (Admin > Integrations > Stripe, test mode first). Without an active gateway checkout answers 503 by design.',
            'category' => 'payments',
            'icon' => 'credit-card',
            'order' => 120,
            'features' => [],
            'criticality' => 'optional',
            'supports_enable' => false,
            'supports_test' => false,
            'documentation' => '',
            'runtime_updates' => false,
            'external_setup' => 'When a payment provider is approved it is registered as its own provider definition through the same framework.',
            'schema_version' => 1,
            'status' => 'disabled',
            'limitations' => 'Awaiting client approval. PAYMENTS_FAKE and PAYMENTS_WEBHOOK_SECRET stay infrastructure-managed and are never edited here.',
        ];
    }

    public function fields(): array
    {
        return [];
    }

    public function isConfigured(array $values): bool
    {
        return false;
    }

    public function envEnabled(array $values): bool
    {
        return false;
    }

    public function apply(array $values, bool $enabled): void
    {
        // Intentionally empty: this page must never activate payments.
    }

    public function test(TestContext $context): TestResult
    {
        return TestResult::make(HealthStatus::UNSUPPORTED, [TestResult::check('configuration', 'skipped', 'Payments are disabled and out of scope.')], null, null, 'Payments are out of scope.');
    }

    public function functionalTests(array $values = []): array
    {
        return [[
            'id' => 'sandbox_readiness', 'title' => 'Sandbox framework readiness (no transaction)', 'kind' => 'server', 'writes' => false, 'trigger' => 'func:pay',
            'description' => 'Shows what a future gateway needs before any sandbox payment can run. It never contacts a payment provider and never creates a charge, refund or payout.',
            'limit' => ['attempts' => 20, 'minutes' => 10], 'inputs' => [],
        ]];
    }

    public function runFunctional(string $id, TestContext $context, array $input, \App\Models\User $admin): TestResult
    {
        if ($id !== 'sandbox_readiness') {
            return parent::runFunctional($id, $context, $input, $admin);
        }

        return TestResult::make(HealthStatus::UNSUPPORTED, [
            TestResult::check('configuration', 'skipped', 'No payment gateway is approved or registered.'),
            TestResult::check('sandbox', 'skipped', 'Sandbox and production credentials will live in separate configuration versions once a gateway is approved.'),
            TestResult::check('webhook', 'skipped', 'A signed sandbox webhook test will be added with the approved gateway.'),
        ], null, null, 'Payments are out of scope.');
    }
}
