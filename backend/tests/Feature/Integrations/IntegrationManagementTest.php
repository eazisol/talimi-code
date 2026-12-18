<?php

namespace Tests\Feature\Integrations;

use App\Integrations\DTOs\HealthStatus;
use App\Integrations\Exceptions\IntegrationException;
use App\Integrations\Registry\IntegrationRegistry;
use App\Integrations\Security\EndpointGuard;
use App\Integrations\Security\Redactor;
use App\Integrations\Security\SecretCipher;
use App\Integrations\Security\SecretMasker;
use App\Integrations\Services\IntegrationErrors;
use App\Integrations\Services\IntegrationSettingsService;
use App\Models\IntegrationAuditLog;
use App\Models\IntegrationVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Integration Management against MOCKED providers (Http::fake). Nothing here is a live provider check.
 */
class IntegrationManagementTest extends IntegrationTestCase
{
    private const SECRET = 'AIzaSyD-test-secret-value-1234567890abcdef';
    private const SECRET2 = 'AIzaSyD-second-secret-value-0987654321fedcba';

    private function modelsOk(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory()); // a later fake must win over an earlier one
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['models' => [
            ['name' => 'models/gemini-3.6-flash'], ['name' => 'models/gemini-3.5-transcribe'],
        ]], 200)]);
    }

    // ------------------------------------------------------------------ access

    public function test_guests_students_mentors_and_ordinary_admins_cannot_use_the_module(): void
    {
        $this->getJson('/api/v1/admin/integrations')->assertUnauthorized();

        $this->signIn($this->student())->getJson('/api/v1/admin/integrations')->assertForbidden();
        $mentor = $this->student();
        $mentor->forceFill(['role' => 'mentor'])->save();
        $this->signIn($mentor)->getJson('/api/v1/admin/integrations/gemini')->assertForbidden();

        $ordinary = $this->admin('ordinary@example.com');
        $this->signIn($ordinary)->getJson('/api/v1/admin/integrations')->assertForbidden();
        $this->putJson('/api/v1/admin/integrations/gemini/pending', ['fields' => ['summary_model' => 'x']])->assertForbidden();
        $this->postJson('/api/v1/admin/integrations/reauth', ['password' => 'password'])->assertForbidden();
    }

    public function test_the_owner_sees_every_registered_integration_without_secrets(): void
    {
        config(['services.gemini.api_key' => self::SECRET]);
        $response = $this->signIn($this->admin())->getJson('/api/v1/admin/integrations')->assertOk();

        $keys = collect($response->json('data'))->pluck('key')->all();
        foreach (['ai_settings', 'gemini', 'openai', 'google_oauth', 'google_calendar', 'google_drive', 'smtp', 'webxceed', 'reverb', 'whatsapp_green_api', 'aws_storage', 'payments', 'stripe'] as $key) {
            $this->assertContains($key, $keys);
        }
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $this->assertContains('integrations.configure', $response->json('permissions'));

        $detail = $this->getJson('/api/v1/admin/integrations/gemini')->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $detail->getContent());
        $field = collect($detail->json('data.fields'))->firstWhere('name', 'api_key');
        $this->assertTrue($field['sensitive']);
        $this->assertSame('AIza••••••••••cdef', $field['masked']);
        $this->assertNull($field['value']);
    }

    public function test_only_an_explicit_server_side_grant_gives_an_admin_access(): void
    {
        $ordinary = $this->admin('delegate@example.com');
        $this->artisan('integrations:grant-permission', ['email' => 'delegate@example.com', 'permissions' => ['integrations.view']])->assertSuccessful();

        $this->signIn($ordinary->fresh())->getJson('/api/v1/admin/integrations')->assertOk();
        $this->putJson('/api/v1/admin/integrations/gemini/pending', ['fields' => ['summary_model' => 'x']])->assertForbidden();
        $this->getJson('/api/v1/admin/integrations/audit')->assertForbidden();
    }

    public function test_changing_anything_needs_a_recent_password_confirmation(): void
    {
        $owner = $this->admin();
        $this->signIn($owner)->putJson('/api/v1/admin/integrations/gemini/pending', ['fields' => ['summary_model' => 'gemini-3.6-flash']])
            ->assertStatus(428)->assertJsonPath('code', 'REAUTH_REQUIRED');

        $this->postJson('/api/v1/admin/integrations/reauth', ['password' => 'wrong'])->assertStatus(422);
        $this->postJson('/api/v1/admin/integrations/reauth', ['password' => 'password'])->assertOk();
        $this->save('gemini', ['summary_model' => 'gemini-3.6-flash'])->assertCreated();
        $this->postJson('/api/v1/admin/integrations/gemini/enable')->assertStatus(422); // not switchable, but past the re-auth gate
    }

    // ------------------------------------------------------------------ encryption and masking

    public function test_secrets_are_encrypted_at_rest_and_never_returned(): void
    {
        $owner = $this->admin();
        $response = $this->reauth($owner)->save('gemini', ['api_key' => self::SECRET, 'summary_model' => 'gemini-3.6-flash'])->assertCreated();

        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $row = DB::table('integration_versions')->where('integration_key', 'gemini')->first();
        $this->assertStringNotContainsString(self::SECRET, json_encode($row));
        $this->assertNotNull($row->secrets_encrypted);
        $this->assertStringStartsWith('v1:', json_decode($row->secrets_encrypted, true)['api_key']);

        $version = IntegrationVersion::first();
        $this->assertArrayNotHasKey('secrets_encrypted', $version->toArray());
        $this->assertStringNotContainsString(self::SECRET, $version->toJson());
        $this->assertSecretNowhere(self::SECRET, $response->getContent());
    }

    public function test_cipher_is_authenticated_context_bound_and_fails_secure(): void
    {
        $cipher = app(SecretCipher::class);
        $envelope = $cipher->encrypt('hunter2-hunter2-hunter2', 'testing:gemini:api_key:1');
        $this->assertSame('hunter2-hunter2-hunter2', $cipher->decrypt($envelope, 'testing:gemini:api_key:1'));

        try {
            $cipher->decrypt($envelope, 'testing:gemini:api_key:2');
            $this->fail('A ciphertext moved to another version must not decrypt.');
        } catch (IntegrationException $e) {
            $this->assertSame('decrypt_failed', $e->reason);
        }

        $tampered = substr($envelope, 0, -6).'AAAAAA';
        $this->expectException(IntegrationException::class);
        $cipher->decrypt($tampered, 'testing:gemini:api_key:1');
    }

    public function test_without_an_encryption_key_credentials_cannot_be_stored(): void
    {
        config(['integrations.encryption.keys' => '', 'integrations.encryption.current' => '']);
        app(SecretCipher::class)->flush();

        $this->reauth($this->admin())->save('gemini', ['api_key' => self::SECRET])->assertStatus(503)->assertJsonPath('code', 'ENCRYPTION_UNAVAILABLE');
        $this->assertSame(0, IntegrationVersion::count());
        $this->getJson('/api/v1/admin/integrations')->assertJsonPath('encryption_available', false);
    }

    public function test_masking_shows_a_few_characters_only_and_hides_short_secrets_completely(): void
    {
        $this->assertSame('', SecretMasker::mask(''));
        $this->assertSame('••••••••••', SecretMasker::mask('short-pw'));
        $this->assertSame('AIza••••••••••cdef', SecretMasker::mask(self::SECRET));
        $this->assertSame('sk-••••••••••yz1', SecretMasker::mask('sk-abcdefghijkl-xyz1'));
        $this->assertTrue(SecretMasker::looksMasked('AIza••••••••••cdef'));
        $this->assertFalse(SecretMasker::looksMasked(self::SECRET));
    }

    public function test_unchanged_blank_or_masked_values_keep_the_existing_credential(): void
    {
        $owner = $this->admin();
        $this->reauth($owner);
        $this->save('gemini', ['api_key' => self::SECRET])->assertCreated();
        $this->modelsOk();
        $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending']);
        $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => IntegrationVersion::first()->id])->assertOk();

        foreach ([null, '', 'AIza••••••••••cdef'] as $submitted) {
            $this->save('gemini', ['api_key' => $submitted, 'generate_timeout' => 120])->assertCreated();
            $newest = IntegrationVersion::orderByDesc('version')->first();
            $envelopes = json_decode($newest->secrets_encrypted, true);
            $this->assertSame(self::SECRET, app(SecretCipher::class)->decrypt($envelopes['api_key'], 'testing:gemini:api_key:'.$newest->version));
        }
    }

    public function test_clearing_a_credential_needs_confirmation_and_never_falls_back_to_the_environment(): void
    {
        config(['services.gemini.api_key' => 'ENV-SECRET-VALUE-0000000000']);
        $this->reauth($this->admin());
        $this->save('gemini', ['summary_model' => 'gemini-3.6-flash'], ['clear' => ['api_key']])->assertStatus(422);
        $this->save('gemini', [], ['clear' => ['summary_model'], 'confirm_clear' => true])->assertStatus(422); // not a credential

        $this->save('gemini', [], ['clear' => ['api_key'], 'confirm_clear' => true])->assertCreated();
        $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => IntegrationVersion::first()->id, 'approve_untested' => true])->assertOk();

        app(IntegrationSettingsService::class)->refresh(true);
        $this->assertSame('', config('services.gemini.api_key'), 'a credential removed on purpose must not come back from .env');
    }

    // ------------------------------------------------------------------ schema validation

    public function test_unknown_readonly_and_invalid_fields_are_rejected(): void
    {
        $this->reauth($this->admin());
        $this->save('gemini', ['evil_field' => 'x'])->assertStatus(422)->assertJsonValidationErrors('fields');
        $this->save('gemini', ['base_url' => 'https://evil.example'])->assertStatus(422);
        $this->save('gemini', ['generate_timeout' => 99999])->assertStatus(422)->assertJsonValidationErrors('generate_timeout');
        $this->save('gemini', ['summary_model' => 'bad model; rm -rf'])->assertStatus(422);
        $this->save('ai_settings', ['active_provider' => 'skynet'])->assertStatus(422);
        $this->save('smtp', ['host' => 'smtp.unapproved.example', 'mailer' => 'smtp'])->assertStatus(422)->assertJsonValidationErrors('host');
        $this->assertSame(0, IntegrationVersion::count());
    }

    public function test_the_registry_refuses_unsafe_definitions(): void
    {
        $registry = new IntegrationRegistry();
        $bad = new class extends \App\Integrations\Providers\AbstractProvider {
            public function key(): string { return 'bad_provider'; }
            public function meta(): array { return ['name' => 'Bad', 'category' => 'other']; }
            public function fields(): array { return [new \App\Integrations\DTOs\Field('db_pass', 'DB', 'secret', envVar: 'DB_PASSWORD')]; }
            public function test(\App\Integrations\Services\TestContext $c): \App\Integrations\DTOs\TestResult { return \App\Integrations\DTOs\TestResult::make('connected'); }
        };
        try {
            $registry->register($bad);
            $this->fail('A provider mapping a protected infrastructure variable must be refused.');
        } catch (IntegrationException $e) {
            $this->assertSame('protected_setting', $e->reason);
        }

        $registry->register(new \App\Integrations\Providers\PaymentsProvider());
        $this->expectException(IntegrationException::class);
        $registry->register(new \App\Integrations\Providers\PaymentsProvider());
    }

    // ------------------------------------------------------------------ rotation, activation, rollback

    public function test_rotation_tests_the_candidate_while_the_current_one_keeps_working_then_activates_atomically(): void
    {
        config(['services.gemini.api_key' => 'ENV-KEY-before-rotation-000000']);
        $owner = $this->admin();
        $this->reauth($owner);

        // v1: first database-managed key
        $this->modelsOk();
        $this->save('gemini', ['api_key' => self::SECRET])->assertCreated();
        $v1 = IntegrationVersion::where('version', 1)->first();
        $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending'])->assertOk()->assertJsonPath('data.status', 'connected');
        $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => $v1->id])->assertOk();
        $this->assertSame(self::SECRET, config('services.gemini.api_key'));

        // v2: a candidate. The live configuration is untouched until it is activated.
        $this->save('gemini', ['api_key' => self::SECRET2])->assertCreated();
        $v2 = IntegrationVersion::where('version', 2)->first();
        $this->assertSame(self::SECRET, config('services.gemini.api_key'));
        $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending'])->assertJsonPath('data.version', 2);
        $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => $v2->id])->assertOk();

        $this->assertSame(self::SECRET2, config('services.gemini.api_key'));
        $this->assertSame('superseded', $v1->fresh()->status);
        $this->assertSame('active', $v2->fresh()->status);

        // controlled rollback to v1
        $this->postJson('/api/v1/admin/integrations/gemini/rollback', ['version_id' => $v1->id])->assertOk();
        $this->assertSame(self::SECRET, config('services.gemini.api_key'));
        $this->assertSame('active', $v1->fresh()->status);

        $this->assertSecretNowhere(self::SECRET);
        $this->assertSecretNowhere(self::SECRET2);
        $this->assertSecretNowhere('ENV-KEY-before-rotation-000000');
    }

    public function test_a_failed_or_missing_test_blocks_activation_and_an_edit_needs_its_own_test(): void
    {
        $this->reauth($this->admin());
        $this->save('gemini', ['api_key' => self::SECRET])->assertCreated();
        $v1 = IntegrationVersion::first();

        // never tested: refused, unless explicitly approved
        $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => $v1->id])->assertStatus(422)->assertJsonPath('code', 'NOT_VERIFIED');

        // a bad credential is a failed test: no override exists
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'API key not valid']], 400)]);
        $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending'])->assertOk();
        $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => $v1->id, 'approve_untested' => true])->assertStatus(422);

        // a successful test belongs to ITS version only
        $this->modelsOk();
        $this->save('gemini', ['api_key' => self::SECRET])->assertCreated(); // v2 replaces the pending one
        $v2 = IntegrationVersion::where('version', 2)->first();
        $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending'])->assertJsonPath('data.status', 'connected');
        $this->save('gemini', ['generate_timeout' => 200])->assertCreated(); // v3, untested
        $v3 = IntegrationVersion::where('version', 3)->first();
        $this->assertNull($v3->test_status);
        $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => $v3->id])->assertStatus(422);
        $this->assertSame('connected', $v2->fresh()->test_status);
    }

    public function test_concurrent_edits_are_detected_with_the_lock_version(): void
    {
        $this->reauth($this->admin());
        $this->save('gemini', ['generate_timeout' => 100])->assertCreated();
        $lock = $this->getJson('/api/v1/admin/integrations/gemini')->json('data.config.lock_version');

        $this->save('gemini', ['generate_timeout' => 110], ['lock_version' => $lock])->assertCreated();
        $this->save('gemini', ['generate_timeout' => 120], ['lock_version' => $lock])->assertStatus(409)->assertJsonPath('code', 'CONFLICT');
    }

    public function test_the_first_save_of_an_unmanaged_integration_accepts_lock_version_zero(): void
    {
        $this->reauth($this->admin());
        $this->assertSame(0, $this->getJson('/api/v1/admin/integrations/gemini')->json('data.config.lock_version'));
        $this->save('gemini', ['generate_timeout' => 100], ['lock_version' => 0])->assertCreated();
        // once a record exists, 0 is a stale value
        $this->save('gemini', ['generate_timeout' => 110], ['lock_version' => 0])->assertStatus(409);
    }

    public function test_revoked_versions_lose_their_credentials_and_cannot_be_restored(): void
    {
        $this->reauth($this->admin());
        $this->modelsOk();
        foreach ([self::SECRET, self::SECRET2] as $secret) {
            $this->save('gemini', ['api_key' => $secret])->assertCreated();
            $pending = IntegrationVersion::orderByDesc('version')->first();
            $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending']);
            $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => $pending->id])->assertOk();
        }
        $v1 = IntegrationVersion::where('version', 1)->first();
        $this->postJson('/api/v1/admin/integrations/gemini/revoke', ['version_id' => IntegrationVersion::where('version', 2)->first()->id])->assertStatus(422); // active
        $this->postJson('/api/v1/admin/integrations/gemini/revoke', ['version_id' => $v1->id])->assertOk();

        $this->assertNull($v1->fresh()->secrets_encrypted);
        $this->assertSame('revoked', $v1->fresh()->status);
        $this->postJson('/api/v1/admin/integrations/gemini/rollback', ['version_id' => $v1->id])->assertStatus(422);
    }

    // ------------------------------------------------------------------ resolution policy

    public function test_without_a_database_record_the_environment_is_used_unchanged(): void
    {
        config(['services.gemini.api_key' => 'ENV-ONLY-KEY-00000000000000']);
        app(IntegrationSettingsService::class)->flush();
        app(IntegrationSettingsService::class)->refresh(true);

        $this->assertSame('ENV-ONLY-KEY-00000000000000', config('services.gemini.api_key'));
        $effective = app(IntegrationSettingsService::class)->effective('gemini');
        $this->assertSame('environment', $effective['source']);
        $this->assertTrue($effective['enabled']);
    }

    public function test_before_the_migrations_run_the_environment_applies_and_nothing_crashes(): void
    {
        config(['services.gemini.api_key' => 'ENV-ONLY-KEY-00000000000000']);
        \Illuminate\Support\Facades\Schema::dropIfExists('integration_audit_logs');
        \Illuminate\Support\Facades\Schema::dropIfExists('integration_errors');
        \Illuminate\Support\Facades\Schema::dropIfExists('integration_test_results');
        \Illuminate\Support\Facades\Schema::dropIfExists('integration_health');
        \Illuminate\Support\Facades\Schema::dropIfExists('integration_versions');
        \Illuminate\Support\Facades\Schema::dropIfExists('integration_configs');

        $fresh = new IntegrationSettingsService(app(IntegrationRegistry::class), app(SecretCipher::class));
        $fresh->refresh(true);

        $this->assertSame('ENV-ONLY-KEY-00000000000000', config('services.gemini.api_key'));
    }

    public function test_disabling_is_final_and_does_not_fall_back_to_the_environment(): void
    {
        config(['services.google.drive.import_enabled' => true]);
        $this->reauth($this->admin());

        $this->postJson('/api/v1/admin/integrations/google_drive/disable')->assertOk();
        $this->assertFalse(config('services.google.drive.import_enabled'));

        // a refresh in another process (simulated) still sees it disabled, whatever the environment says
        config(['services.google.drive.import_enabled' => true]);
        $fresh = new IntegrationSettingsService(app(IntegrationRegistry::class), app(SecretCipher::class));
        $fresh->refresh(true);
        $this->assertFalse(config('services.google.drive.import_enabled'));

        $this->postJson('/api/v1/admin/integrations/google_drive/enable')->assertOk();
        $this->assertTrue(config('services.google.drive.import_enabled'));
    }

    public function test_an_undecryptable_credential_fails_secure(): void
    {
        $this->reauth($this->admin());
        $this->modelsOk();
        $this->save('gemini', ['api_key' => self::SECRET])->assertCreated();
        $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending']);
        $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => IntegrationVersion::first()->id])->assertOk();

        // the key is lost / replaced: nothing can be decrypted
        config(['integrations.encryption.keys' => 'v9:'.SecretCipher::generateKey(), 'integrations.encryption.current' => 'v9']);
        app(SecretCipher::class)->flush();
        $service = new IntegrationSettingsService(app(IntegrationRegistry::class), app(SecretCipher::class));
        $service->refresh(true);

        $this->assertSame('', config('services.gemini.api_key'));
        $this->assertSame('decrypt_failed', $service->effective('gemini')['state']);
        $this->assertFalse($service->isConfigured('gemini'));
    }

    public function test_activation_bumps_the_revision_so_a_running_worker_picks_the_change_up(): void
    {
        $settings = app(IntegrationSettingsService::class);
        $before = $settings->revision();
        $this->reauth($this->admin());
        $this->modelsOk();
        $this->save('gemini', ['api_key' => self::SECRET])->assertCreated();
        $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending']);
        $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => IntegrationVersion::first()->id])->assertOk();
        $this->assertGreaterThan($before, $settings->revision());

        // a "worker" that applied the old state refreshes on its next loop / job
        $worker = new IntegrationSettingsService(app(IntegrationRegistry::class), app(SecretCipher::class));
        config(['services.gemini.api_key' => 'stale-value-in-the-long-running-process']);
        $worker->refresh();
        $this->assertSame(self::SECRET, config('services.gemini.api_key'));
    }

    public function test_the_queue_hooks_refresh_the_configuration_before_every_job(): void
    {
        $this->reauth($this->admin());
        $this->modelsOk();
        $this->save('gemini', ['api_key' => self::SECRET])->assertCreated();
        $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending']);
        $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => IntegrationVersion::first()->id])->assertOk();

        config(['services.gemini.api_key' => 'stale']);
        app(IntegrationSettingsService::class)->bumpRevision(); // a rotation happened elsewhere
        event(new \Illuminate\Queue\Events\Looping('database', 'default'));

        $this->assertSame(self::SECRET, config('services.gemini.api_key'));
    }

    public function test_google_login_calendar_and_drive_share_one_oauth_client(): void
    {
        $registry = app(IntegrationRegistry::class);
        foreach (['google_calendar', 'google_drive'] as $key) {
            $names = array_map(fn ($f) => $f->name, $registry->get($key)->fields());
            $this->assertNotContains('client_id', $names);
            $this->assertNotContains('client_secret', $names);
            $this->assertSame(['google_oauth'], $registry->get($key)->dependencies());
        }

        $this->reauth($this->admin());
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_grant'], 400)]);
        $this->save('google_oauth', ['client_id' => '123456789-abc.apps.googleusercontent.com', 'client_secret' => 'GOCSPX-test-secret-value-000000'])->assertCreated();
        $this->postJson('/api/v1/admin/integrations/google_oauth/test', ['target' => 'pending'])->assertJsonPath('data.status', 'connected');
        $response = $this->postJson('/api/v1/admin/integrations/google_oauth/activate', ['version_id' => IntegrationVersion::where('integration_key', 'google_oauth')->first()->id])->assertOk();

        $this->assertSame('123456789-abc.apps.googleusercontent.com', config('services.google.client_id'));
        $this->assertContains('reconnect', collect($response->json('required_actions'))->pluck('type')->all());
        $this->assertSecretNowhere('GOCSPX-test-secret-value-000000', $response->getContent());
        // the shared client is what the Calendar integration reports on
        $this->assertTrue(app(IntegrationSettingsService::class)->isConfigured('google_oauth'));
    }

    // ------------------------------------------------------------------ Reverb

    public function test_reverb_credential_changes_stay_restart_required_until_the_server_agrees(): void
    {
        config(['broadcasting.connections.reverb.options' => ['host' => 'reverb.example.com', 'port' => 443, 'scheme' => 'https']]);
        $this->reauth($this->admin());
        $this->save('reverb', ['app_id' => 'app-1', 'app_key' => 'key-abcdef', 'app_secret' => 'reverb-secret-0000000000'])->assertCreated();
        $version = IntegrationVersion::where('integration_key', 'reverb')->first();

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['reverb.example.com/*' => Http::response(['ok' => true], 200)]);
        $this->postJson('/api/v1/admin/integrations/reverb/test', ['target' => 'pending'])->assertJsonPath('data.status', 'connected');
        $response = $this->postJson('/api/v1/admin/integrations/reverb/activate', ['version_id' => $version->id])->assertOk();

        $types = collect($response->json('required_actions'))->pluck('type')->all();
        $this->assertContains('restart', $types);
        $this->assertContains('rebuild', $types);
        $this->assertSame(HealthStatus::RESTART_REQUIRED, $this->getJson('/api/v1/admin/integrations/reverb')->json('data.health.status'));

        // the server still has the old credentials: the signed publish is refused, the status stays "restart required"
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['reverb.example.com/*' => Http::response(['error' => 'bad signature'], 401)]);
        $this->postJson('/api/v1/admin/integrations/reverb/test', ['target' => 'active'])->assertJsonPath('data.status', HealthStatus::RESTART_REQUIRED);
        $this->assertSame(HealthStatus::RESTART_REQUIRED, $this->getJson('/api/v1/admin/integrations/reverb')->json('data.health.status'));

        // after the server restarts with the same credentials the test passes and the status clears
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['reverb.example.com/*' => Http::response(['ok' => true], 200)]);
        $this->postJson('/api/v1/admin/integrations/reverb/test', ['target' => 'active'])->assertJsonPath('data.status', 'connected');
        $this->assertSame('connected', $this->getJson('/api/v1/admin/integrations/reverb')->json('data.health.status'));
    }

    // ------------------------------------------------------------------ SSRF

    public function test_the_network_guard_blocks_internal_and_unlisted_destinations(): void
    {
        $guard = app(EndpointGuard::class);
        $allowed = ['api.openai.com'];

        foreach (['http://api.openai.com/v1/models', 'https://api.openai.com:8443/v1', 'https://user:pw@api.openai.com/', 'https://evil.example.com/', 'https://api.openai.com.evil.example/', 'ftp://api.openai.com/', 'https://169.254.169.254/latest/meta-data'] as $url) {
            try {
                $guard->assertAllowed($url, $allowed);
                $this->fail("{$url} must be blocked");
            } catch (IntegrationException $e) {
                $this->assertSame('ssrf_blocked', $e->reason, $url);
            }
        }
        $this->assertSame('api.openai.com', $guard->assertAllowed('https://api.openai.com/v1/models', $allowed)['host']);
        $this->assertTrue($guard->hostMatches('eu.green-api.com', ['*.green-api.com']));
        $this->assertFalse($guard->hostMatches('green-api.com.evil.net', ['*.green-api.com']));

        // an allowlisted name that resolves to a private address (DNS rebinding / poisoned record) is blocked
        foreach (['10.0.0.5', '127.0.0.1', '169.254.169.254', '192.168.1.1', '172.16.0.1', '::1', '100.64.0.1'] as $private) {
            EndpointGuard::$resolver = fn () => [$private];
            try {
                $guard->assertAllowed('https://api.openai.com/', $allowed);
                $this->fail("{$private} must be blocked");
            } catch (IntegrationException $e) {
                $this->assertSame('ssrf_blocked', $e->reason);
            }
        }
        $this->assertFalse($guard->isPublicAddress('10.1.2.3'));
        $this->assertTrue($guard->isPublicAddress('93.184.216.34'));
    }

    public function test_tests_never_follow_redirects_and_cannot_be_aimed_by_an_admin(): void
    {
        $this->reauth($this->admin());
        // there is no field that accepts a base URL, so a test destination cannot be supplied
        $this->save('gemini', ['base_url' => 'http://169.254.169.254/'])->assertStatus(422);
        $this->save('whatsapp_green_api', ['api_url' => 'http://127.0.0.1/'])->assertStatus(422);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/'])]);
        $this->save('gemini', ['api_key' => self::SECRET])->assertCreated();
        $result = $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending'])->assertOk();
        $this->assertNotSame('connected', $result->json('data.status'));
        Http::assertSentCount(1);
    }

    public function test_connection_tests_are_throttled_per_admin_and_integration(): void
    {
        config(['integrations.test_rate_limit' => 3]);
        RateLimiter::clear('integrations:test:1:gemini');
        $owner = $this->admin();
        $this->signIn($owner);
        Http::fake(['*' => Http::response(['models' => []], 200)]);
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'active'])->assertOk();
        }
        $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'active'])->assertStatus(429);
    }

    // ------------------------------------------------------------------ audit, errors, health

    public function test_the_audit_log_records_names_not_values_and_cannot_be_changed(): void
    {
        $this->reauth($this->admin());
        $this->modelsOk();
        $this->save('gemini', ['api_key' => self::SECRET, 'generate_timeout' => 150])->assertCreated();
        $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending']);
        $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => IntegrationVersion::first()->id])->assertOk();

        $audit = $this->getJson('/api/v1/admin/integrations/audit?integration=gemini')->assertOk();
        $actions = collect($audit->json('data'))->pluck('action')->all();
        foreach (['save_pending', 'test_candidate', 'activate'] as $action) {
            $this->assertContains($action, $actions);
        }
        $save = collect($audit->json('data'))->firstWhere('action', 'save_pending');
        $this->assertEqualsCanonicalizing(['api_key', 'generate_timeout'], $save['changed_fields']);
        $this->assertSame('owner@example.com', $save['admin']);
        $this->assertSecretNowhere(self::SECRET, $audit->getContent());

        $this->getJson('/api/v1/admin/integrations/audit?action=activate&status=success&from=2000-01-01')->assertOk();

        $row = IntegrationAuditLog::first();
        try {
            $row->update(['action' => 'tampered']);
            $this->fail('Audit rows must not be updatable.');
        } catch (\LogicException) {
        }
        try {
            $row->delete();
            $this->fail('Audit rows must not be deletable.');
        } catch (\LogicException) {
        }
        foreach (['put', 'patch', 'delete'] as $verb) {
            $this->{$verb.'Json'}('/api/v1/admin/integrations/audit')->assertStatus(405);
        }
    }

    public function test_provider_errors_are_redacted_and_aggregated(): void
    {
        $errors = app(IntegrationErrors::class);
        for ($i = 0; $i < 3; $i++) {
            $errors->record('gemini', 'summarize', 'RATE_LIMITED', 'HTTP 429 for https://x.test/v1?key='.self::SECRET.' Bearer abcdefghijklmnop');
        }
        $rows = DB::table('integration_errors')->get();
        $this->assertCount(1, $rows);
        $this->assertSame(3, (int) $rows[0]->occurrences);
        $this->assertStringNotContainsString(self::SECRET, $rows[0]->message);
        $this->assertStringNotContainsString('abcdefghijklmnop', $rows[0]->message);
        $this->assertStringStartsWith('ERR-', $rows[0]->reference);

        $this->assertStringNotContainsString(self::SECRET, Redactor::clean('boom '.self::SECRET.' and {"api_key":"zzzzzzzzzzzz"}', [self::SECRET]));
        $this->signIn($this->admin())->getJson('/api/v1/admin/integrations/gemini/errors')->assertOk()->assertJsonPath('data.0.category', 'RATE_LIMITED');
    }

    public function test_health_states_are_honest_and_an_unconfigured_optional_provider_is_not_a_failure(): void
    {
        config(['services.gemini.api_key' => self::SECRET, 'services.openai.api_key' => '', 'services.summary_model' => 'gemini']);
        $health = app(\App\Integrations\Services\IntegrationHealthService::class);

        $this->assertSame(HealthStatus::NOT_CONFIGURED, $health->summary('openai')['status']);
        $this->assertSame(HealthStatus::NOT_TESTED, $health->summary('gemini')['status']);
        $this->assertSame(HealthStatus::DISABLED, $health->summary('payments')['status']);

        $overview = $health->overview();
        $this->assertNotContains('openai', $overview['critical_failures']);
        $this->assertNotContains('openai', $overview['optional_failures']);
        $this->assertTrue($overview['ai_ready']);

        // when OpenAI is the active provider and has no key, that IS critical and Gemini is not
        config(['services.summary_model' => 'openai']);
        app()->forgetInstance(\App\Integrations\Services\IntegrationHealthService::class);
        app()->forgetInstance(IntegrationSettingsService::class);
        $health = app(\App\Integrations\Services\IntegrationHealthService::class);
        $overview = $health->overview();
        $this->assertContains('openai', $overview['critical_failures']);
        $this->assertNotContains('gemini', $overview['critical_failures']);

        // a stored result becomes stale
        config(['services.summary_model' => 'gemini', 'integrations.health_stale_minutes' => 60]);
        DB::table('integration_health')->insert(['integration_key' => 'gemini', 'environment' => 'testing', 'status' => 'connected', 'last_tested_at' => now()->subHours(3), 'created_at' => now(), 'updated_at' => now()]);
        $summary = $health->summary('gemini');
        $this->assertSame('connected', $summary['status']);
        $this->assertTrue($summary['stale']);
    }

    // ------------------------------------------------------------------ environment import

    public function test_env_import_is_dry_run_by_default_idempotent_and_never_prints_a_secret(): void
    {
        config(['services.gemini.api_key' => self::SECRET, 'services.openai.api_key' => 'your-api-key-here']);
        app(IntegrationSettingsService::class)->flush();

        $this->artisan('integrations:import-env', ['--provider' => 'gemini'])->doesntExpectOutputToContain(self::SECRET)->assertSuccessful();
        $this->assertSame(0, IntegrationVersion::count(), 'a dry run stores nothing');

        $this->artisan('integrations:import-env', ['--apply' => true, '--force' => true])->doesntExpectOutputToContain(self::SECRET)->assertSuccessful();
        $gemini = IntegrationVersion::where('integration_key', 'gemini')->first();
        $this->assertSame('active', $gemini->status);
        $this->assertSame('imported', $gemini->source);
        $this->assertSecretNowhere(self::SECRET);

        // the placeholder was ignored
        $openai = IntegrationVersion::where('integration_key', 'openai')->first();
        $this->assertNull($openai?->secrets_encrypted);

        $count = IntegrationVersion::count();
        $this->artisan('integrations:import-env', ['--apply' => true, '--force' => true])->assertSuccessful();
        $this->assertSame($count, IntegrationVersion::count(), 'a second import changes nothing');

        // the imported key is what the integration now resolves, and .env-style config was not rewritten
        $this->assertSame(self::SECRET, app(IntegrationSettingsService::class)->effective('gemini')['values']['api_key']);
    }

    public function test_key_rotation_reencrypts_every_version_with_the_new_key(): void
    {
        $this->reauth($this->admin());
        $this->save('gemini', ['api_key' => self::SECRET])->assertCreated();
        $old = app(SecretCipher::class)->currentKeyVersion();

        $newKey = SecretCipher::generateKey();
        config(['integrations.encryption.keys' => config('integrations.encryption.keys').',v2:'.$newKey, 'integrations.encryption.current' => 'v2']);
        app(SecretCipher::class)->flush();

        $this->artisan('integrations:keys', ['action' => 'rotate'])->assertSuccessful();
        $version = IntegrationVersion::first();
        $this->assertSame('v2', $version->encryption_key_version);
        $this->assertStringStartsWith('v2:', json_decode($version->secrets_encrypted, true)['api_key']);

        // the old key is no longer needed
        config(['integrations.encryption.keys' => 'v2:'.$newKey]);
        app(SecretCipher::class)->flush();
        $envelope = json_decode(IntegrationVersion::first()->secrets_encrypted, true)['api_key'];
        $this->assertSame(self::SECRET, app(SecretCipher::class)->decrypt($envelope, 'testing:gemini:api_key:1'));
        $this->assertNotSame($old, 'v2');
    }

    public function test_retention_erases_old_retired_credentials_but_keeps_the_history(): void
    {
        $this->reauth($this->admin());
        $this->modelsOk();
        foreach ([self::SECRET, self::SECRET2, self::SECRET] as $secret) {
            $this->save('gemini', ['api_key' => $secret])->assertCreated();
            $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending']);
            $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => IntegrationVersion::orderByDesc('version')->first()->id])->assertOk();
        }
        IntegrationVersion::where('version', 1)->update(['updated_at' => now()->subDays(200)]);

        $this->artisan('integrations:prune')->assertSuccessful();
        $v1 = IntegrationVersion::where('version', 1)->first();
        $this->assertNull($v1->secrets_encrypted);
        $this->assertNotNull($v1->secrets_erased_at);
        $this->assertNotNull(IntegrationVersion::where('version', 3)->first()->secrets_encrypted);
        $this->assertGreaterThan(0, IntegrationAuditLog::count());
    }

    public function test_no_secret_reaches_logs_or_any_table_across_a_whole_workflow(): void
    {
        $this->reauth($this->admin());
        $this->modelsOk();
        $this->save('gemini', ['api_key' => self::SECRET])->assertCreated();
        $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending']);
        Http::fake(['*' => Http::response('boom '.self::SECRET, 500)]);
        $this->postJson('/api/v1/admin/integrations/gemini/test', ['target' => 'pending']);
        $this->postJson('/api/v1/admin/integrations/gemini/activate', ['version_id' => IntegrationVersion::first()->id, 'approve_untested' => true]);

        $this->assertSecretNowhere(self::SECRET);
        foreach (['integration_errors', 'integration_health', 'integration_test_results'] as $table) {
            $this->assertStringNotContainsString(self::SECRET, json_encode(DB::table($table)->get()));
        }
    }
}
