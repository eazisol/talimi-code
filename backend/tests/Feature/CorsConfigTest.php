<?php

namespace Tests\Feature;

use Illuminate\Support\Env;
use Tests\TestCase;

class CorsConfigTest extends TestCase
{
    private const KEYS = ['CORS_ALLOWED_ORIGINS', 'CORS_ALLOWED_ORIGIN_PATTERNS'];

    protected function tearDown(): void
    {
        foreach (self::KEYS as $key) {
            $this->setEnv($key, null);
        }
        parent::tearDown();
    }

    private function setEnv(string $key, ?string $value): void
    {
        $repo = Env::getRepository();
        $repo->clear($key);
        if ($value !== null) {
            $repo->set($key, $value);
        }
    }

    /** Evaluate config/cors.php under a given app environment and env overrides. */
    private function loadConfig(string $appEnv = 'local', array $env = []): array
    {
        $previous = $this->app['env'];
        $this->app['env'] = $appEnv;
        foreach (self::KEYS as $key) {
            $this->setEnv($key, $env[$key] ?? null);
        }

        try {
            return require config_path('cors.php');
        } finally {
            $this->app['env'] = $previous;
        }
    }

    private function originAllowed(array $cfg, string $origin): bool
    {
        if (in_array($origin, $cfg['allowed_origins'], true)) {
            return true;
        }
        foreach ($cfg['allowed_origins_patterns'] as $p) {
            if (preg_match($p, $origin) === 1) {
                return true;
            }
        }

        return false;
    }

    public function test_default_production_lists_are_unchanged_and_exclude_localhost(): void
    {
        $cfg = $this->loadConfig('production');

        $this->assertSame([
            'https://beta.talimi.co',
            'https://talimi.co',
            'https://www.talimi.co',
            'https://talilmi-ai-study-nexus.lovable.app',
            'https://talilmi-learn-flow.lovable.app',
            'capacitor://localhost',
        ], $cfg['allowed_origins']);
        $this->assertSame([
            '#^https://.*\.lovable\.app$#',
            '#^https://.*\.lovableproject\.com$#',
            '#^https://.*\.talimi\.co$#',
        ], $cfg['allowed_origins_patterns']);
        $this->assertTrue($cfg['supports_credentials']);
        foreach (['http://localhost:8080', 'http://localhost:3000', 'http://localhost:5173', 'http://127.0.0.1:8382'] as $o) {
            $this->assertFalse($this->originAllowed($cfg, $o), $o);
        }
        $this->assertTrue($this->originAllowed($cfg, 'https://talimi.co'));
        $this->assertFalse($this->originAllowed($cfg, 'https://evil.example'));
    }

    public function test_non_production_allows_any_localhost_port(): void
    {
        foreach (['local', 'testing', 'staging'] as $env) {
            $cfg = $this->loadConfig($env);
            foreach (['http://localhost:5173', 'http://127.0.0.1:8382', 'http://localhost:8080', 'http://localhost'] as $o) {
                $this->assertTrue($this->originAllowed($cfg, $o), "$env $o");
            }
            $this->assertFalse($this->originAllowed($cfg, 'http://localhost.evil.example'));
            $this->assertFalse($this->originAllowed($cfg, 'https://localhost:5173'));
        }
    }

    public function test_origins_env_replaces_defaults_with_trimming_and_empties_dropped(): void
    {
        $cfg = $this->loadConfig('production', ['CORS_ALLOWED_ORIGINS' => ' https://a.example , ,https://b.example,, ']);

        $this->assertSame(['https://a.example', 'https://b.example'], $cfg['allowed_origins']);
        $this->assertNotContains('https://talimi.co', $cfg['allowed_origins']);
    }

    public function test_blank_origins_env_keeps_defaults(): void
    {
        $cfg = $this->loadConfig('production', ['CORS_ALLOWED_ORIGINS' => '  , ']);

        $this->assertContains('https://talimi.co', $cfg['allowed_origins']);
    }

    public function test_wildcard_origin_is_never_honoured(): void
    {
        $cfg = $this->loadConfig('production', ['CORS_ALLOWED_ORIGINS' => '*']);
        $this->assertNotContains('*', $cfg['allowed_origins']);
        $this->assertContains('https://talimi.co', $cfg['allowed_origins']);
        $this->assertFalse($this->originAllowed($cfg, 'https://evil.example'));

        $cfg = $this->loadConfig('production', ['CORS_ALLOWED_ORIGINS' => '*, https://a.example']);
        $this->assertSame(['https://a.example'], $cfg['allowed_origins']);
    }

    public function test_patterns_env_replaces_defaults_and_skips_invalid_regexes(): void
    {
        $cfg = $this->loadConfig('production', [
            'CORS_ALLOWED_ORIGIN_PATTERNS' => ' ~^https://.*\.example\.com$~ , #(unclosed , ',
        ]);

        $this->assertSame(['~^https://.*\.example\.com$~'], $cfg['allowed_origins_patterns']);
        $this->assertTrue($this->originAllowed($cfg, 'https://x.example.com'));
        $this->assertFalse($this->originAllowed($cfg, 'https://x.lovable.app'));
    }

    public function test_all_invalid_patterns_fall_back_to_defaults(): void
    {
        $cfg = $this->loadConfig('production', ['CORS_ALLOWED_ORIGIN_PATTERNS' => '#(bad']);

        $this->assertCount(3, $cfg['allowed_origins_patterns']);
    }

    public function test_preflight_and_get_for_allowed_origin_echo_origin_with_credentials(): void
    {
        $preflight = $this->call('OPTIONS', '/api/v1/plans', [], [], [], [
            'HTTP_ORIGIN' => 'https://talimi.co',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization',
        ]);
        $this->assertSame('https://talimi.co', $preflight->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $preflight->headers->get('Access-Control-Allow-Credentials'));

        $get = $this->withHeader('Origin', 'https://talimi.co')->get('/api/v1/plans');
        $this->assertSame('https://talimi.co', $get->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $get->headers->get('Access-Control-Allow-Credentials'));
    }

    public function test_unknown_origin_gets_no_cors_headers(): void
    {
        $preflight = $this->call('OPTIONS', '/api/v1/plans', [], [], [], [
            'HTTP_ORIGIN' => 'https://evil.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);
        $this->assertNull($preflight->headers->get('Access-Control-Allow-Origin'));

        $get = $this->withHeader('Origin', 'https://evil.example')->get('/api/v1/plans');
        $this->assertNull($get->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_localhost_origins_allowed_in_testing_environment(): void
    {
        foreach (['http://localhost:5173', 'http://127.0.0.1:8382'] as $origin) {
            $get = $this->withHeader('Origin', $origin)->get('/api/v1/plans');
            $this->assertSame($origin, $get->headers->get('Access-Control-Allow-Origin'), $origin);
            $this->assertSame('true', $get->headers->get('Access-Control-Allow-Credentials'));
        }
    }
}
