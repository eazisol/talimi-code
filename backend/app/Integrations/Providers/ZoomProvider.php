<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Security\Redactor;
use App\Integrations\Services\TestContext;
use App\Services\Zoom\ZoomApi;
use App\Services\Zoom\ZoomApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zoom (Server-to-Server OAuth) for chat video meetings. Talimi-managed Zoom hosts create the meetings through the
 * Zoom REST API; the host start URL is never exposed. Webhooks are verified with the webhook secret token.
 * Business code reads config('services.zoom.*') only; the resolver fills it.
 */
class ZoomProvider extends AbstractProvider
{
    protected ?string $enabledPath = 'services.zoom.enabled';

    public function key(): string
    {
        return 'zoom';
    }

    public function meta(): array
    {
        return [
            'name' => 'Zoom',
            'description' => 'Real Zoom meetings created from the Student/Provider chat, with webhooks, cloud recordings and meeting summaries.',
            'category' => 'meetings',
            'icon' => 'video',
            'order' => 110,
            'features' => ['zoom_meetings', 'zoom_recordings'],
            'criticality' => 'optional',
            'supports_enable' => true,
            'supports_test' => true,
            'documentation' => 'https://developers.zoom.us/docs/internal-apps/s2s-oauth/',
            'runtime_updates' => true,
            'external_setup' => 'In the Zoom App Marketplace create a Server-to-Server OAuth app, add the scopes listed in the guide, set the webhook event subscription to the Talimi webhook URL with the webhook secret token saved here, then activate the app.',
            'limitations' => 'Talimi-managed Zoom hosts only. A Zoom host runs one meeting at a time unless the account has extra capacity, and cloud recording needs a licensed (Pro or higher) host.',
            'schema_version' => 1,
            'status' => 'supported',
            'webhook_path' => '/api/v1/webhooks/zoom',
        ];
    }

    public function fields(): array
    {
        return [
            new Field('account_id', 'Account ID', 'text', 'Account ID of the Zoom Server-to-Server OAuth app.', required: true, rules: ['regex:/^[A-Za-z0-9_\-]{6,64}$/'], configPath: 'services.zoom.account_id', envVar: 'ZOOM_ACCOUNT_ID', group: 'credentials'),
            new Field('client_id', 'Client ID', 'text', 'Client ID of the Zoom app.', required: true, rules: ['regex:/^[A-Za-z0-9_\-]{6,64}$/'], configPath: 'services.zoom.client_id', envVar: 'ZOOM_CLIENT_ID', group: 'credentials'),
            new Field('client_secret', 'Client secret', 'secret', '', required: true, configPath: 'services.zoom.client_secret', envVar: 'ZOOM_CLIENT_SECRET', group: 'credentials'),
            new Field('webhook_secret_token', 'Webhook secret token', 'secret', 'Zoom signs every webhook with this token. Talimi rejects any webhook whose signature does not match.', required: true, activation: 'external', setup: 'In the Zoom app > Feature > Event Subscriptions copy the "Secret Token" shown there, or let Talimi generate one and paste it into Zoom.', configPath: 'services.zoom.webhook_secret_token', envVar: 'ZOOM_WEBHOOK_SECRET_TOKEN', group: 'credentials'),
            new Field('host_emails', 'Talimi-managed Zoom hosts', 'text', 'Comma-separated e-mail addresses of the licensed Zoom users that host meetings (one meeting at a time each).', required: true, rules: ['regex:/^[A-Za-z0-9._%+\-@, ]*$/'], configPath: 'services.zoom.host_emails', envVar: 'ZOOM_HOST_EMAILS', group: 'hosting'),
            new Field('max_duration_minutes', 'Maximum meeting duration (minutes)', 'number', 'Longest meeting a provider may schedule. Zoom limits depend on the licence of the host.', min: 15, max: 1440, configPath: 'services.zoom.max_duration_minutes', envVar: 'ZOOM_MAX_DURATION_MINUTES', default: 60, group: 'limits'),
            new Field('recording_enabled', 'Allow cloud recording (with consent)', 'boolean', 'Recording is only started when the meeting has recording consent. It needs a licensed host with cloud recording.', configPath: 'services.zoom.recording_enabled', envVar: 'ZOOM_RECORDING_ENABLED', default: false, group: 'limits'),
            new Field('timeout', 'Timeout (seconds)', 'number', '', min: 5, max: 60, configPath: 'services.zoom.timeout', envVar: 'ZOOM_TIMEOUT', default: 20, group: 'limits'),
            new Field('api_url', 'API URL', 'readonly', 'Infrastructure-managed.', editable: false, envVar: 'ZOOM_API_URL', group: 'infrastructure'),
        ];
    }

