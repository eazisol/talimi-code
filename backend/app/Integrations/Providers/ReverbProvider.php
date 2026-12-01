<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Services\TestContext;

/**
 * Laravel Reverb (realtime chat). Three components must hold the same credentials before a change is real:
 * the Reverb SERVER process, the PUBLISHER (this Laravel app) and the PUBLIC CLIENT build (VITE_REVERB_APP_KEY).
 * Saving here only changes what the publisher uses; the page therefore reports "restart required" until a
 * publish test succeeds against the server, and never restarts a service itself.
 */
class ReverbProvider extends AbstractProvider
{
    public function key(): string
    {
        return 'reverb';
    }

    public function meta(): array
    {
        return [
            'name' => 'Laravel Reverb',
            'description' => 'Realtime messaging (WebSocket server, publisher and public client).',
            'category' => 'notifications',
            'icon' => 'radio',
            'order' => 90,
            'features' => ['realtime_chat'],
            'criticality' => 'optional',
            'supports_enable' => false,
            'supports_test' => true,
            'documentation' => 'https://laravel.com/docs/reverb',
            'runtime_updates' => false,
            'restart_note' => 'App id, key and secret must also be changed on the Reverb server and (key) in the public web build before they work.',
            'external_setup' => 'Run the Reverb server (see docs/release/REVERB-STAGING-FIX.md): process on the server port, reverse-proxy rules for /app and /apps, and VITE_REVERB_* in the web build.',
            'schema_version' => 1,
            'status' => 'supported',
        ];
    }

    public function fields(): array
    {
        return [
            new Field('app_id', 'App ID', 'text', '', required: true, rules: ['regex:/^[A-Za-z0-9_\-]{1,64}$/'], activation: 'restart', configPath: 'broadcasting.connections.reverb.app_id', envVar: 'REVERB_APP_ID', group: 'credentials'),
            new Field('app_key', 'App key', 'text', 'Public identifier; also baked into the web build as VITE_REVERB_APP_KEY.', required: true, rules: ['regex:/^[A-Za-z0-9_\-]{4,128}$/'], activation: 'restart', configPath: 'broadcasting.connections.reverb.key', envVar: 'REVERB_APP_KEY', group: 'credentials'),
            new Field('app_secret', 'App secret', 'secret', '', required: true, activation: 'restart', configPath: 'broadcasting.connections.reverb.secret', envVar: 'REVERB_APP_SECRET', group: 'credentials'),
            new Field('publish_timeout', 'Publish timeout (seconds)', 'number', 'A dead Reverb must fail fast instead of holding a chat request.', min: 1, max: 30, configPath: 'broadcasting.connections.reverb.client_options.timeout', envVar: 'REVERB_PUBLISH_TIMEOUT', default: 3, group: 'limits'),
            new Field('host', 'Public host', 'readonly', 'Infrastructure-managed.', editable: false, envVar: 'REVERB_HOST', group: 'infrastructure'),
            new Field('port', 'Public port', 'readonly', 'Infrastructure-managed.', editable: false, envVar: 'REVERB_PORT', group: 'infrastructure'),
            new Field('scheme', 'Scheme', 'readonly', 'Infrastructure-managed.', editable: false, envVar: 'REVERB_SCHEME', group: 'infrastructure'),
            new Field('server_port', 'Server listen port', 'readonly', 'Infrastructure-managed.', editable: false, envVar: 'REVERB_SERVER_PORT', group: 'infrastructure'),
        ];
    }

    public function apply(array $values, bool $enabled): void
    {
        parent::apply($values, $enabled);
        // The Reverb server config mirrors the publisher credentials for the in-process use (tests, artisan).
        foreach (['app_id' => 'app_id', 'app_key' => 'key', 'app_secret' => 'secret'] as $field => $target) {
            if (config('reverb.apps.apps.0') !== null) {
                config(['reverb.apps.apps.0.'.$target => $enabled || $field !== 'app_secret' ? ($values[$field] ?? config('reverb.apps.apps.0.'.$target)) : '']);
            }
        }
    }

