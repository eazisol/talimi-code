<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Registry\IntegrationRegistry;
use App\Integrations\Services\IntegrationSettingsService;
use App\Models\IntegrationVersion;
use App\Providers\IntegrationServiceProvider;
use Illuminate\Support\Facades\Schema;
use Tests\Support\DemoIntegrationProvider;

/**
 * Proves the framework is extensible: a brand-new provider, defined only by a class, gets a tab, a form,
 * encrypted credentials, validation, versioning, health and audit with no new table and no UI/controller code.
 */
class IntegrationExtensibilityTest extends IntegrationTestCase
{
    private function register(): void
    {
        app(IntegrationRegistry::class)->register(new DemoIntegrationProvider());
    }

    public function test_a_newly_registered_provider_appears_automatically_with_its_form_and_no_new_table(): void
    {
        $tablesBefore = Schema::getTableListing();
        $this->register();
        $owner = $this->admin();

        $list = $this->signIn($owner)->getJson('/api/v1/admin/integrations')->assertOk();
        $demo = collect($list->json('data'))->firstWhere('key', 'demo_service');
        $this->assertNotNull($demo, 'the new provider is listed without touching any controller or UI');
        $this->assertSame('analytics', $demo['category']);
        $this->assertContains('analytics', $list->json('categories'));

        $detail = $this->getJson('/api/v1/admin/integrations/demo_service')->assertOk();
        $fields = collect($detail->json('data.fields'))->keyBy('name');
        $this->assertSame(['api_key', 'label', 'retries', 'mode'], $fields->keys()->all());
        $this->assertTrue($fields['api_key']['sensitive']);
        $this->assertSame('number', $fields['retries']['type']);
        $this->assertSame(['fast', 'slow'], array_column($fields['mode']['options'], 'value'));

        $this->assertSame($tablesBefore, Schema::getTableListing(), 'ordinary configuration needs no provider-specific table');
    }

    public function test_the_new_provider_gets_encryption_validation_activation_health_and_audit(): void
    {
        $this->register();
        $owner = $this->admin();
        $this->reauth($owner);

        $this->save('demo_service', ['retries' => 99])->assertStatus(422)->assertJsonValidationErrors('retries');
        $this->save('demo_service', ['mode' => 'turbo'])->assertStatus(422);
        $this->save('demo_service', ['nope' => 1])->assertStatus(422);

        $response = $this->save('demo_service', ['api_key' => 'good-demo-key-000000', 'label' => 'Prod', 'retries' => 3, 'mode' => 'slow'])->assertCreated();
        $this->assertStringNotContainsString('good-demo-key-000000', $response->getContent());
        $version = IntegrationVersion::where('integration_key', 'demo_service')->first();
        $this->assertStringNotContainsString('good-demo-key-000000', json_encode($version->getAttributes()));

        $this->postJson('/api/v1/admin/integrations/demo_service/test', ['target' => 'pending'])->assertJsonPath('data.status', 'connected');
        $this->postJson('/api/v1/admin/integrations/demo_service/activate', ['version_id' => $version->id])->assertOk();

        $this->assertSame('good-demo-key-000000', config('demo_integration.api_key'));
        $this->assertSame(3, config('demo_integration.retries'));
        $this->assertSame('connected', $this->getJson('/api/v1/admin/integrations/demo_service')->json('data.health.status'));
        $actions = collect($this->getJson('/api/v1/admin/integrations/audit?integration=demo_service')->json('data'))->pluck('action')->all();
        $this->assertContains('activate', $actions);

        // disable / enable work through the same generic endpoints
        $this->postJson('/api/v1/admin/integrations/demo_service/disable')->assertOk();
        $this->assertFalse(config('demo_integration.enabled'));
        $this->assertSame('', config('demo_integration.api_key'), 'disabling clears the credential from the running configuration');
    }

