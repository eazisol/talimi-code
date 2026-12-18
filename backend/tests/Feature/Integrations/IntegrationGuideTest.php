<?php

namespace Tests\Feature\Integrations;

use App\Integrations\DTOs\HealthStatus;
use App\Integrations\Services\IntegrationStatusResolver;
use App\Models\IntegrationAuditLog;
use Illuminate\Support\Facades\Http;

/** The self-service configuration guide (owner request 2026-12-01): content, dynamic URLs, secret handling, nine statuses. */
class IntegrationGuideTest extends IntegrationTestCase
{
    public function test_every_registered_integration_carries_a_guide_with_credentials_and_steps(): void
    {
        $this->signIn($this->admin());
        $list = $this->getJson('/api/v1/admin/integrations')->assertOk()->json('data');
        $this->assertNotEmpty($list);

        foreach ($list as $item) {
            $detail = $this->getJson('/api/v1/admin/integrations/'.$item['key'])->assertOk()->json('data');
            $guide = $detail['guide'];
            $this->assertNotEmpty($guide['purpose'], $item['key'].' needs a purpose');
            $this->assertNotEmpty($guide['verification'], $item['key'].' needs verification steps');
            $this->assertArrayHasKey('state', $detail['status_detail']);
            $this->assertNotSame('', $detail['status_detail']['next_action']);
            // credential names come from the real schema, never from free text
            $schema = array_column($detail['fields'], 'name');
            foreach ($guide['credentials'] as $credential) {
                $this->assertContains($credential['field'], $schema);
            }
        }
    }

    public function test_environment_urls_come_from_configuration_not_from_the_source(): void
    {
        config(['app.url' => 'https://api.prod.example.test', 'app.frontend_url' => 'https://app.prod.example.test', 'services.google.redirect' => null]);
        $this->signIn($this->admin());

        $wa = $this->getJson('/api/v1/admin/integrations/whatsapp_green_api')->assertOk()->json('data.guide');
        $values = collect($wa['external'])->flatMap(fn ($b) => $b['values'])->keyBy('name');
        $this->assertSame('https://api.prod.example.test/api/v1/webhooks/whatsapp', $values['webhookUrl']['value']);

        $google = $this->getJson('/api/v1/admin/integrations/google_oauth')->assertOk()->json('data.guide');
        $gv = collect($google['external'])->flatMap(fn ($b) => $b['values'])->pluck('value')->all();
        $this->assertContains('https://app.prod.example.test', $gv);
        $this->assertContains('https://api.prod.example.test/api/v1/auth/google/callback', $gv);

        // a different environment shows different values: nothing is hard-coded
        config(['app.url' => 'https://api.staging.example.test']);
        $again = $this->getJson('/api/v1/admin/integrations/whatsapp_green_api')->json('data.guide');
        $this->assertStringContainsString('staging', json_encode($again['external']));
        $this->assertStringNotContainsString('api.prod.example.test', json_encode($again['external']));
    }