    public function requiredActions(array $changedFields): array
    {
        $actions = [];
        if (array_intersect($changedFields, ['app_id', 'app_key', 'app_secret'])) {
            $actions[] = ['type' => 'restart', 'message' => 'Restart the Reverb server process so it loads the new app credentials. Talimi never restarts services itself.'];
        }
        if (in_array('app_key', $changedFields, true)) {
            $actions[] = ['type' => 'rebuild', 'message' => 'Set VITE_REVERB_APP_KEY to the new key and rebuild/redeploy the web front end.'];
        }

        return $actions;
    }

    public function test(TestContext $context): TestResult
    {
        $id = (string) $context->value('app_id', '');
        $key = (string) $context->value('app_key', '');
        $secret = (string) $context->value('app_secret', '');
        if ($id === '' || $key === '' || $secret === '') {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'App id, key and secret are all required.')], null, ErrorCategory::INVALID_CONFIGURATION, 'Missing Reverb credentials.');
        }
        $checks = [TestResult::check('configuration', 'ok', 'App id, key and secret are present.')];

        $options = (array) config('broadcasting.connections.reverb.options', []);
        $host = (string) ($options['host'] ?? '');
        $scheme = (string) ($options['scheme'] ?? 'https');
        $port = (int) ($options['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($host === '') {
            $checks[] = TestResult::check('network', 'failed', 'REVERB_HOST is not set on the server.');

            return TestResult::make(HealthStatus::NOT_CONFIGURED, $checks, null, ErrorCategory::INVALID_CONFIGURATION, 'The Reverb host is not configured on the server.');
        }

        // Signed (Pusher protocol) publish of a harmless event to a channel nobody listens to: the server only
        // accepts it when app id, key and secret all match, which proves the publisher and the server agree.
        $path = '/apps/'.$id.'/events';
        $body = json_encode(['name' => 'integration.check', 'channels' => ['private-integration-check'], 'data' => '{}']);
        $params = ['auth_key' => $key, 'auth_timestamp' => (string) time(), 'auth_version' => '1.0', 'body_md5' => md5($body)];
        ksort($params);
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $params['auth_signature'] = hash_hmac('sha256', "POST\n{$path}\n{$query}", $secret);
        $url = $scheme.'://'.$host.':'.$port.$path.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        $start = microtime(true);
        try {
            // Infrastructure-controlled exception: the Reverb host comes from server configuration only.
            $response = $context->guard->client($url, [strtolower($host)], [$port], allowPrivate: true)
                ->withBody($body, 'application/json')
                ->timeout(max(2, (int) $context->value('publish_timeout', 3) + 2))
                ->post($url);
        } catch (\Throwable $e) {
            $checks[] = TestResult::check('network', 'failed', 'The Reverb server did not answer.');

            return TestResult::make(HealthStatus::NETWORK_ERROR, $checks, $this->ms($start), ErrorCategory::NETWORK_ERROR, 'The Reverb server could not be reached from the application.');
        }
        $ms = $this->ms($start);
        $checks[] = TestResult::check('network', 'ok', 'The Reverb server answered.');

        if (in_array($response->status(), [401, 403], true)) {
            $checks[] = TestResult::check('authentication', 'failed', 'The server rejected the app credentials. If they were just changed, the Reverb server has not been restarted with them yet.');

            return TestResult::make(HealthStatus::RESTART_REQUIRED, $checks, $ms, ErrorCategory::AUTHENTICATION_FAILED, 'Publisher and server do not agree on the credentials.');
        }
        if (! $response->successful()) {
            return $this->fromResponse($response, $checks, $ms, $context->secretValues);
        }
        $checks[] = TestResult::check('authentication', 'ok', 'The server accepted a signed publish.');
        $checks[] = TestResult::check('end_to_end', 'skipped', 'The public WebSocket handshake and the web build key can only be verified from a browser.');

        return TestResult::make(HealthStatus::CONNECTED, $checks, $ms);
    }

    public function functionalTests(array $values = []): array
    {
        return [[
            'id' => 'websocket', 'title' => 'Authenticated WebSocket event delivery', 'kind' => 'browser', 'writes' => false, 'proves_end_to_end' => true, 'trigger' => 'func:ws',
            'targets' => ['active'], 'limit' => ['attempts' => 10, 'minutes' => 10],
            'description' => 'Your browser subscribes to a private channel through the WebSocket, the server publishes one isolated test event and your browser must receive it. A polling fallback does not count.',
            'inputs' => [],
        ]];
    }
}
