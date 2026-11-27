<?php

namespace Tests\Feature\Integrations;

use App\Integrations\DTOs\HealthStatus;
use App\Integrations\Providers\AiSettingsProvider;
use App\Integrations\Registry\IntegrationRegistry;
use App\Integrations\Services\IntegrationSettingsService;
use App\Models\IntegrationVersion;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/**
 * Provider-specific connection tests and health mapping. All providers are MOCKED here (Http::fake): these
 * tests prove the mapping logic, not that a live provider accepts the credentials.
 */
class IntegrationProvidersTest extends IntegrationTestCase
{
    private function pendingTest(string $key, array $fields, array $post = []): array
    {
        $this->reauth($this->admin());
        $this->save($key, $fields)->assertCreated();

        return $this->postJson("/api/v1/admin/integrations/{$key}/test", array_merge(['target' => 'pending'], $post))->assertOk()->json('data');
    }

    private function fake(array $map): void
    {
        Http::swap(new Factory());
        Http::fake($map);
    }

    public function test_openai_maps_status_codes_and_missing_models(): void
    {
        $this->fake(['api.openai.com/*' => Http::response(['data' => [['id' => 'gpt-4o-mini'], ['id' => 'gpt-transcribe']]], 200)]);
        $this->assertSame('connected', $this->pendingTest('openai', ['api_key' => 'sk-test-0000000000000000'])['status']);

        $this->fake(['api.openai.com/*' => Http::response(['error' => 'bad key'], 401)]);
        $r = $this->postJson('/api/v1/admin/integrations/openai/test', ['target' => 'pending'])->json('data');
        $this->assertSame(HealthStatus::INVALID_CREDENTIALS, $r['status']);
        $this->assertSame('AUTHENTICATION_FAILED', $r['error_category']);

        $this->fake(['api.openai.com/*' => Http::response(['data' => [['id' => 'something-else']]], 200)]);
        $this->assertSame(HealthStatus::PROVIDER_UNAVAILABLE, $this->postJson('/api/v1/admin/integrations/openai/test', ['target' => 'pending'])->json('data.status'));

        $this->fake(['api.openai.com/*' => Http::response('slow down', 429)]);
        $this->assertSame(HealthStatus::RATE_LIMITED, $this->postJson('/api/v1/admin/integrations/openai/test', ['target' => 'pending'])->json('data.status'));
        $this->fake(['api.openai.com/*' => Http::response('down', 503)]);
        $this->assertSame(HealthStatus::PROVIDER_UNAVAILABLE, $this->postJson('/api/v1/admin/integrations/openai/test', ['target' => 'pending'])->json('data.status'));
        $this->fake(['api.openai.com/*' => Http::response('no', 403)]);
        $this->assertSame(HealthStatus::PERMISSION_DENIED, $this->postJson('/api/v1/admin/integrations/openai/test', ['target' => 'pending'])->json('data.status'));
    }

    public function test_gemini_reports_unavailable_models_and_never_runs_a_billed_generation(): void
    {
        $this->fake(['generativelanguage.googleapis.com/*' => Http::response(['models' => [['name' => 'models/gemini-3.6-flash']]], 200)]);
        $result = $this->pendingTest('gemini', ['api_key' => 'AIzaSy-test-key-0000000000000', 'transcribe_model' => 'gemini-9-nonexistent']);
        $this->assertSame(HealthStatus::PROVIDER_UNAVAILABLE, $result['status']);
        $this->assertSame('MODEL_UNAVAILABLE', $result['error_category']);
        Http::assertSentCount(1); // only the model listing, no generateContent
    }

