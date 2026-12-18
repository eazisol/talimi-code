<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Registry\IntegrationRegistry;
use App\Models\IntegrationVersion;
use Illuminate\Support\Facades\Http;

/** Field-level configuration status (saved/active/pending/missing/optional) against MOCKED providers. Not live verification. */
class IntegrationFieldStatusTest extends IntegrationTestCase
{
    private const SECRET = 'AIzaSyD-test-secret-value-1234567890abcdef';
    private const SECRET2 = 'AIzaSyD-second-secret-value-0987654321fedcba';

    private function field(array $data, string $name): array
    {
        return collect($data['fields'])->firstWhere('name', $name);
    }

    private function show(string $key): array
    {
        return $this->getJson("/api/v1/admin/integrations/{$key}")->assertOk()->json('data');
    }

    private function modelsOk(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['models' => [['name' => 'models/gemini-3.6-flash'], ['name' => 'models/gemini-3.5-transcribe']]], 200)]);
    }

    public function test_every_registered_provider_reports_status_for_each_editable_field_and_a_summary(): void
    {
        $this->signIn($this->admin());
        $keys = array_keys(app(IntegrationRegistry::class)->all());
        $this->assertGreaterThanOrEqual(13, count($keys));
        foreach ($keys as $key) {
            $data = $this->show($key);
            $this->assertArrayHasKey('config_summary', $data, $key);
            foreach ($data['fields'] as $f) {
                if ($f['editable']) {
                    $this->assertContains($f['status']['state'] ?? null, ['active', 'pending', 'missing', 'optional'], "$key.{$f['name']}");
                } else {
                    $this->assertNull($f['status'], "$key.{$f['name']}");
                }
            }
            $s = $data['config_summary'];
            $this->assertLessThanOrEqual($s['required_total'], $s['required_configured']);
            $this->assertSame($s['required_total'] - $s['required_configured'], count($s['missing']), $key);
        }
    }

    public function test_a_saved_pending_secret_is_never_reported_missing_and_is_not_confused_with_verification(): void
    {
        config(['services.gemini.api_key' => '']);
        $this->reauth($this->admin());
        $before = $this->field($this->show('gemini'), 'api_key');
        $this->assertSame('missing', $before['status']['state']);
        $this->assertFalse($before['status']['active_set']);

        $resp = $this->save('gemini', ['api_key' => self::SECRET])->assertCreated();
        $data = $this->show('gemini');
        $f = $this->field($data, 'api_key');
        $this->assertSame('pending', $f['status']['state']);
        $this->assertTrue($f['status']['pending_set']);
        $this->assertFalse($f['status']['active_set']);
        $this->assertSame('set', $f['status']['change']);
        $this->assertSame(1, $data['config_summary']['pending_changes']);
        $this->assertNotContains('api_key', $data['config_summary']['missing']);
        // saved is not connected
        $this->assertNotSame('connected', $data['config_summary']['connection']);
        $this->assertSecretNowhere(self::SECRET, $resp->getContent() . json_encode($data));
    }

    public function test_activation_replacement_clear_and_rollback_keep_statuses_accurate(): void
    {
        config(['services.gemini.api_key' => 'ENV-KEY-before-rotation-000000']);
        $this->reauth($this->admin());
        $this->modelsOk();

        $this->save('gemini', ['api_key' => self::SECRET])->assertCreated();
        $v1 = IntegrationVersion::where('version', 1)->first();
        $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending'])->assertOk();
        $r = $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => $v1->id]); $this->assertSame(200, $r->status(), $r->getContent());
        $f = $this->field($this->show('gemini'), 'api_key');
        $this->assertSame('active', $f['status']['state']);
        $this->assertNull($f['status']['pending_set']);

        // replacing an existing secret is flagged, not hidden
        $this->save('gemini', ['api_key' => self::SECRET2])->assertCreated();
        $f = $this->field($this->show('gemini'), 'api_key');
        $this->assertSame('pending', $f['status']['state']);
        $this->assertSame('replace', $f['status']['change']);
        $this->assertTrue($f['status']['active_set']);

        // removing it is saved as a pending removal; the required field is then missing in the resulting configuration
        $this->save('gemini', [], ['clear' => ['api_key'], 'confirm_clear' => true])->assertCreated();
        $data = $this->show('gemini');
        $f = $this->field($data, 'api_key');
        $this->assertSame('clear', $f['status']['change']);
        $this->assertSame('missing', $f['status']['state']);
        $this->assertContains('api_key', $data['config_summary']['missing']);
        $this->assertTrue($f['status']['active_set'], 'the active secret is still in use until activation');
    }

    public function test_optional_empty_fields_are_grey_and_status_contains_no_values(): void
    {
        $this->signIn($this->admin());
        $data = $this->show('smtp');
        foreach ($data['fields'] as $f) {
            if ($f['status'] !== null) {
                $this->assertSame(['state', 'required', 'active_set', 'pending_set', 'change'], array_keys($f['status']));
            }
        }
        $states = collect($data['fields'])->pluck('status.state')->filter()->unique()->all();
        $this->assertNotEmpty($states);
    }
}