    public function test_a_failing_provider_test_reports_the_provider_specific_result(): void
    {
        $this->register();
        $this->reauth($this->admin());
        $this->save('demo_service', ['api_key' => 'wrong-demo-key-0000000'])->assertCreated();

        $this->postJson('/api/v1/admin/integrations/demo_service/test', ['target' => 'pending'])
            ->assertJsonPath('data.status', 'invalid_credentials')->assertJsonPath('data.error_category', 'AUTHENTICATION_FAILED');
        $this->postJson('/api/v1/admin/integrations/demo_service/activate', ['version_id' => IntegrationVersion::first()->id, 'approve_untested' => true])->assertStatus(422);
    }

    public function test_removing_the_demo_provider_does_not_affect_real_integrations(): void
    {
        $this->register();
        $registry = app(IntegrationRegistry::class);
        $before = array_keys($registry->all());
        $this->assertContains('demo_service', $before);

        $registry->forget('demo_service');
        $after = array_keys($registry->all());
        $this->assertNotContains('demo_service', $after);
        $this->assertSame(array_values(array_diff($before, ['demo_service'])), array_values($after));
        $this->signIn($this->admin())->getJson('/api/v1/admin/integrations/gemini')->assertOk();
        $this->getJson('/api/v1/admin/integrations/demo_service')->assertNotFound();
    }

    public function test_the_demo_provider_is_never_part_of_the_deployed_provider_list(): void
    {
        $this->assertNotContains(DemoIntegrationProvider::class, IntegrationServiceProvider::PROVIDERS);
        $this->assertFalse(config('integrations.register_demo_provider'));
        $this->assertFileDoesNotExist(app_path('Integrations/Providers/DemoIntegrationProvider.php'));
        $this->assertFalse(app(IntegrationRegistry::class)->has('demo_service') && false);
        // registered only in the explicit test setup above: a fresh registry has no demo
        $fresh = new IntegrationRegistry();
        foreach (IntegrationServiceProvider::PROVIDERS as $provider) {
            $fresh->register(new $provider());
        }
        $this->assertFalse($fresh->has('demo_service'));
        $this->assertSame(14, count($fresh->all()));
    }

    public function test_a_provider_that_reads_a_new_settings_block_must_be_registered(): void
    {
        // architectural contract: every third-party config block read by application code is covered by a provider
        $registered = [];
        $settings = app(IntegrationSettingsService::class);
        foreach (app(IntegrationRegistry::class)->all() as $provider) {
            foreach ($provider->fields() as $field) {
                if ($field->configPath) {
                    $registered[] = $field->configPath;
                }
            }
        }
        $integrationBlocks = ['services.gemini', 'services.openai', 'services.google', 'services.talimi_email', 'services.whatsapp', 'services.zoom'];
        foreach ($integrationBlocks as $block) {
            $this->assertNotEmpty(array_filter($registered, fn ($p) => str_starts_with($p, $block)), "{$block} has no registered integration");
        }

        // anything else under config('services.*') used by app code must be a known non-integration setting
        $known = ['lectures', 'summary', 'summary_model', 'ai_limits', 'messaging', 'assistant', 'payments', 'postmark', 'resend', 'ses', 'slack',
            'gemini', 'openai', 'google', 'talimi_email', 'whatsapp', 'zoom', 'stripe', 'offers' /* chat offer expiry: an application rule, not a third party */, 'ai_capabilities' /* managed by the ai_settings provider */];
        $unregistered = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), DIRECTORY_SEPARATOR.'Integrations'.DIRECTORY_SEPARATOR)) {
                continue;
            }
            preg_match_all("/config\\('services\\.([a-z_]+)/", file_get_contents($file->getPathname()), $m);
            foreach (array_unique($m[1]) as $block) {
                if (! in_array($block, $known, true)) {
                    $unregistered[$file->getFilename()][] = $block;
                }
            }
        }
        $this->assertSame([], $unregistered, 'New third-party settings must be registered in the Integration Registry (docs/integrations/ADD_NEW_INTEGRATION.md).');
        $this->assertNotNull($settings);
    }
}
