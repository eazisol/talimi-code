<?php

namespace Tests\Feature;

use Illuminate\Support\Env;
use Tests\TestCase;

/**
 * Batch 5 (infrastructure): what a production host gets when the operator sets almost
 * nothing. Each config file is re-evaluated under production semantics with the
 * relevant env keys cleared, so a forgotten variable can never open something up.
 */
class B5InfraProductionDefaultsTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $saved = [];

    private const KEYS = [
        'APP_ENV', 'APP_DEBUG', 'PAYMENTS_FAKE', 'PAYMENTS_WEBHOOK_SECRET', 'TALIMI_EMAIL_API_KEY',
        'TALIMI_EMAIL_ENABLED', 'CORS_ALLOWED_ORIGINS', 'CORS_ALLOWED_ORIGIN_PATTERNS',
        'REVERB_ALLOWED_ORIGINS', 'FILESYSTEM_DISK', 'QUEUE_CONNECTION', 'MAIL_MAILER',
        'GEMINI_API_KEY', 'OPENAI_API_KEY', 'API_LIST_MAX_ITEMS', 'DB_QUEUE_RETRY_AFTER',
        'REDIS_QUEUE_RETRY_AFTER', 'SESSION_DRIVER', 'CACHE_STORE',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::KEYS as $key) {
            $this->saved[$key] = [
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
                'getenv' => getenv($key),
            ];
            $this->unsetEnv($key);
        }
        $this->set('APP_ENV', 'production');
        $this->app['env'] = 'production';
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $v) {
            $this->unsetEnv($key);
            if ($v['env'] !== null) {
                $_ENV[$key] = $v['env'];
            }
            if ($v['server'] !== null) {
                $_SERVER[$key] = $v['server'];
            }
            if ($v['getenv'] !== false) {
                putenv($key.'='.$v['getenv']);
            }
        }
        Env::enablePutenv(); // drops the cached repository
        parent::tearDown();
    }

    /** phpunit.xml pre-loads some keys immutably, so remove them at the source. */
    private function unsetEnv(string $key): void
    {
        unset($_ENV[$key], $_SERVER[$key]);
        putenv($key);
        Env::enablePutenv();
    }

    private function set(string $key, string $value): void
    {
        $_ENV[$key] = $_SERVER[$key] = $value;
        putenv($key.'='.$value);
        Env::enablePutenv();
    }

    private function load(string $file): array
    {
        return require config_path($file.'.php');
    }

    public function test_debug_is_off_and_env_defaults_to_production_when_nothing_is_set(): void
    {
        $this->unsetEnv('APP_ENV');
        $app = $this->load('app');

        $this->assertSame('production', $app['env']);
        $this->assertFalse($app['debug']);
        $this->assertSame(2000, $app['list_max_items']);
    }

    public function test_fake_payments_cannot_be_enabled_in_production_and_webhook_is_off_without_secret(): void
    {
        $this->set('PAYMENTS_FAKE', 'true');
        $services = $this->load('services');

        $this->assertFalse($services['payments']['fake']);
        $this->assertNull($services['payments']['webhook_secret']);

        $this->set('PAYMENTS_WEBHOOK_SECRET', '');
        $this->assertNull($this->load('services')['payments']['webhook_secret'], 'blank secret keeps the webhook disabled');
    }

    public function test_fake_payments_default_off(): void
    {
        $this->assertFalse($this->load('services')['payments']['fake']);
    }

    public function test_email_api_key_has_no_committed_default_so_mail_is_skipped(): void
    {
        $email = $this->load('services')['talimi_email'];

        $this->assertSame('', $email['api_key']);
        $this->assertSame('https://crm.webxceed.com/api/send-email', $email['endpoint']);
    }

    public function test_ai_provider_keys_are_blank_by_default(): void
    {
        $services = $this->load('services');

        $this->assertEmpty($services['gemini']['api_key'] ?? null);
        $this->assertEmpty($services['openai']['api_key'] ?? null);
    }

    public function test_cors_in_production_contains_no_localhost_and_no_wildcard(): void
    {
        $cors = $this->load('cors');

        $this->assertNotContains('*', $cors['allowed_origins']);
        foreach ($cors['allowed_origins'] as $origin) {
            $this->assertStringStartsWith($origin === 'capacitor://localhost' ? 'capacitor://' : 'https://', $origin);
        }
        $this->assertContains('https://beta.talimi.co', $cors['allowed_origins']);
        $this->assertTrue($cors['supports_credentials']);
        foreach ($cors['allowed_origins_patterns'] as $pattern) {
            $this->assertSame(0, preg_match($pattern, 'http://localhost:5173'), $pattern);
            $this->assertSame(0, preg_match($pattern, 'http://127.0.0.1:8080'), $pattern);
        }
    }

    public function test_cors_star_is_ignored_in_production(): void
    {
        $this->set('CORS_ALLOWED_ORIGINS', '*');
        $cors = $this->load('cors');

        $this->assertNotContains('*', $cors['allowed_origins']);
        $this->assertNotSame([], $cors['allowed_origins']);
    }

    /** Documented behaviour: Reverb is '*' unless the operator sets REVERB_ALLOWED_ORIGINS. */
    public function test_reverb_origins_are_wildcard_by_default_and_narrowed_by_env(): void
    {
        $default = $this->load('reverb')['apps']['apps'][0]['allowed_origins'];
        $this->assertSame(['*'], $default, 'default stays "*": staging/production MUST set REVERB_ALLOWED_ORIGINS');

        $this->set('REVERB_ALLOWED_ORIGINS', 'staging.talimi.co, *.talimi.co');
        $narrowed = $this->load('reverb')['apps']['apps'][0]['allowed_origins'];
        $this->assertSame(['staging.talimi.co', '*.talimi.co'], $narrowed);
        $this->assertNotContains('*', $narrowed);
    }

    public function test_queue_mail_session_and_cache_defaults_are_the_documented_safe_ones(): void
    {
        $queue = $this->load('queue');
        $this->assertSame('database', $queue['default']);
        $this->assertGreaterThan(1800, (int) $queue['connections']['database']['retry_after']);
        $this->assertSame('log', $this->load('mail')['default'], 'unset MAIL_MAILER never talks to a real server');
        $this->assertSame('database', $this->load('session')['driver']);
        $this->assertSame('database', $this->load('cache')['default']);
    }

    public function test_user_files_live_on_private_disks_without_public_urls(): void
    {
        $fs = $this->load('filesystems');

        $this->assertSame('local', $fs['default']);
        $this->assertArrayNotHasKey('url', $fs['disks']['private']);
        $this->assertArrayNotHasKey('visibility', $fs['disks']['private']);
        $this->assertArrayNotHasKey('visibility', $fs['disks']['local']);
        // Only the explicit "public" disk is web-served, and no user upload is written to it.
        $this->assertSame('public', $fs['disks']['public']['visibility']);
    }

    public function test_session_cookie_is_http_only_and_lax_by_default(): void
    {
        $session = $this->load('session');

        $this->assertTrue($session['http_only']);
        $this->assertSame('lax', $session['same_site']);
    }

    public function test_sanctum_tokens_and_stateful_domains(): void
    {
        $sanctum = $this->load('sanctum');

        $this->assertNull($sanctum['expiration'], 'documented: bearer tokens are long-lived, revoked on logout');
        foreach ($sanctum['stateful'] as $domain) {
            $this->assertStringNotContainsString('*', $domain);
        }
    }
}
