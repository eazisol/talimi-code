<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Security\Redactor;
use App\Integrations\Services\TestContext;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;

/**
 * Laravel SMTP mailer. The host must be an approved SMTP host: the one the server environment already
 * uses, or one listed in INTEGRATIONS_SMTP_ALLOWED_HOSTS. Disabling forces the "array" mailer so nothing
 * is sent (and no message body lands in a log).
 */
class SmtpProvider extends AbstractProvider
{
    public const PORTS = [25, 465, 587, 2525];

    public function key(): string
    {
        return 'smtp';
    }

    public function meta(): array
    {
        return [
            'name' => 'SMTP',
            'description' => 'Laravel SMTP mailer (password reset and notification mail when the CRM email is not used).',
            'category' => 'email',
            'icon' => 'mail',
            'order' => 70,
            'features' => ['mail'],
            'criticality' => 'optional',
            'supports_enable' => true,
            'supports_test' => true,
            'supports_test_email' => true,
            'documentation' => 'https://laravel.com/docs/mail',
            'runtime_updates' => true,
            'external_setup' => 'Create the mailbox and SPF/DKIM records at your mail provider; the host must be on the approved list.',
            'schema_version' => 1,
            'status' => 'supported',
        ];
    }

    public function fields(): array
    {
        return [
            new Field('mailer', 'Mailer', 'select', 'smtp sends real mail. log writes the message to the application log (development only).', required: true, options: [['value' => 'smtp', 'label' => 'smtp'], ['value' => 'log', 'label' => 'log'], ['value' => 'array', 'label' => 'array (discard)']], configPath: 'mail.default', envVar: 'MAIL_MAILER', default: 'log', group: 'server'),
            new Field('host', 'Host', 'text', 'Approved SMTP host.', visibleWhen: ['field' => 'mailer', 'equals' => 'smtp'], rules: ['regex:/^[A-Za-z0-9.\-]{3,190}$/'], configPath: 'mail.mailers.smtp.host', envVar: 'MAIL_HOST', group: 'server'),
            new Field('port', 'Port', 'number', 'Usually 587 (STARTTLS) or 465 (TLS).', min: 1, max: 65535, visibleWhen: ['field' => 'mailer', 'equals' => 'smtp'], configPath: 'mail.mailers.smtp.port', envVar: 'MAIL_PORT', default: 587, group: 'server'),
            new Field('scheme', 'Encryption', 'select', 'smtps = implicit TLS (465). smtp = STARTTLS when offered.', options: [['value' => 'smtp', 'label' => 'smtp (STARTTLS)'], ['value' => 'smtps', 'label' => 'smtps (TLS)']], visibleWhen: ['field' => 'mailer', 'equals' => 'smtp'], configPath: 'mail.mailers.smtp.scheme', envVar: 'MAIL_SCHEME', default: 'smtp', group: 'server'),
            new Field('username', 'Username', 'text', '', visibleWhen: ['field' => 'mailer', 'equals' => 'smtp'], configPath: 'mail.mailers.smtp.username', envVar: 'MAIL_USERNAME', group: 'credentials'),
            new Field('password', 'Password', 'password', '', visibleWhen: ['field' => 'mailer', 'equals' => 'smtp'], configPath: 'mail.mailers.smtp.password', envVar: 'MAIL_PASSWORD', group: 'credentials'),
            new Field('from_address', 'Sender address', 'email', '', required: true, configPath: 'mail.from.address', envVar: 'MAIL_FROM_ADDRESS', group: 'sender'),
            new Field('from_name', 'Sender name', 'text', '', configPath: 'mail.from.name', envVar: 'MAIL_FROM_NAME', default: 'Talimi', group: 'sender'),
            new Field('timeout', 'Timeout (seconds)', 'number', '', min: 3, max: 60, configPath: 'mail.mailers.smtp.timeout', envVar: 'MAIL_TIMEOUT', default: 15, group: 'limits'),
        ];
    }

    public function envEnabled(array $values): bool
    {
        return config('mail.default') === 'smtp';
    }

    public function isConfigured(array $values): bool
    {
        if (($values['mailer'] ?? 'log') !== 'smtp') {
            return filled($values['from_address'] ?? null);
        }

        return filled($values['host'] ?? null) && filled($values['from_address'] ?? null);
    }

    /** Disabled = discard mail, never fall back to the server's SMTP settings. */
    public function apply(array $values, bool $enabled): void
    {
        parent::apply($values, $enabled);
        if (! $enabled) {
            config(['mail.default' => 'array']);
        }
        // A mailer that was already resolved keeps the old transport: forget it.
        if (app()->resolved('mail.manager')) {
            app('mail.manager')->forgetMailers();
        }
    }