    public function test_the_webhook_token_is_generated_encrypted_and_only_revealed_after_reauth_with_an_audit_row(): void
    {
        $owner = $this->admin();
        $this->signIn($owner);

        // no re-authentication yet: refused
        $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/secrets/webhook_secret/generate')->assertStatus(428);

        $this->reauth($owner);
        $res = $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/secrets/webhook_secret/generate')->assertCreated();
        $token = $res->json('value');
        $this->assertSame(48, strlen($token));
        // the normal description never contains the secret
        $this->assertStringNotContainsString($token, json_encode($res->json('data')));
        $this->assertStringNotContainsString($token, json_encode($this->getJson('/api/v1/admin/integrations/whatsapp_green_api')->json()));

        $revealed = $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/secrets/webhook_secret/reveal')->assertOk()->json('value');
        $this->assertSame($token, $revealed);
        $this->assertTrue(IntegrationAuditLog::where('action', 'reveal_secret')->exists());
        $this->assertTrue(IntegrationAuditLog::where('action', 'generate_secret')->exists());
        foreach (IntegrationAuditLog::all() as $row) {
            $this->assertStringNotContainsString($token, json_encode($row->getAttributes()));
        }
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsString($token, $line);
        }
    }

    public function test_provider_issued_credentials_can_never_be_revealed_or_generated(): void
    {
        $owner = $this->admin();
        $this->reauth($owner);
        $this->save('whatsapp_green_api', ['id_instance' => '1101000001', 'api_token' => 'abc123abc123abc123abc123'])->assertCreated();

        $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/secrets/api_token/reveal')->assertForbidden();
        $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/secrets/api_token/generate')->assertForbidden();
        $this->postJson('/api/v1/admin/integrations/gemini/secrets/api_key/reveal')->assertForbidden();
    }

    public function test_non_admins_and_unprivileged_admins_cannot_use_the_secret_endpoints(): void
    {
        $this->signIn($this->student());
        $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/secrets/webhook_secret/generate')->assertForbidden();
        $this->signIn($this->admin('other@example.com'));
        $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/secrets/webhook_secret/reveal')->assertForbidden();
    }

    public function test_authentication_alone_is_never_reported_as_operational(): void
    {
        $r = new IntegrationStatusResolver();
        $connected = fn (array $checks) => ['status' => HealthStatus::CONNECTED, 'last_tested_at' => now()->toIso8601String(), 'checks' => $checks, 'reason' => ''];

        $this->assertSame('end_to_end_pending', $r->resolve($connected([['name' => 'end_to_end', 'status' => 'skipped', 'message' => 'x']]), [], true, null)['state']);
        $this->assertSame('connection_verified', $r->resolve($connected([['name' => 'authentication', 'status' => 'ok', 'message' => '']]), [], true, null)['state']);
        $this->assertSame('operational', $r->resolve($connected([['name' => 'end_to_end', 'status' => 'ok', 'message' => '']]), [], true, null)['state']);
        $this->assertSame('not_configured', $r->resolve(['status' => HealthStatus::NOT_CONFIGURED], ['API key'], false, null)['state']);
        $this->assertSame('missing_credentials', $r->resolve(['status' => HealthStatus::NOT_CONFIGURED], ['API token'], true, null)['state']);
        $this->assertSame('pending_configuration', $r->resolve($connected([]), [], true, 3)['state']);
        $this->assertSame('external_setup_required', $r->resolve(['status' => HealthStatus::EXTERNAL_SETUP_REQUIRED, 'last_tested_at' => now()->toIso8601String()], [], true, null)['state']);
        $this->assertSame('failed', $r->resolve(['status' => HealthStatus::INVALID_CREDENTIALS, 'last_tested_at' => now()->toIso8601String(), 'reason' => 'bad key'], [], true, null)['state']);
        $this->assertSame('disabled', $r->resolve(['status' => HealthStatus::DISABLED], [], true, null)['state']);
        $this->assertNotSame('', $r->resolve(['status' => HealthStatus::INVALID_CREDENTIALS, 'reason' => 'bad key'], [], true, null)['next_action']);
    }

    public function test_whatsapp_with_a_working_instance_but_no_message_is_not_operational(): void
    {
        Http::fake(['*' => Http::response(['stateInstance' => 'authorized'], 200)]);
        $owner = $this->admin();
        $this->reauth($owner);
        $this->save('whatsapp_green_api', ['id_instance' => '1101000001', 'api_token' => 'abc123abc123abc123abc123', 'webhook_secret' => str_repeat('a', 40)])->assertCreated();
        $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/test', ['target' => 'pending'])->assertOk();

        $state = $this->getJson('/api/v1/admin/integrations/whatsapp_green_api')->json('data.status_detail.state');
        $this->assertNotSame('operational', $state);
        // not enabled yet (activation is a deliberate step), so it is reported as disabled/pending, never as working
        $this->assertContains($state, ['disabled', 'pending_configuration', 'external_setup_required', 'end_to_end_pending']);
    }

    public function test_payments_guide_shows_the_framework_but_nothing_can_be_activated(): void
    {
        $this->reauth($this->admin());
        $detail = $this->getJson('/api/v1/admin/integrations/payments')->assertOk()->json('data');
        $this->assertSame('disabled', $detail['status_detail']['state']);
        $this->assertNotEmpty($detail['guide']['external']);
        $this->postJson('/api/v1/admin/integrations/payments/enable')->assertStatus(422);
    }

    public function test_a_generated_token_survives_saving_the_credentials_and_the_same_token_authenticates_the_webhook(): void
    {
        Http::fake(['*' => Http::response(['stateInstance' => 'authorized'], 200)]);
        $owner = $this->admin();
        $this->reauth($owner);

        $token = $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/secrets/webhook_secret/generate')->assertCreated()->json('value');
        // the credentials are saved afterwards (as the form does): the generated token must still be in the pending version
        $this->save('whatsapp_green_api', ['id_instance' => '1101000001', 'api_token' => 'abc123abc123abc123abc123'])->assertCreated();
        $this->assertSame($token, $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/secrets/webhook_secret/reveal')->json('value'));

        $version = \App\Models\IntegrationVersion::where('integration_key', 'whatsapp_green_api')->where('status', 'pending')->firstOrFail();
        $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/test', ['target' => 'pending'])->assertOk();
        $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/activate', ['version_id' => $version->id, 'approve_untested' => true])->assertOk();
        $this->postJson('/api/v1/admin/integrations/whatsapp_green_api/enable')->assertOk();

        $this->assertSame($token, config('services.whatsapp.webhook_secret'));
        $payload = ['typeWebhook' => 'incomingMessageReceived', 'idMessage' => 'X1', 'timestamp' => time(), 'senderData' => ['chatId' => '12345@g.us'], 'messageData' => ['typeMessage' => 'textMessage', 'textMessageData' => ['textMessage' => 'hi']]];
        $this->postJson('/api/v1/webhooks/whatsapp', $payload)->assertStatus(401);
        $this->postJson('/api/v1/webhooks/whatsapp', $payload, ['Authorization' => 'Bearer wrong-token'])->assertStatus(401);
        $this->postJson('/api/v1/webhooks/whatsapp', $payload, ['Authorization' => 'Bearer '.$token])->assertSuccessful();

        // authenticated and authorised, but no message stored yet: never reported as operational
        $this->assertNotSame('operational', $this->getJson('/api/v1/admin/integrations/whatsapp_green_api')->json('data.status_detail.state'));
    }
}
