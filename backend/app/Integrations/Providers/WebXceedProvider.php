<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Security\Redactor;
use App\Integrations\Services\TestContext;

/** WebXceed CRM transactional email (EmailService). The endpoint is infrastructure-managed. */
class WebXceedProvider extends AbstractProvider
{
    public const HOSTS = ['crm.webxceed.com'];

    protected ?string $enabledPath = 'services.talimi_email.enabled';

    public function key(): string
    {
        return 'webxceed';
    }

    public function meta(): array
    {
        return [
            'name' => 'WebXceed CRM email',
            'description' => 'Transactional email (password reset, notifications) sent through the WebXceed CRM API.',
            'category' => 'email',
            'icon' => 'send',
            'order' => 80,
            'features' => ['transactional_email'],
            'criticality' => 'optional',
            'supports_enable' => true,
            'supports_test' => true,
            'supports_test_email' => true,
            'documentation' => '',
            'runtime_updates' => true,
            'external_setup' => 'The sender address must be authorised in the WebXceed account (SPF/DKIM).',
            'schema_version' => 1,
            'status' => 'supported',
        ];
    }

    public function fields(): array
    {
        return [
            new Field('api_key', 'API key', 'secret', 'WebXceed CRM API key.', required: true, configPath: 'services.talimi_email.api_key', envVar: 'TALIMI_EMAIL_API_KEY', group: 'credentials'),
            new Field('from', 'Sender (from)', 'text', '', required: true, configPath: 'services.talimi_email.from', envVar: 'TALIMI_EMAIL_FROM', default: 'Talimi', group: 'sender'),
            new Field('from_name', 'Sender name', 'text', '', configPath: 'services.talimi_email.from_name', envVar: 'TALIMI_EMAIL_FROM_NAME', default: 'Talimi', group: 'sender'),
            new Field('timeout', 'Timeout (seconds)', 'number', '', min: 3, max: 60, configPath: 'services.talimi_email.timeout', envVar: 'TALIMI_EMAIL_TIMEOUT', default: 15, group: 'limits'),
            new Field('queue', 'Send through the queue', 'boolean', 'Only turn on when a queue worker is definitely running; off sends right after the response.', configPath: 'services.talimi_email.queue', envVar: 'TALIMI_EMAIL_QUEUE', default: false, group: 'queue'),
            new Field('endpoint', 'API endpoint', 'readonly', 'Infrastructure-managed.', editable: false, envVar: 'TALIMI_EMAIL_ENDPOINT', group: 'infrastructure'),
        ];
    }

