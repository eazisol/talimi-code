<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Staging returned Access-Control-Max-Age: 0, so every API call paid an extra preflight. */
class CorsPreflightCacheTest extends TestCase
{
    public function test_preflight_for_an_allowed_origin_is_cacheable(): void
    {
        $response = $this->call('OPTIONS', '/api/v1/auth/login', [], [], [], [
            'HTTP_ORIGIN' => 'https://staging.talimi.co',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type',
        ]);

        $response->assertNoContent();
        $this->assertSame('https://staging.talimi.co', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('600', $response->headers->get('Access-Control-Max-Age'));
    }

    public function test_preflight_for_a_foreign_origin_is_not_allowed(): void
    {
        $response = $this->call('OPTIONS', '/api/v1/auth/login', [], [], [], [
            'HTTP_ORIGIN' => 'https://evil.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);

        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }
}
