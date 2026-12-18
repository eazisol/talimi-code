<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Services\IntegrationSettingsService;
use App\Integrations\Services\TestContext;
use App\Services\FileService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Google OAuth is the ONE shared credential for sign-in, Calendar and Drive. The Calendar and Drive
 * integrations only hold their own settings and report on the shared configuration; they never store a
 * second copy of the client id/secret. Individual users' OAuth tokens are never read or shown here.
 */
class GoogleOAuthProvider extends AbstractProvider
{
    public const TOKEN_HOST = ['oauth2.googleapis.com'];

    public function key(): string
    {
        return 'google_oauth';
    }

    public function meta(): array
    {
        return [
            'name' => 'Google OAuth',
            'description' => 'Shared Google client used for sign-in with Google, Calendar and Drive.',
            'category' => 'authentication',
            'icon' => 'key',
            'order' => 40,
            'features' => ['google_login', 'calendar', 'drive'],
            'criticality' => 'optional',
            'supports_enable' => false,
            'supports_test' => true,
            'documentation' => 'https://developers.google.com/identity/protocols/oauth2',
            'runtime_updates' => true,
            'external_setup' => 'In Google Cloud Console create an OAuth client (Web application) and add the redirect URI shown here under "Authorized redirect URIs". Add test users while the consent screen is in testing.',
            'schema_version' => 1,
            'status' => 'supported',
            'impact_warning' => 'Replacing the client can invalidate existing Google links: users may need to reconnect Calendar/Drive. Existing tokens are never deleted by this page.',
        ];
    }

    public function fields(): array
    {
        return [
            new Field('client_id', 'Client ID', 'text', 'OAuth client id (ends in .apps.googleusercontent.com).', required: true, rules: ['regex:/^[A-Za-z0-9._\-]{10,200}$/'], configPath: 'services.google.client_id', envVar: 'GOOGLE_CLIENT_ID', group: 'credentials'),
            new Field('client_secret', 'Client secret', 'secret', 'OAuth client secret.', required: true, configPath: 'services.google.client_secret', envVar: 'GOOGLE_CLIENT_SECRET', group: 'credentials'),
            new Field('redirect_uri', 'Redirect URI', 'readonly', 'Derived from the server environment; register exactly this value in Google Cloud.', editable: false, envVar: 'GOOGLE_REDIRECT_URI', group: 'infrastructure'),
        ];
    }

    public function requiredActions(array $changedFields): array
    {
        $actions = parent::requiredActions($changedFields);
        if (array_intersect($changedFields, ['client_id', 'client_secret'])) {
            $actions[] = ['type' => 'reconnect', 'message' => 'Users who linked Google with the previous client may need to reconnect. Their stored tokens are not deleted.'];
        }

        return $actions;
    }

    public function test(TestContext $context): TestResult
    {
        $id = (string) $context->value('client_id', '');
        $secret = (string) $context->value('client_secret', '');
        if ($id === '' || $secret === '') {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'The client id and secret are both required.')], null, ErrorCategory::INVALID_CONFIGURATION, 'Missing client id or secret.');
        }
        $checks = [TestResult::check('configuration', 'ok', 'Client id and secret are present.')];
        $redirect = (string) config('services.google.redirect');
        $checks[] = $redirect !== ''
            ? TestResult::check('configuration', 'ok', 'Redirect URI: '.$redirect)
            : TestResult::check('configuration', 'warning', 'GOOGLE_REDIRECT_URI is not set on the server.');

        // Google answers an invalid code differently for a valid vs an invalid client: invalid_grant means the
        // client id/secret were accepted, invalid_client means they were not. No user token is involved.
        $url = (string) config('services.google.oauth_token_url', 'https://oauth2.googleapis.com/token');
        $start = microtime(true);
        try {
            $response = $context->guard->client($url, self::TOKEN_HOST)->asForm()->post($url, [
                'grant_type' => 'authorization_code', 'code' => 'integration-check', 'redirect_uri' => $redirect ?: 'https://localhost/',
                'client_id' => $id, 'client_secret' => $secret,
            ]);
        } catch (\Throwable $e) {
            return $this->fromException($e, $checks, $this->ms($start), $context->secretValues);
        }
        $ms = $this->ms($start);
        $error = (string) $response->json('error', '');

        if ($error === 'invalid_client' || $response->status() === 401) {
            $checks[] = TestResult::check('authentication', 'failed', 'Google rejected the client id or secret.');

            return TestResult::make(HealthStatus::INVALID_CREDENTIALS, $checks, $ms, ErrorCategory::AUTHENTICATION_FAILED, 'Google rejected the client credentials.');
        }
        if ($response->serverError()) {
            return $this->fromResponse($response, $checks, $ms, $context->secretValues);
        }
        $checks[] = TestResult::check('authentication', 'ok', 'Google accepted the client credentials.');
        $checks[] = TestResult::check('permissions', 'skipped', 'Calendar and Drive scopes are verified per user at consent time; this page never reads user tokens.');

        return TestResult::make(HealthStatus::CONNECTED, $checks, $ms);
    }

    public function functionalTests(array $values = []): array
    {
        return [[
            'id' => 'authorization', 'title' => 'Test an authorized Google sign-in', 'kind' => 'interactive', 'writes' => false, 'proves_end_to_end' => true, 'trigger' => 'func:oauth',
            'targets' => ['active'], 'limit' => ['attempts' => 6, 'minutes' => 10],
            'description' => 'Opens Google\'s consent screen with the sign-in scopes only. Nothing is linked, no account is created or changed and no token is stored: only the outcome and the granted scopes are recorded.',
            'inputs' => [],
        ]];
    }
}