    public function test_google_oauth_distinguishes_bad_client_from_good_client(): void
    {
        $this->reauth($this->admin());
        $this->save('google_oauth', ['client_id' => '123456789-abc.apps.googleusercontent.com', 'client_secret' => 'GOCSPX-wrong-secret-0000000'])->assertCreated();

        $this->fake(['oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_client'], 401)]);
        $this->assertSame(HealthStatus::INVALID_CREDENTIALS, $this->postJson('/api/v1/admin/integrations/google_oauth/test', ['target' => 'pending'])->json('data.status'));

        $this->fake(['oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_grant'], 400)]);
        $this->assertSame('connected', $this->postJson('/api/v1/admin/integrations/google_oauth/test', ['target' => 'pending'])->json('data.status'));
    }

    public function test_calendar_and_drive_report_on_the_shared_client_and_linked_accounts_without_reading_tokens(): void
    {
        $owner = $this->admin();
        $this->signIn($owner);
        $this->postJson('/api/v1/admin/integrations/google_calendar/test', ['target' => 'active'])->assertOk()->assertJsonPath('data.status', HealthStatus::NOT_CONFIGURED);

        config(['services.google.client_id' => 'id', 'services.google.client_secret' => 'secret-secret-secret-secret']);
        app()->forgetInstance(IntegrationSettingsService::class); // re-read the server configuration
        $this->signIn($owner);
        $this->assertSame(HealthStatus::EXTERNAL_SETUP_REQUIRED, $this->postJson('/api/v1/admin/integrations/google_calendar/test', ['target' => 'active'])->json('data.status'));
        // Drive import was approved by the client (on by default); an administrator who switches it off gets a DISABLED answer
        config(['services.google.drive.import_enabled' => false]);
        app()->forgetInstance(IntegrationSettingsService::class);
        $this->signIn($owner);
        $this->postJson('/api/v1/admin/integrations/google_drive/test', ['target' => 'active'])->assertStatus(422)->assertJsonPath('code', 'DISABLED');
        config(['services.google.drive.import_enabled' => true]);
        app()->forgetInstance(IntegrationSettingsService::class);
        $this->signIn($owner);
        // (the controller instance is cached per route inside one test process, so ask the service directly)
        $result = app(\App\Integrations\Services\IntegrationManager::class)->test('google_drive', 'active', $owner);
        $this->assertSame(HealthStatus::EXTERNAL_SETUP_REQUIRED, $result['status']);
    }

    public function test_green_api_requires_an_authorised_instance_and_reports_the_webhook_state(): void
    {
        $fields = ['id_instance' => '1101234567', 'api_token' => 'greenapitoken-0000000000000000', 'webhook_secret' => 'whsec-0000000000000000'];
        $this->fake(['api.green-api.com/*' => Http::response(['stateInstance' => 'notAuthorized'], 200)]);
        $this->assertSame(HealthStatus::REAUTHORIZATION_REQUIRED, $this->pendingTest('whatsapp_green_api', $fields)['status']);

        $this->fake(['api.green-api.com/*' => Http::response(['stateInstance' => 'authorized'], 200)]);
        $result = $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/test', ['target' => 'pending'])->json('data');
        // authorised, but no webhook message has arrived yet: honest "external setup required"
        $this->assertSame(HealthStatus::EXTERNAL_SETUP_REQUIRED, $result['status']);
        $this->assertStringNotContainsString('greenapitoken-0000000000000000', json_encode($result));
    }

    public function test_smtp_host_must_be_approved_and_disabling_discards_mail(): void
    {
        $this->reauth($this->admin());
        $this->save('smtp', ['mailer' => 'smtp', 'host' => 'smtp.unapproved.example', 'from_address' => 'a@example.com'])->assertStatus(422)->assertJsonValidationErrors('host');

        config(['integrations.smtp_allowed_hosts' => 'smtp.approved.example']);
        $this->save('smtp', ['mailer' => 'smtp', 'host' => 'smtp.approved.example', 'port' => 587, 'from_address' => 'a@example.com', 'password' => 'smtp-password-123'])->assertCreated();
        $version = IntegrationVersion::where('integration_key', 'smtp')->first();
        $this->postJson('/api/v1/admin/integrations/smtp/activate', ['version_id' => $version->id, 'approve_untested' => true])->assertOk();
        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtp.approved.example', config('mail.mailers.smtp.host'));

        $this->postJson('/api/v1/admin/integrations/smtp/disable')->assertOk();
        $this->assertSame('array', config('mail.default'), 'disabled = discard, never the server SMTP settings');
        $this->assertSame('', config('mail.mailers.smtp.password'));
    }

    public function test_webxceed_without_a_test_email_is_reported_as_reachable_but_not_verified(): void
    {
        $this->fake(['crm.webxceed.com/*' => Http::response('', 200)]);
        $result = $this->pendingTest('webxceed', ['api_key' => 'crm-api-key-0000000000000000']);
        $this->assertSame(HealthStatus::NOT_TESTED, $result['status']);
        $this->assertSame('skipped', collect($result['checks'])->firstWhere('name', 'authentication')['status']);

        // with the explicit test email the key is really exercised; only the requesting admin receives it
        $this->fake(['crm.webxceed.com/*' => Http::response(['ok' => true], 200)]);
        $this->postJson('/api/v1/admin/integrations/webxceed/test', ['target' => 'pending', 'send_test_email' => true])->assertJsonPath('data.status', 'connected');
        Http::assertSent(fn ($request) => $request['recipients'] === 'owner@example.com');
    }

    public function test_aws_is_reported_as_partial_and_signs_a_non_destructive_head_request(): void
    {
        $this->fake(['*.s3.eu-central-1.amazonaws.com/*' => Http::response('', 200), 's3.eu-central-1.amazonaws.com/*' => Http::response('', 200)]);
        $result = $this->pendingTest('aws_storage', ['access_key_id' => 'AKIATESTKEY000000000', 'secret_access_key' => 'secret-access-key-0000000000000000', 'region' => 'eu-central-1', 'bucket' => 'talimi-test-bucket']);
        $this->assertSame('connected', $result['status']);
        Http::assertSent(fn ($request) => $request->method() === 'HEAD' && str_contains($request->header('Authorization')[0], 'AWS4-HMAC-SHA256') && ! str_contains($request->header('Authorization')[0], 'secret-access-key'));

        $meta = collect($this->getJson('/api/v1/admin/integrations')->json('data'))->firstWhere('key', 'aws_storage');
        $this->assertSame('partial', $meta['status']);
        $this->assertNotEmpty($meta['limitations']);

        $this->fake(['*' => Http::response('', 403)]);
        $this->assertSame(HealthStatus::PERMISSION_DENIED, $this->postJson('/api/v1/admin/integrations/aws_storage/test', ['target' => 'pending'])->json('data.status'));
    }

    public function test_payments_stay_disabled_and_cannot_be_configured_or_enabled(): void
    {
        config(['services.payments.fake' => false]);
        $owner = $this->admin();
        $this->reauth($owner);
        $show = $this->getJson('/api/v1/admin/integrations/payments')->assertOk();
        $this->assertSame([], $show->json('data.fields'));
        $this->assertSame(HealthStatus::DISABLED, $show->json('data.health.status'));
        $this->postJson('/api/v1/admin/integrations/payments/enable')->assertStatus(422);
        $this->save('payments', ['api_key' => 'x'])->assertStatus(422);
        $this->postJson('/api/v1/admin/integrations/payments/test', ['target' => 'active'])->assertOk()->assertJsonPath('data.status', HealthStatus::UNSUPPORTED);
        $this->assertFalse(config('services.payments.fake'));
    }

    public function test_ai_provider_switching_validates_readiness_and_capability_support(): void
    {
        $this->reauth($this->admin());
        config(['services.gemini.api_key' => 'gem-key-000000000000000000', 'services.openai.api_key' => '']);
        app()->forgetInstance(IntegrationSettingsService::class);

        // OpenAI is not configured: switching to it is refused by the readiness test
        $this->save('ai_settings', ['active_provider' => 'openai'])->assertCreated();
        $r = $this->postJson('/api/v1/admin/integrations/ai_settings/test', ['target' => 'pending'])->json('data');
        $this->assertSame(HealthStatus::NOT_CONFIGURED, $r['status']);
        $this->postJson('/api/v1/admin/integrations/ai_settings/activate', ['version_id' => IntegrationVersion::first()->id, 'approve_untested' => true])->assertStatus(422);

        // a per-capability choice must be a provider that implements it, and be ready
        $this->save('ai_settings', ['active_provider' => 'gemini', 'capability_quiz' => 'gemini'])->assertCreated();
        $this->assertSame('connected', $this->postJson('/api/v1/admin/integrations/ai_settings/test', ['target' => 'pending'])->json('data.status'));
        $this->save('ai_settings', ['capability_document' => 'openai'])->assertStatus(422); // read-only: only Gemini does documents

        $fields = collect($this->getJson('/api/v1/admin/integrations/ai_settings')->json('data.fields'))->keyBy('name');
        $this->assertFalse($fields['capability_document']['editable']);
        $this->assertSame(array_keys(AiSettingsProvider::CAPABILITIES), array_map(fn ($n) => substr($n, 11), array_values(array_filter($fields->keys()->all(), fn ($n) => str_starts_with($n, 'capability_') && $n !== 'capability_document'))));
    }

    public function test_every_registered_provider_has_complete_safe_metadata_and_field_definitions(): void
    {
        foreach (app(IntegrationRegistry::class)->all() as $key => $provider) {
            $meta = $provider->meta();
            foreach (['name', 'description', 'category', 'icon', 'order', 'criticality', 'supports_enable', 'supports_test', 'schema_version', 'status'] as $required) {
                $this->assertArrayHasKey($required, $meta, "{$key} lacks {$required}");
            }
            foreach ($provider->fields() as $field) {
                $public = $field->toPublicArray();
                $this->assertArrayNotHasKey('value', $public);
                $this->assertArrayNotHasKey('default', $public, "{$key}.{$field->name} must not expose defaults that could be secrets");
                if ($field->isSensitive()) {
                    $this->assertTrue($field->editable);
                    $this->assertNull($field->default);
                }
            }
        }
    }
}