    /** @return array<int, string> */
    public static function approvedHosts(): array
    {
        $configured = array_filter(array_map('strtolower', array_map('trim', explode(',', (string) config('integrations.smtp_allowed_hosts', '')))));
        $baseline = app(\App\Integrations\Services\IntegrationSettingsService::class)->baseline('smtp', 'host');

        return array_values(array_unique(array_filter(array_merge($configured, [$baseline ? strtolower((string) $baseline) : null]))));
    }

    public function extraValidation(array $values): array
    {
        $errors = [];
        if (($values['mailer'] ?? '') === 'smtp') {
            $host = strtolower((string) ($values['host'] ?? ''));
            if ($host === '' || ! app(\App\Integrations\Security\EndpointGuard::class)->hostMatches($host, self::approvedHosts())) {
                $errors['host'] = ['This SMTP host is not on the approved list. Ask the server administrator to add it to INTEGRATIONS_SMTP_ALLOWED_HOSTS.'];
            }
        }

        return $errors;
    }

    public function test(TestContext $context): TestResult
    {
        $mailer = (string) $context->value('mailer', 'log');
        if ($mailer !== 'smtp') {
            return TestResult::make(HealthStatus::UNSUPPORTED, [TestResult::check('configuration', 'warning', 'The mailer is "'.$mailer.'": there is no SMTP connection to test.')], null, null, 'Only the smtp mailer can be tested.');
        }

        $host = (string) $context->value('host', '');
        $port = (int) $context->value('port', 587);
        if ($host === '') {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'The host is missing.')], null, ErrorCategory::INVALID_CONFIGURATION, 'The host is missing.');
        }
        $checks = [TestResult::check('configuration', 'ok', 'Host and port are present.')];

        $errors = $this->extraValidation(['mailer' => 'smtp', 'host' => $host]);
        if ($errors) {
            $checks[] = TestResult::check('network', 'failed', $errors['host'][0]);

            return TestResult::make(HealthStatus::NOT_CONFIGURED, $checks, null, ErrorCategory::INVALID_CONFIGURATION, 'The SMTP host is not approved.');
        }

        // Narrow, infrastructure-controlled exception: the host may be private only because the server
        // administrator approved it (it is on the approved list above), never because an admin typed it.
        $context->guard->assertAllowed('https://'.$host.':'.$port, [strtolower($host)], self::PORTS, allowPrivate: true);

        $tls = ((string) $context->value('scheme', 'smtp')) === 'smtps';
        $secrets = $context->secretValues;
        $start = microtime(true);
        try {
            $transport = new EsmtpTransport($host, $port, $tls);
            if (filled($context->value('username'))) {
                $transport->setUsername((string) $context->value('username'));
                $transport->setPassword((string) $context->value('password', ''));
            }
            $transport->getStream()->setTimeout((float) $context->value('timeout', 15));
            $transport->start();
            $checks[] = TestResult::check('network', 'ok', 'Connected to the SMTP server.');
            $checks[] = TestResult::check('authentication', filled($context->value('username')) ? 'ok' : 'skipped', filled($context->value('username')) ? 'Authentication succeeded.' : 'No username: anonymous relay.');

            if ($context->recipient) {
                $from = (string) $context->value('from_address', '');
                $email = (new Email())->from($from)->to($context->recipient)->subject('Talimi integration test')->text('This is an authorized test message from Talimi Integration Management.');
                $transport->send($email);
                $checks[] = TestResult::check('provider_accepted', 'ok', 'The SMTP server accepted the message for delivery.');
                $checks[] = TestResult::check('end_to_end', 'warning', 'Inbox delivery is not confirmed: ask the recipient to check the inbox (and spam), then confirm it under "Try a real test".');
            } else {
                $checks[] = TestResult::check('end_to_end', 'skipped', 'No test email was requested.');
            }
            $transport->stop();
        } catch (\Throwable $e) {
            $message = Redactor::clean($e->getMessage(), $secrets, 200);
            $auth = stripos($message, 'auth') !== false || stripos($message, '535') !== false || stripos($message, 'credentials') !== false;
            $checks[] = TestResult::check($auth ? 'authentication' : 'network', 'failed', $message);

            return TestResult::make($auth ? HealthStatus::INVALID_CREDENTIALS : HealthStatus::NETWORK_ERROR, $checks, $this->ms($start), $auth ? ErrorCategory::AUTHENTICATION_FAILED : ErrorCategory::NETWORK_ERROR, $auth ? 'The SMTP server rejected the credentials.' : 'The SMTP server could not be reached.');
        }

        return TestResult::make(HealthStatus::CONNECTED, $checks, $this->ms($start));
    }

    public function functionalTests(array $values = []): array
    {
        return [
            [
                'id' => 'send_email', 'title' => 'Send a test e-mail', 'kind' => 'server', 'writes' => true, 'trigger' => 'func:email',
                'description' => 'Sends one real e-mail through this SMTP configuration to the address you choose. SMTP acceptance is not inbox delivery: confirm receipt below.',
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
                'description' => 'After the recipient has seen the e-mail in the inbox, confirm it here. This is a person\'s confirmation, recorded in the audit history; the mail server cannot prove it.',
                'inputs' => [['name' => 'address', 'label' => 'Address that received it', 'type' => 'email', 'required' => true, 'max' => 190, 'default' => '{admin_email}']],
            ],
        ];
    }

    public function runFunctional(string $id, TestContext $context, array $input, \App\Models\User $admin): TestResult
    {
        if ($id === 'confirm_inbox') {
            return $this->confirmInbox($admin, (string) $input['address'], $context->configVersion);
        }
        if ($id !== 'send_email') {
            return parent::runFunctional($id, $context, $input, $admin);
        }
        $mailer = (string) $context->value('mailer', 'log');
        if ($mailer !== 'smtp') {
            return TestResult::make(HealthStatus::UNSUPPORTED, [TestResult::check('configuration', 'warning', 'The mailer is "'.$mailer.'": there is no SMTP connection to test.')], null, null, 'Only the smtp mailer can be tested.');
        }
        $host = (string) $context->value('host', '');
        $port = (int) $context->value('port', 587);
        $errors = $this->extraValidation(['mailer' => 'smtp', 'host' => $host]);
        if ($host === '' || $errors) {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', $host === '' ? 'The host is missing.' : $errors['host'][0])], null, ErrorCategory::INVALID_CONFIGURATION, $host === '' ? 'The host is missing.' : 'The SMTP host is not approved.');
        }
        $context->guard->assertAllowed('https://'.$host.':'.$port, [strtolower($host)], self::PORTS, allowPrivate: true);

        $checks = [TestResult::check('configuration', 'ok', 'Host and port are present.')];
        $start = microtime(true);
        try {
            $transport = new EsmtpTransport($host, $port, ((string) $context->value('scheme', 'smtp')) === 'smtps');
            if (filled($context->value('username'))) {
                $transport->setUsername((string) $context->value('username'));
                $transport->setPassword((string) $context->value('password', ''));
            }
            $transport->getStream()->setTimeout((float) $context->value('timeout', 15));
            $transport->start();
            $checks[] = TestResult::check('network', 'ok', 'Connected to the SMTP server.');
            $checks[] = TestResult::check('authentication', filled($context->value('username')) ? 'ok' : 'skipped', filled($context->value('username')) ? 'Authentication succeeded.' : 'No username: anonymous relay.');
            $email = (new Email())->from((string) $context->value('from_address', ''))->to((string) $input['recipient'])
                ->subject(($input['subject'] ?? null) ?: 'Talimi e-mail test')
                ->text((($input['message'] ?? null) ?: 'This is an authorized test message from Talimi Integration Management.')."\n\n(Sent by an administrator from Admin > Integrations.)");
            $transport->send($email);
            $transport->stop();
        } catch (\Throwable $e) {
            $message = Redactor::clean($e->getMessage(), $context->secretValues, 200);
            $auth = stripos($message, 'auth') !== false || stripos($message, '535') !== false || stripos($message, 'credentials') !== false;
            $checks[] = TestResult::check($auth ? 'authentication' : 'network', 'failed', $message);

            return TestResult::make($auth ? HealthStatus::INVALID_CREDENTIALS : HealthStatus::NETWORK_ERROR, $checks, $this->ms($start), $auth ? ErrorCategory::AUTHENTICATION_FAILED : ErrorCategory::NETWORK_ERROR, $auth ? 'The SMTP server rejected the credentials.' : 'The SMTP server could not be reached.');
        }
        $checks[] = TestResult::check('provider_accepted', 'ok', 'The SMTP server accepted the message for delivery.');
        $checks[] = TestResult::check('inbox_delivery', 'warning', 'Inbox delivery is not confirmed: ask the recipient to check the inbox (and spam), then confirm below.');

        return TestResult::make(HealthStatus::CONNECTED, $checks, $this->ms($start));
    }

    /** A person confirms they received the last test message; recorded as end-to-end evidence (audited by the runner). */
    private function confirmInbox(\App\Models\User $admin, string $address, ?int $version): TestResult
    {
        $sent = \App\Models\IntegrationTestResult::where('integration_key', $this->key())->where('trigger', 'func:email')
            ->where('requested_by', $admin->id)->where('status', HealthStatus::CONNECTED)->where('created_at', '>=', now()->subDay())->where('config_version', $version)->exists();
        if (! $sent) {
            return TestResult::make(HealthStatus::NOT_TESTED, [TestResult::check('inbox_delivery', 'failed', 'Send a test e-mail first (within the last 24 hours).')], null, ErrorCategory::INVALID_CONFIGURATION, 'No recent test e-mail was sent by you.');
        }

        return TestResult::make(HealthStatus::CONNECTED, [TestResult::check('inbox_delivery', 'ok', 'Inbox delivery was confirmed by '.$admin->email.' (a person, not the mail server).')]);
    }
}