    public function extraValidation(array $values): array
    {
        $errors = [];
        foreach ($this->hosts($values['host_emails'] ?? []) as $email) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors['host_emails'] = 'Every Zoom host must be a valid e-mail address.';
            }
        }

        return $errors;
    }

    /** @return array<int,string> */
    private function hosts(mixed $value): array
    {
        $list = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map(fn ($e) => strtolower(trim((string) $e)), $list)));
    }

    private function api(TestContext $context): ZoomApi
    {
        return new ZoomApi(
            (string) $context->value('account_id', ''), (string) $context->value('client_id', ''), (string) $context->value('client_secret', ''),
            rtrim((string) config('services.zoom.api_url', 'https://api.zoom.us/v2'), '/'), (string) config('services.zoom.oauth_url', 'https://zoom.us/oauth/token'),
            (int) $context->value('timeout', 20), $context->guard,
        );
    }

    public function test(TestContext $context): TestResult
    {
        foreach (['account_id', 'client_id', 'client_secret'] as $required) {
            if ((string) $context->value($required, '') === '') {
                return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'Account ID, Client ID and Client secret are required.')], null, ErrorCategory::INVALID_CONFIGURATION, 'Missing Zoom credentials.');
            }
        }
        $checks = [TestResult::check('configuration', 'ok', 'Account ID, Client ID and Client secret are present.')];
        $hosts = $this->hosts($context->value('host_emails', ''));
        $checks[] = $hosts === []
            ? TestResult::check('hosts', 'warning', 'No Zoom host is configured yet: add at least one licensed host.')
            : TestResult::check('hosts', 'ok', count($hosts).' Zoom host(s) configured.');

        $api = $this->api($context);
        $start = microtime(true);
        try {
            $token = $api->token(true);
        } catch (ZoomApiException $e) {
            $checks[] = TestResult::check('authentication', 'failed', Redactor::clean($e->getMessage().' '.$e->reason, $context->secretValues, 160));

            return TestResult::make(HealthStatus::INVALID_CREDENTIALS, $checks, $this->ms($start), ErrorCategory::AUTHENTICATION_FAILED, 'Zoom did not accept the credentials.');
        } catch (\Throwable $e) {
            return $this->fromException($e, $checks, $this->ms($start), $context->secretValues);
        }
        $checks[] = TestResult::check('authentication', 'ok', 'Zoom issued an access token (valid '.(int) ($token['expires_in'] / 60).' minutes).');

        $scopes = preg_split('/\s+/', trim($token['scope'])) ?: [];
        $needMeeting = (bool) array_filter($scopes, fn ($s) => str_starts_with($s, 'meeting:write') || $s === 'meeting:write:admin' || $s === 'meeting:master');
        $checks[] = $needMeeting
            ? TestResult::check('permissions', 'ok', 'The app may create meetings.')
            : TestResult::check('permissions', 'failed', 'The app has no meeting write scope: add the scopes listed in the guide and activate the app again.');
        if (! $needMeeting) {
            return TestResult::make(HealthStatus::PERMISSION_DENIED, $checks, $this->ms($start), ErrorCategory::PERMISSION_DENIED, 'The Zoom app lacks the meeting scopes.');
        }

        if ($hosts !== []) {
            try {
                $user = $api->getUser($hosts[0]);
                $licensed = (int) ($user['type'] ?? 1) >= 2;
                $checks[] = TestResult::check('resource', 'ok', 'The first Zoom host exists'.($licensed ? ' and has a licensed (Pro or higher) account.' : ' but is a Basic user: meetings are limited to 40 minutes and cloud recording is unavailable.'));
                if (! $licensed) {
                    $checks[] = TestResult::check('licence', 'warning', 'Use a licensed host for long meetings and recordings.');
                }
            } catch (ZoomApiException $e) {
                $checks[] = TestResult::check('resource', 'failed', 'The first Zoom host could not be read: '.Redactor::clean($e->reason ?: $e->getMessage(), $context->secretValues, 120));

                return TestResult::make(HealthStatus::DEGRADED, $checks, $this->ms($start), $e->isRateLimited() ? ErrorCategory::RATE_LIMITED : ErrorCategory::INVALID_CONFIGURATION, 'The Zoom host is not usable.');
            }
        }

        $received = Schema::hasTable('zoom_webhook_events') ? DB::table('zoom_webhook_events')->max('received_at') : null;
        $checks[] = TestResult::check('end_to_end', $received ? 'ok' : 'warning', $received ? 'Last Zoom webhook received: '.$received : 'No Zoom webhook has been received yet (webhook not proven).');

        return TestResult::make($received ? HealthStatus::CONNECTED : HealthStatus::EXTERNAL_SETUP_REQUIRED, $checks, $this->ms($start), null, $received ? null : 'Credentials work; the webhook has not delivered an event yet.');
    }

    public function functionalTests(array $values = []): array
    {
        return [
            [
                'id' => 'meeting_create', 'title' => 'Create and delete an isolated test meeting', 'kind' => 'server', 'writes' => true, 'proves_end_to_end' => false, 'trigger' => 'func:zoom-meeting',
                'targets' => ['active', 'pending'], 'limit' => ['attempts' => 4, 'minutes' => 10],
                'description' => 'Creates one 15-minute meeting titled "[Talimi integration test]" on the first configured Zoom host, checks that Zoom returned a join link and a host link (the host link is never shown), then deletes only that meeting. Nobody is invited.',
                'inputs' => [],
            ],
            [
                'id' => 'webhook_receipt', 'title' => 'Check the last Zoom webhook receipt', 'kind' => 'server', 'writes' => false, 'proves_end_to_end' => true, 'trigger' => 'func:zoom-hook',
                'targets' => ['active'], 'limit' => ['attempts' => 20, 'minutes' => 10],
                'description' => 'Reads when Zoom last delivered a signed webhook (so the secret token is right and Zoom reaches Talimi) and how many arrived in the last 24 hours. Start and end a meeting first.',
                'inputs' => [],
            ],
            [
                'id' => 'recording_availability', 'title' => 'Check cloud-recording availability', 'kind' => 'server', 'writes' => false, 'proves_end_to_end' => false, 'trigger' => 'func:zoom-rec',
                'targets' => ['active', 'pending'], 'limit' => ['attempts' => 10, 'minutes' => 10],
                'description' => 'Asks Zoom for the recordings of the first host in the last 7 days (read only). It shows whether the app may read recordings and how many exist; nothing is downloaded or changed.',
                'inputs' => [],
            ],
        ];
    }

    public function runFunctional(string $id, TestContext $context, array $input, \App\Models\User $admin): TestResult
    {
        return match ($id) {
            'meeting_create' => $this->meetingCreate($context),
            'webhook_receipt' => $this->webhookReceipt(),
            'recording_availability' => $this->recordingAvailability($context),
            default => parent::runFunctional($id, $context, $input, $admin),
        };
    }

    private function meetingCreate(TestContext $context): TestResult
    {
        $hosts = $this->hosts($context->value('host_emails', ''));
        if ($hosts === []) {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('hosts', 'failed', 'Add at least one Zoom host first.')], null, ErrorCategory::INVALID_CONFIGURATION, 'No Zoom host.');
        }
        $api = $this->api($context);
        $checks = [];
        $meetingId = null;
        $t = microtime(true);
        try {
            $m = $api->createMeeting($hosts[0], '[Talimi integration test]', now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z'), 15, 'UTC');
            $meetingId = $m['id'];
            $checks[] = TestResult::check('meeting_create', $meetingId !== '' ? 'ok' : 'failed', 'Zoom created an isolated test meeting.');
            $checks[] = TestResult::check('join_link', str_starts_with($m['join_url'], 'https://') ? 'ok' : 'failed', 'Zoom returned a join link.');
            $checks[] = TestResult::check('host_link', str_starts_with($m['start_url'], 'https://') ? 'ok' : 'failed', 'Zoom returned a host link (never displayed or stored by this test).');
        } catch (ZoomApiException $e) {
            $checks[] = TestResult::check('meeting_create', 'failed', Redactor::clean($e->reason ?: $e->getMessage(), $context->secretValues, 140));

            return TestResult::make($e->isRateLimited() ? HealthStatus::RATE_LIMITED : HealthStatus::DEGRADED, $checks, $this->ms($t), $e->isRateLimited() ? ErrorCategory::RATE_LIMITED : ErrorCategory::PROVIDER_UNAVAILABLE, 'The test meeting could not be created.');
        } catch (\Throwable $e) {
            return $this->fromException($e, $checks, $this->ms($t), $context->secretValues);
        } finally {
            if ($meetingId) {
                try {
                    $deleted = $api->deleteMeeting($meetingId);
                    $checks[] = TestResult::check('meeting_delete', $deleted ? 'ok' : 'failed', $deleted ? 'The test meeting was deleted.' : 'The test meeting could not be deleted: remove it in Zoom.');
                } catch (\Throwable) {
                    $checks[] = TestResult::check('meeting_delete', 'failed', 'The test meeting could not be deleted: remove it in Zoom.');
                }
            }
        }
        $failed = collect($checks)->contains(fn ($c) => $c['status'] === 'failed');

        return TestResult::make($failed ? HealthStatus::DEGRADED : HealthStatus::CONNECTED, $checks, $this->ms($t), $failed ? ErrorCategory::UNKNOWN_ERROR : null, $failed ? 'The meeting round trip did not fully succeed.' : null);
    }

    private function webhookReceipt(): TestResult
    {
        if (! Schema::hasTable('zoom_webhook_events')) {
            return TestResult::make(HealthStatus::EXTERNAL_SETUP_REQUIRED, [TestResult::check('webhook', 'warning', 'No Zoom webhook has been received yet (webhook not proven).')], null, null, 'The webhook has not delivered an event yet.');
        }
        $last = DB::table('zoom_webhook_events')->where('signature_valid', true)->max('received_at');
        $day = DB::table('zoom_webhook_events')->where('signature_valid', true)->where('received_at', '>=', now()->subDay())->count();
        if (! $last) {
            return TestResult::make(HealthStatus::EXTERNAL_SETUP_REQUIRED, [TestResult::check('webhook', 'warning', 'No Zoom webhook has been received yet (webhook not proven).')], null, null, 'The webhook has not delivered an event yet.');
        }

        return TestResult::make(HealthStatus::CONNECTED, [TestResult::check('webhook', 'ok', 'Last signed Zoom webhook: '.$last.' ('.$day.' in the last 24 hours).')]);
    }

    private function recordingAvailability(TestContext $context): TestResult
    {
        $hosts = $this->hosts($context->value('host_emails', ''));
        if ($hosts === []) {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('hosts', 'failed', 'Add at least one Zoom host first.')], null, ErrorCategory::INVALID_CONFIGURATION, 'No Zoom host.');
        }
        $t = microtime(true);
        try {
            $data = $this->api($context)->listRecordings($hosts[0], now()->subDays(7)->format('Y-m-d'), now()->format('Y-m-d'));
        } catch (ZoomApiException $e) {
            $perm = in_array($e->status, [400, 401, 403], true);

            return TestResult::make($perm ? HealthStatus::PERMISSION_DENIED : HealthStatus::DEGRADED, [TestResult::check('recordings', 'failed', 'Zoom did not allow reading recordings: '.Redactor::clean($e->reason ?: $e->getMessage(), $context->secretValues, 120).' Add the recording scopes and use a licensed host.')], $this->ms($t), $perm ? ErrorCategory::PERMISSION_DENIED : ErrorCategory::PROVIDER_UNAVAILABLE, 'Recordings could not be read.');
        } catch (\Throwable $e) {
            return $this->fromException($e, [], $this->ms($t), $context->secretValues);
        }
        $count = count((array) ($data['meetings'] ?? []));

        return TestResult::make(HealthStatus::CONNECTED, [TestResult::check('recordings', 'ok', 'The app may read recordings; '.$count.' recorded meeting(s) in the last 7 days.')], $this->ms($t));
    }
}
