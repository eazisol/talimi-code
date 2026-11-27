<?php

namespace Tests\Feature\Integrations;

use App\Integrations\Security\EndpointGuard;
use App\Integrations\Security\SecretCipher;
use App\Integrations\Services\IntegrationSettingsService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Shared setup: an encryption key, an owner admin, mocked DNS and a capture of everything that is logged. */
abstract class IntegrationTestCase extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    protected array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'integrations.encryption.keys' => 'v1:'.SecretCipher::generateKey(),
            'integrations.encryption.current' => 'v1',
            'integrations.owner_email' => 'owner@example.com',
            'integrations.environment' => 'testing',
        ]);
        app(SecretCipher::class)->flush();
        app(IntegrationSettingsService::class)->flush();
        // The environment baseline is read once. With a persistent database (MySQL) the tables already exist at boot, so the
        // service snapshots the baseline before a test sets its config(); with SQLite :memory: it does not. Start every test clean.
        $baseline = new \ReflectionProperty(IntegrationSettingsService::class, 'baseline');
        $baseline->setValue(app(IntegrationSettingsService::class), null);
        EndpointGuard::$resolver = fn (string $host) => ['93.184.216.34'];

        $this->logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = $e->message.' '.json_encode($e->context);
        });
    }

    protected function tearDown(): void
    {
        EndpointGuard::$resolver = null;
        parent::tearDown();
    }

    protected function admin(string $email = 'owner@example.com'): User
    {
        return User::create(['name' => 'Admin '.$email, 'email' => $email, 'password' => 'password', 'role' => 'admin']);
    }

    protected function student(): User
    {
        return User::create(['name' => 'Stu', 'email' => 'stu'.uniqid().'@example.com', 'password' => 'password', 'role' => 'student']);
    }

    protected function signIn(User $user): static
    {
        Sanctum::actingAs($user);

        return $this;
    }

    /** Confirms the password so credential-changing calls are allowed. */
    protected function reauth(User $user): static
    {
        $this->signIn($user)->postJson('/api/v1/admin/integrations/reauth', ['password' => 'password'])->assertOk();

        return $this;
    }

    protected function save(string $key, array $fields, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->putJson("/api/v1/admin/integrations/{$key}/pending", array_merge(['fields' => $fields], $extra));
    }

    /** Asserts a secret appears nowhere: in the response, the database, the logs. */
    protected function assertSecretNowhere(string $secret, ?string $responseBody = null): void
    {
        if ($responseBody !== null) {
            $this->assertStringNotContainsString($secret, $responseBody);
        }
        foreach (['integration_versions', 'integration_configs', 'integration_health', 'integration_test_results', 'integration_errors', 'integration_audit_logs'] as $table) {
            $this->assertStringNotContainsString($secret, json_encode(DB::table($table)->get()), "secret found in {$table}");
        }
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsString($secret, $line, 'secret found in a log line');
        }
    }
}
