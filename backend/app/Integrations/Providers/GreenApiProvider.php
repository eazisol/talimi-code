<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Security\Redactor;
use App\Integrations\Services\TestContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** WhatsApp through Green API. The API URL is infrastructure-managed; credentials and the switch are here. */
class GreenApiProvider extends AbstractProvider
{
    public const HOSTS = ['api.green-api.com', '*.green-api.com', 'api.greenapi.com'];

    protected ?string $enabledPath = 'services.whatsapp.enabled';

    public function key(): string
    {
        return 'whatsapp_green_api';
    }

    public function meta(): array
    {
        return [
            'name' => 'WhatsApp (Green API)',
            'description' => 'Receive approved WhatsApp group messages and build course summaries.',
            'category' => 'messaging',
            'icon' => 'message-circle',
            'order' => 100,
            'features' => ['whatsapp_groups', 'whatsapp_summaries'],
            'criticality' => 'optional',
            'supports_enable' => true,
            'supports_test' => true,
            'documentation' => 'https://green-api.com/en/docs/',
            'runtime_updates' => true,
            'external_setup' => 'In the Green API console: authorise the instance with the platform WhatsApp number, set webhookUrl to https://<api host>/api/v1/webhooks/whatsapp and webhookUrlToken to the webhook token saved here (Green API sends it as a Bearer token).',
            'schema_version' => 1,
            'status' => 'supported',
            'webhook_path' => '/api/v1/webhooks/whatsapp',
        ];
    }

    public function fields(): array
    {
        return [
            new Field('id_instance', 'Instance ID', 'text', 'Numeric instance id from the Green API console.', required: true, rules: ['regex:/^[0-9]{4,20}$/'], configPath: 'services.whatsapp.id_instance', envVar: 'GREEN_API_ID_INSTANCE', group: 'credentials'),
            new Field('api_token', 'API token', 'secret', '', required: true, configPath: 'services.whatsapp.api_token', envVar: 'GREEN_API_TOKEN', group: 'credentials'),
            new Field('webhook_secret', 'Webhook token', 'secret', 'Green API does not sign webhooks: it sends this static token as "Authorization: Bearer <token>" (its "webhookUrlToken" setting). Talimi rejects every webhook that does not carry it.', required: true, activation: 'external', setup: 'In the Green API console (or SetSettings) set webhookUrl to the URL shown on the WhatsApp admin page and webhookUrlToken to this same token.', configPath: 'services.whatsapp.webhook_secret', envVar: 'GREEN_API_WEBHOOK_SECRET', group: 'credentials'),
            new Field('timeout', 'Timeout (seconds)', 'number', '', min: 5, max: 120, configPath: 'services.whatsapp.timeout', envVar: 'GREEN_API_TIMEOUT', default: 30, group: 'limits'),
            new Field('api_url', 'API URL', 'readonly', 'Infrastructure-managed.', editable: false, envVar: 'GREEN_API_API_URL', group: 'infrastructure'),
        ];
    }

    public function test(TestContext $context): TestResult
    {
        $id = (string) $context->value('id_instance', '');
        $token = (string) $context->value('api_token', '');
        if ($id === '' || $token === '') {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'Instance id and API token are required.')], null, ErrorCategory::INVALID_CONFIGURATION, 'Missing instance id or token.');
        }
        $checks = [TestResult::check('configuration', 'ok', 'Instance id and token are present.')];
        $base = rtrim((string) config('services.whatsapp.api_url', 'https://api.green-api.com'), '/');
        $url = "{$base}/waInstance{$id}/getStateInstance/{$token}";

        $start = microtime(true);
        try {
            $response = $context->guard->client($url, self::HOSTS)->get($url);
        } catch (\Throwable $e) {
            return $this->fromException($e, $checks, $this->ms($start), $context->secretValues);
        }
        $ms = $this->ms($start);
        if (! $response->successful()) {
            return $this->fromResponse($response, $checks, $ms, array_merge($context->secretValues, [$token]));
        }
        $checks[] = TestResult::check('authentication', 'ok', 'Green API accepted the instance id and token.');

        $state = (string) $response->json('stateInstance', '');
        if ($state !== 'authorized') {
            $checks[] = TestResult::check('resource', 'failed', 'The WhatsApp instance state is "'.Redactor::clean($state ?: 'unknown', [], 40).'": scan the QR code in the Green API console.');

            return TestResult::make(HealthStatus::REAUTHORIZATION_REQUIRED, $checks, $ms, ErrorCategory::AUTHENTICATION_FAILED, 'The WhatsApp instance is not authorised.');
        }
        $checks[] = TestResult::check('resource', 'ok', 'The WhatsApp instance is authorised.');

        $lastMessage = Schema::hasTable('whatsapp_messages') ? DB::table('whatsapp_messages')->max('created_at') : null;
        $checks[] = TestResult::check('end_to_end', $lastMessage ? 'ok' : 'warning', $lastMessage ? 'Last message stored: '.$lastMessage : 'No message has been received yet (webhook not proven).');

        return TestResult::make($lastMessage ? HealthStatus::CONNECTED : HealthStatus::EXTERNAL_SETUP_REQUIRED, $checks, $ms, null, $lastMessage ? null : 'Instance is authorised; the webhook has not delivered a message yet.');
    }
}
