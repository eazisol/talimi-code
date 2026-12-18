<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Services\IntegrationSettingsService;
use App\Integrations\Services\TestContext;

/**
 * Which AI provider does which job, plus the approved usage / retry limits. It never calls a provider: the
 * test checks that the chosen providers are configured and implement the capability they are assigned to.
 */
class AiSettingsProvider extends AbstractProvider
{
    /** capability => providers that actually implement it in the code base. */
    public const CAPABILITIES = [
        'transcription' => ['gemini', 'openai'],
        'summary' => ['gemini', 'openai'],
        'flashcards' => ['gemini', 'openai'],
        'quiz' => ['gemini', 'openai'],
        'glossary' => ['gemini', 'openai'],
        'ask' => ['gemini', 'openai'],
        'rewrite' => ['gemini', 'openai'],
        'graph' => ['gemini', 'openai'],
    ];

    /** Capabilities that only one provider implements (shown read-only, never switchable). */
    public const FIXED = ['document' => 'gemini'];

    public function key(): string
    {
        return 'ai_settings';
    }

    public function meta(): array
    {
        return [
            'name' => 'AI provider settings',
            'description' => 'Active AI provider, per-feature provider mapping, usage limits and outage limits.',
            'category' => 'ai',
            'icon' => 'sliders',
            'order' => 10,
            'features' => array_merge(array_keys(self::CAPABILITIES), array_keys(self::FIXED)),
            'criticality' => 'critical',
            'supports_enable' => false,
            'supports_test' => true,
            'documentation' => '',
            'runtime_updates' => true,
            'external_setup' => 'Configure and test the provider you want to switch to before selecting it.',
            'schema_version' => 1,
            'status' => 'supported',
            'dependencies' => ['gemini', 'openai'],
        ];
    }

    public function dependencies(): array
    {
        return ['gemini', 'openai'];
    }

    public function fields(): array
    {
        $providers = [['value' => 'gemini', 'label' => 'Gemini'], ['value' => 'openai', 'label' => 'OpenAI']];
        $fields = [
            new Field('active_provider', 'Active AI provider', 'radio', 'Default provider for every AI feature.', required: true, options: $providers, configPath: 'services.summary_model', envVar: 'SUMMARY_MODEL', default: 'gemini', group: 'provider'),
        ];
        foreach (self::CAPABILITIES as $capability => $supported) {
            $options = [['value' => 'default', 'label' => 'Use the active provider']];
            foreach ($supported as $provider) {
                $options[] = ['value' => $provider, 'label' => ucfirst($provider)];
            }
            $fields[] = new Field('capability_'.$capability, ucfirst($capability), 'select', 'Provider for this feature only.', options: $options, configPath: 'services.ai_capabilities.'.$capability, default: 'default', group: 'capabilities');
        }
        $fields[] = new Field('capability_document', 'Document / PDF', 'readonly', 'Only Gemini implements document understanding.', editable: false, group: 'capabilities');
        $fields[] = new Field('daily_interactive_calls', 'Daily AI calls per user (0 = unlimited)', 'number', 'Per-user cap on interactive AI calls (ask, quiz, glossary, assistant).', min: 0, max: 100000, configPath: 'services.ai_limits.daily_interactive_calls', envVar: 'AI_DAILY_INTERACTIVE_CALLS', default: 0, group: 'limits');
        $fields[] = new Field('ask_requires_summary', 'Ask AI requires a summary', 'boolean', 'Refuse billable Ask AI requests that carry no owned summary.', configPath: 'services.ai_limits.ask_requires_summary', envVar: 'AI_ASK_REQUIRES_SUMMARY', default: false, group: 'limits');
        $fields[] = new Field('provider_outage_max_reschedules', 'Provider outage retries', 'number', 'How many times a lecture is re-queued (every 5 minutes) during an outage before it fails.', min: 0, max: 48, configPath: 'services.ai_limits.provider_outage_max_reschedules', envVar: 'AI_PROVIDER_OUTAGE_MAX_RESCHEDULES', default: 6, group: 'limits');

        return $fields;
    }