    public function test(TestContext $context): TestResult
    {
        $key = (string) $context->value('api_key', '');
        if ($key === '') {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'The API key is missing.')], null, ErrorCategory::INVALID_CONFIGURATION, 'The API key is missing.');
        }
        $checks = [TestResult::check('configuration', 'ok', 'An API key is present.')];
        $endpoint = (string) config('services.talimi_email.endpoint', 'https://crm.webxceed.com/api/send-email');

        // The CRM has no credential check that does not send mail. Without an explicit authorized recipient only
        // reachability can be tested, and that is reported honestly as "not verified".
        $start = microtime(true);
        try {
            if (! $context->recipient) {
                $context->guard->client($endpoint, self::HOSTS)->head($endpoint);
                $checks[] = TestResult::check('network', 'ok', 'The CRM host is reachable.');
                $checks[] = TestResult::check('authentication', 'skipped', 'The CRM offers no check that does not send an email. Send a test email to verify the key.');

                return TestResult::make(HealthStatus::NOT_TESTED, $checks, $this->ms($start), null, 'Reachable, but the key is only proven by a test email.');
            }

            $response = $context->guard->client($endpoint, self::HOSTS)->acceptJson()->post($endpoint, [
                'api_key' => $key,
                'subject' => 'Talimi integration test',
                'content' => '<p>This is an authorized test message from Talimi Integration Management.</p>',
                'recipients' => $context->recipient,
                'from' => (string) $context->value('from', 'Talimi'),
                'from_name' => (string) $context->value('from_name', 'Talimi'),
            ]);
        } catch (\Throwable $e) {
            return $this->fromException($e, $checks, $this->ms($start), $context->secretValues);
        }
        $ms = $this->ms($start);

        if (! $response->successful()) {
            $checks[] = TestResult::check('authentication', 'failed', Redactor::clean('HTTP '.$response->status().' '.$this->safeBody($response), $context->secretValues, 160));
            $category = ErrorCategory::fromHttp($response->status());

            return TestResult::make(ErrorCategory::toHealthStatus($category), $checks, $ms, $category, 'The CRM did not accept the request.');
        }
        $checks[] = TestResult::check('authentication', 'ok', 'The CRM accepted the key.');
        $checks[] = TestResult::check('provider_accepted', 'ok', 'The CRM accepted the message for delivery.');
        $checks[] = TestResult::check('end_to_end', 'warning', 'Inbox delivery is not confirmed: ask the recipient to check the inbox (and spam), then confirm it under "Try a real test".');

        return TestResult::make(HealthStatus::CONNECTED, $checks, $ms);
    }

    public function functionalTests(array $values = []): array
    {
        return [
            [
                'id' => 'send_email', 'title' => 'Send a test e-mail', 'kind' => 'server', 'writes' => true, 'trigger' => 'func:email',
                'description' => 'Sends one real e-mail through the WebXceed CRM to the address you choose. A 2xx answer means the CRM accepted it, not that it reached the inbox.',
                'limit' => ['attempts' => 5, 'minutes' => 10],
                'inputs' => [
                    ['name' => 'recipient', 'label' => 'Recipient', 'type' => 'email', 'required' => true, 'max' => 190, 'default' => '{admin_email}'],
                    ['name' => 'subject', 'label' => 'Subject (optional)', 'type' => 'text', 'max' => 120],
                    ['name' => 'message', 'label' => 'Message (optional)', 'type' => 'textarea', 'max' => 1000],
                ],
            ],
            [
                'id' => 'confirm_inbox', 'title' => 'Confirm inbox delivery', 'kind' => 'attestation', 'writes' => false, 'proves_end_to_end' => true, 'trigger' => 'func:inbox',
                'targets' => ['active'], 'limit' => ['attempts' => 10, 'minutes' => 60],
                'description' => 'After the recipient has seen the e-mail in the inbox, confirm it here. This is a person\'s confirmation, recorded in the audit history; the CRM cannot prove it.',
                'inputs' => [['name' => 'address', 'label' => 'Address that received it', 'type' => 'email', 'required' => true, 'max' => 190, 'default' => '{admin_email}']],
            ],
        ];
    }

    public function runFunctional(string $id, TestContext $context, array $input, \App\Models\User $admin): TestResult
    {
        if ($id === 'confirm_inbox') {
            $version = $context->configVersion;
            $sent = \App\Models\IntegrationTestResult::where('integration_key', $this->key())->where('trigger', 'func:email')
                ->where('requested_by', $admin->id)->where('status', HealthStatus::CONNECTED)->where('created_at', '>=', now()->subDay())->where('config_version', $version)->exists();
            if (! $sent) {
                return TestResult::make(HealthStatus::NOT_TESTED, [TestResult::check('inbox_delivery', 'failed', 'Send a test e-mail first (within the last 24 hours).')], null, ErrorCategory::INVALID_CONFIGURATION, 'No recent test e-mail was sent by you.');
            }

            return TestResult::make(HealthStatus::CONNECTED, [TestResult::check('inbox_delivery', 'ok', 'Inbox delivery was confirmed by '.$admin->email.' (a person, not the CRM).')]);
        }
        if ($id !== 'send_email') {
            return parent::runFunctional($id, $context, $input, $admin);
        }
        $key = (string) $context->value('api_key', '');
        if ($key === '') {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'The API key is missing.')], null, ErrorCategory::INVALID_CONFIGURATION, 'The API key is missing.');
        }
        $checks = [TestResult::check('configuration', 'ok', 'An API key is present.')];
        $endpoint = (string) config('services.talimi_email.endpoint', 'https://crm.webxceed.com/api/send-email');
        $start = microtime(true);
        try {
            $response = $context->guard->client($endpoint, self::HOSTS)->acceptJson()->post($endpoint, [
                'api_key' => $key,
                'subject' => ($input['subject'] ?? null) ?: 'Talimi e-mail test',
                'content' => '<p>'.nl2br(e(($input['message'] ?? null) ?: 'This is an authorized test message from Talimi Integration Management.')).'</p><p><small>Sent by an administrator from Admin &gt; Integrations.</small></p>',
                'recipients' => (string) $input['recipient'],
                'from' => (string) $context->value('from', 'Talimi'),
                'from_name' => (string) $context->value('from_name', 'Talimi'),
            ]);
        } catch (\Throwable $e) {
            return $this->fromException($e, $checks, $this->ms($start), $context->secretValues);
        }
        $ms = $this->ms($start);
        if (! $response->successful()) {
            $checks[] = TestResult::check('authentication', 'failed', Redactor::clean('HTTP '.$response->status().' '.$this->safeBody($response), $context->secretValues, 160));
            $category = ErrorCategory::fromHttp($response->status());

            return TestResult::make(ErrorCategory::toHealthStatus($category), $checks, $ms, $category, 'The CRM did not accept the request.');
        }
        $checks[] = TestResult::check('authentication', 'ok', 'The CRM accepted the key.');
        $checks[] = TestResult::check('provider_accepted', 'ok', 'The CRM accepted the message for delivery.');
        $checks[] = TestResult::check('inbox_delivery', 'warning', 'Inbox delivery is not confirmed: ask the recipient to check the inbox (and spam), then confirm below.');

        return TestResult::make(HealthStatus::CONNECTED, $checks, $ms);
    }
}
