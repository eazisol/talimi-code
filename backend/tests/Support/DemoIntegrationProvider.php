<?php

namespace Tests\Support;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Providers\AbstractProvider;
use App\Integrations\Services\TestContext;

/**
 * TEST-ONLY demonstration provider used to prove the framework is extensible: it is defined under tests/,
 * is never in IntegrationServiceProvider::PROVIDERS, and the test suite registers it by hand. It cannot
 * exist in staging or production because tests/ is not part of the deployed application.
 */
class DemoIntegrationProvider extends AbstractProvider
{
    protected ?string $enabledPath = 'demo_integration.enabled';

    public function key(): string
    {
        return 'demo_service';
    }

    public function meta(): array
    {
        return [
            'name' => 'Demo service', 'description' => 'Test-only provider.', 'category' => 'analytics', 'icon' => 'flask',
            'order' => 500, 'features' => ['demo'], 'criticality' => 'optional', 'supports_enable' => true, 'supports_test' => true,
            'documentation' => '', 'runtime_updates' => true, 'external_setup' => 'None.', 'schema_version' => 1, 'status' => 'supported',
        ];
    }

    public function fields(): array
    {
        return [
            new Field('api_key', 'API key', 'secret', required: true, configPath: 'demo_integration.api_key', group: 'credentials'),
            new Field('label', 'Label', 'text', configPath: 'demo_integration.label', default: 'demo'),
            new Field('retries', 'Retries', 'number', min: 0, max: 5, configPath: 'demo_integration.retries', default: 1),
            new Field('mode', 'Mode', 'select', options: [['value' => 'fast', 'label' => 'Fast'], ['value' => 'slow', 'label' => 'Slow']], configPath: 'demo_integration.mode', default: 'fast'),
        ];
    }

    public function test(TestContext $context): TestResult
    {
        if ($context->value('api_key') === 'good-demo-key-000000') {
            return TestResult::make(HealthStatus::CONNECTED, [TestResult::check('authentication', 'ok', 'demo accepted the key')]);
        }

        return TestResult::make(HealthStatus::INVALID_CREDENTIALS, [TestResult::check('authentication', 'failed', 'demo rejected the key')], null, ErrorCategory::AUTHENTICATION_FAILED, 'Rejected.');
    }
}