    public function test(TestContext $context): TestResult
    {
        $settings = app(IntegrationSettingsService::class);
        $active = (string) $context->value('active_provider', 'gemini');
        $checks = [];
        $problems = [];

        $needed = [$active => ['default']];
        foreach (array_keys(self::CAPABILITIES) as $capability) {
            $choice = (string) $context->value('capability_'.$capability, 'default');
            if ($choice !== 'default') {
                if (! in_array($choice, self::CAPABILITIES[$capability], true)) {
                    $problems[] = "{$choice} does not implement {$capability}.";
                }
                $needed[$choice][] = $capability;
            }
        }
        // Providers the CURRENT effective configuration already relies on: if one of them is not ready that is a
        // pre-existing condition (shown as a warning), not something this change introduces. Switching to, or
        // assigning a feature to, a provider that is not ready is what is refused.
        $current = $settings->effective('ai_settings')['values'];
        $alreadyUsed = [(string) ($current['active_provider'] ?? 'gemini')];
        foreach (array_keys(self::CAPABILITIES) as $capability) {
            $choice = (string) ($current['capability_'.$capability] ?? 'default');
            if ($choice !== 'default') {
                $alreadyUsed[] = $choice;
            }
        }
        foreach ($needed as $provider => $uses) {
            if ($settings->isConfigured($provider)) {
                $checks[] = TestResult::check('configuration', 'ok', ucfirst($provider).' is configured.');
            } elseif (in_array($provider, $alreadyUsed, true)) {
                $checks[] = TestResult::check('configuration', 'warning', ucfirst($provider).' is already in use but is not configured: configure it under its own tab.');
            } else {
                $problems[] = ucfirst($provider).' is not configured, so it cannot be used for: '.implode(', ', $uses).'.';
            }
        }

        if ($problems) {
            foreach ($problems as $problem) {
                $checks[] = TestResult::check('configuration', 'failed', $problem);
            }

            return TestResult::make(HealthStatus::NOT_CONFIGURED, $checks, null, ErrorCategory::INVALID_CONFIGURATION, 'The selected providers are not ready.');
        }

        $checks[] = TestResult::check('end_to_end', 'skipped', 'No AI request was sent: readiness is checked from configuration and each provider has its own connection test.');

        return TestResult::make(HealthStatus::CONNECTED, $checks);
    }

    protected function coerce(Field $field, mixed $value): mixed
    {
        if (str_starts_with($field->name, 'capability_')) {
            return $value === '' || $value === null ? 'default' : (string) $value;
        }

        return parent::coerce($field, $value);
    }

    public function functionalTests(array $values = []): array
    {
        return [[
            'id' => 'models', 'title' => 'Test the selected provider and its fallbacks', 'kind' => 'server', 'writes' => false, 'proves_end_to_end' => true, 'trigger' => 'func:models',
            'description' => 'Sends one tiny prompt to the primary model of the provider selected here and then to every configured fallback model, and shows which provider answered. Uses each provider\'s ACTIVE credentials; nothing is switched.',
            'limit' => ['attempts' => 3, 'minutes' => 10],
            'inputs' => [['name' => 'prompt', 'label' => 'Prompt', 'type' => 'textarea', 'required' => true, 'max' => 300, 'default' => 'Reply with one short sentence confirming that you are working.']],
        ]];
    }

    public function runFunctional(string $id, TestContext $context, array $input, \App\Models\User $admin): TestResult
    {
        if ($id !== 'models') {
            return parent::runFunctional($id, $context, $input, $admin);
        }
        $settings = app(\App\Integrations\Services\IntegrationSettingsService::class);
        $registry = app(\App\Integrations\Registry\IntegrationRegistry::class);
        $active = (string) $context->value('active_provider', 'gemini');
        $provider = $registry->get($active);
        $values = $settings->effective($active)['values'];
        if (! method_exists($provider, 'promptTest') || ! $settings->isConfigured($active)) {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', ucfirst($active).' is not configured: configure it under its own tab.')], null, ErrorCategory::INVALID_CONFIGURATION, 'The selected providers are not ready.');
        }
        $models = $active === 'gemini'
            ? array_values(array_unique(array_filter(array_merge([(string) ($values['summary_model'] ?? '')], array_map('trim', explode(',', (string) ($values['summary_fallback_models'] ?? '')))))))
            : array_values(array_filter([(string) ($values['summary_model'] ?? '')]));
        $checks = [TestResult::check('configuration', 'ok', ucfirst($active).' is the selected provider ('.count($models).' model(s) to test).')];
        $worst = HealthStatus::CONNECTED;
        $failed = 0;
        foreach ($models as $i => $model) {
            $inner = new TestContext($values, [(string) ($values['api_key'] ?? '')], $context->guard, null, null);
            $r = $provider->promptTest($values, $inner, $model, (string) $input['prompt']);
            $label = $i === 0 ? 'primary' : 'fallback';
            foreach ($r->checks as $c) {
                if ($c['name'] === 'model_response') {
                    $checks[] = TestResult::check('model_response', $c['status'], ucfirst($label).' model: '.$c['message']);
                } elseif ($c['status'] === 'failed') {
                    $checks[] = TestResult::check($c['name'], 'failed', ucfirst($label).' model '.$model.': '.$c['message']);
                }
            }
            if (! $r->isSuccess()) {
                $failed++;
                $worst = $r->status;
            }
        }
        if (count($models) === 0) {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, $checks, null, ErrorCategory::INVALID_CONFIGURATION, 'No model is configured.');
        }

        return TestResult::make($failed === 0 ? HealthStatus::CONNECTED : $worst, $checks, null, $failed ? ErrorCategory::UNKNOWN_ERROR : null, $failed ? 'At least one model did not answer.' : null);
    }
}
