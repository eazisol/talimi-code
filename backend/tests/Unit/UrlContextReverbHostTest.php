<?php

namespace Tests\Unit;

use App\Integrations\Guide\UrlContext;
use Tests\TestCase;

class UrlContextReverbHostTest extends TestCase
{
    public function test_loopback_reverb_host_is_replaced_by_the_public_api_host_in_guide_values(): void
    {
        config([
            'app.url' => 'https://api-staging.example.test',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'broadcasting.connections.reverb.options.scheme' => 'http',
        ]);

        $tokens = UrlContext::tokens();

        $this->assertSame('api-staging.example.test', $tokens['ws_host']);
        $this->assertSame('wss://api-staging.example.test', $tokens['ws_url']);
    }

    public function test_a_public_reverb_host_is_kept(): void
    {
        config([
            'app.url' => 'https://api-staging.example.test',
            'broadcasting.connections.reverb.options.host' => 'ws.example.test',
            'broadcasting.connections.reverb.options.scheme' => 'https',
        ]);

        $this->assertSame('ws.example.test', UrlContext::tokens()['ws_host']);
    }
}
