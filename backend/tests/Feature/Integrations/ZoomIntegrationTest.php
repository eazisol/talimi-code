<?php

namespace Tests\Feature\Integrations;

use App\Integrations\DTOs\HealthStatus;
use App\Integrations\Registry\IntegrationRegistry;
use App\Integrations\Security\EndpointGuard;
use App\Integrations\Services\TestContext;
use App\Services\Zoom\ZoomApi;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Slice A: Zoom registry entry, credential handling and mocked connection/functional tests. Never a live Zoom proof. */
class ZoomIntegrationTest extends IntegrationTestCase
{
    private const FIELDS = ['account_id' => 'acct_000000', 'client_id' => 'client_000000', 'client_secret' => 'zoom-client-secret-0000', 'webhook_secret_token' => 'zoom-whsec-0000000000', 'host_emails' => 'host@example.com'];

    private function fake(array $map): void
    {
        Http::swap(new Factory());
        Http::fake($map);
        Cache::flush();
    }

    private function token(string $scope = 'meeting:write:meeting:admin meeting:read:meeting:admin user:read:user:admin'): \Illuminate\Http\Client\ResponseSequence|\GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['access_token' => 'zoom-access-token-secret', 'token_type' => 'bearer', 'expires_in' => 3600, 'scope' => $scope], 200);
    }

    private function pendingTest(array $fields): array
    {
        $this->reauth($this->admin());
        $this->save('zoom', $fields)->assertCreated();

        return $this->postJson('/api/v1/admin/integrations/zoom/test', ['target' => 'pending'])->assertOk()->json('data');
    }

    public function test_zoom_is_the_thirteenth_registered_provider_with_a_guide_and_webhook_tokens(): void
    {
        $registry = app(IntegrationRegistry::class);
        $this->assertCount(13, $registry->all());
        $this->assertTrue($registry->has('zoom'));
        $this->reauth($this->admin());
        $guide = $this->getJson('/api/v1/admin/integrations/zoom')->assertOk()->json('data.guide');
        $this->assertNotEmpty($guide['external']);
        $text = json_encode($guide, JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('/api/v1/webhooks/zoom', $text);
        $this->assertStringContainsString('/api/v1/zoom/oauth/callback', $text);
        $this->assertStringNotContainsString('{webhook_zoom}', $text, 'URL tokens must be resolved from trusted configuration');
    }

    public function test_invalid_credentials_are_reported_without_leaking_the_secret(): void
    {
        $this->fake(['zoom.us/*' => Http::response(['reason' => 'Invalid client_id or client_secret', 'error' => 'invalid_client'], 400)]);
        $r = $this->pendingTest(self::FIELDS);
        $this->assertSame(HealthStatus::INVALID_CREDENTIALS, $r['status']);
        $this->assertStringNotContainsString('zoom-client-secret-0000', json_encode($r));
        $this->assertStringNotContainsString('zoom-client-secret-0000', implode("\n", $this->logged));
    }

    public function test_working_credentials_without_a_webhook_are_external_setup_required_never_operational(): void
    {
        $this->fake([
            'zoom.us/oauth/token*' => $this->token(),
            'api.zoom.us/v2/users/host*' => Http::response(['id' => 'u1', 'email' => 'host@example.com', 'type' => 2], 200),
        ]);
        $r = $this->pendingTest(self::FIELDS);
        $this->assertSame(HealthStatus::EXTERNAL_SETUP_REQUIRED, $r['status']);
        $names = array_column($r['checks'], 'status', 'name');
        $this->assertSame('ok', $names['authentication']);
        $this->assertSame('ok', $names['permissions']);
        $this->assertSame('warning', $names['end_to_end']);
        $this->assertStringNotContainsString('zoom-access-token-secret', json_encode($r));
    }

    public function test_an_app_without_meeting_scopes_is_permission_denied(): void
    {
        $this->fake(['zoom.us/oauth/token*' => $this->token('user:read:user:admin')]);
        $this->assertSame(HealthStatus::PERMISSION_DENIED, $this->pendingTest(self::FIELDS)['status']);
    }

    public function test_the_secret_fields_are_write_only_and_the_host_list_is_validated(): void
    {
        $this->reauth($this->admin());
        $this->save('zoom', array_merge(self::FIELDS, ['host_emails' => 'not-an-email']))->assertStatus(422)->assertJsonValidationErrors('host_emails');
        $this->save('zoom', self::FIELDS)->assertCreated();
        $body = $this->getJson('/api/v1/admin/integrations/zoom')->assertOk()->getContent();
        $this->assertStringNotContainsString('zoom-client-secret-0000', $body);
        $this->assertStringNotContainsString('zoom-whsec-0000000000', $body);
    }

    private function context(): TestContext
    {
        return new TestContext(self::FIELDS, [self::FIELDS['client_secret'], self::FIELDS['webhook_secret_token']], app(EndpointGuard::class));
    }

    public function test_meeting_functional_test_creates_then_deletes_only_its_own_meeting_and_never_returns_the_host_link(): void
    {
        $this->fake([
            'zoom.us/oauth/token*' => $this->token(),
            'api.zoom.us/v2/users/*/meetings' => Http::response(['id' => 987654321, 'uuid' => 'u==', 'host_id' => 'h1', 'join_url' => 'https://zoom.us/j/987654321', 'start_url' => 'https://zoom.us/s/987654321?zak=SECRET-HOST-KEY'], 201),
            'api.zoom.us/v2/meetings/987654321*' => Http::response('', 204),
        ]);
        $provider = app(IntegrationRegistry::class)->get('zoom');
        $result = $provider->runFunctional('meeting_create', $this->context(), [], $this->admin());
        $this->assertSame(HealthStatus::CONNECTED, $result->status);
        $json = json_encode($result);
        $this->assertStringNotContainsString('SECRET-HOST-KEY', $json);
        $this->assertStringNotContainsString('zoom-access-token-secret', $json);
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_contains($r->url(), '/meetings/987654321'));
    }

    public function test_meeting_functional_test_cleans_up_and_reports_when_zoom_refuses(): void
    {
        $this->fake([
            'zoom.us/oauth/token*' => $this->token(),
            'api.zoom.us/v2/users/*/meetings' => Http::response(['code' => 1001, 'message' => 'User does not exist'], 404),
        ]);
        $result = app(IntegrationRegistry::class)->get('zoom')->runFunctional('meeting_create', $this->context(), [], $this->admin());
        $this->assertNotSame(HealthStatus::CONNECTED, $result->status);
        Http::assertNotSent(fn ($r) => $r->method() === 'DELETE');
    }

    public function test_an_expired_token_is_refreshed_once_and_the_call_retried(): void
    {
        Http::swap(new Factory());
        Cache::flush();
        Http::fake([
            'zoom.us/oauth/token*' => Http::sequence()->push(['access_token' => 'old', 'expires_in' => 3600, 'scope' => ''], 200)->push(['access_token' => 'new', 'expires_in' => 3600, 'scope' => ''], 200),
            'api.zoom.us/v2/users/me' => Http::sequence()->push(['code' => 124, 'message' => 'Invalid access token'], 401)->push(['id' => 'x'], 200),
        ]);
        $api = new ZoomApi('acct_000000', 'client_000000', 'secret-0000000', guard: app(EndpointGuard::class));
        $this->assertTrue($api->request('GET', 'users/me')->successful());
    }

    public function test_webhook_signature_and_validation_helpers_match_zoom_documented_algorithm(): void
    {
        $this->assertSame('v0='.hash_hmac('sha256', 'v0:1700000000:{"a":1}', 'tok'), ZoomApi::webhookSignature('tok', '1700000000', '{"a":1}'));
        $this->assertSame(hash_hmac('sha256', 'plain', 'tok'), ZoomApi::validationToken('tok', 'plain'));
    }
}
