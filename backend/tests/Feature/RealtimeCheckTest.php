<?php

namespace Tests\Feature;

use Tests\TestCase;

class RealtimeCheckTest extends TestCase
{
    public function test_it_fails_with_a_clear_message_when_the_driver_is_not_reverb(): void
    {
        config()->set('broadcasting.default', 'log');

        $this->artisan('realtime:check')
            ->expectsOutputToContain('not "reverb"')
            ->assertExitCode(1);
    }

    public function test_it_reports_the_target_without_printing_secrets_and_fails_fast_when_nothing_listens(): void
    {
        config()->set('broadcasting.default', 'reverb');
        config()->set('broadcasting.connections.reverb.key', 'test-key');
        config()->set('broadcasting.connections.reverb.secret', 'super-secret-value');
        config()->set('broadcasting.connections.reverb.app_id', '1');
        config()->set('broadcasting.connections.reverb.options', [
            'host' => '127.0.0.1', 'port' => 1, 'scheme' => 'http', 'useTLS' => false, 'path' => '',
        ]);
        config()->set('broadcasting.connections.reverb.client_options', ['timeout' => 1, 'connect_timeout' => 1]);

        $this->artisan('realtime:check')
            ->expectsOutputToContain('http://127.0.0.1:1')
            ->doesntExpectOutputToContain('super-secret-value')
            ->assertExitCode(1);
    }

    public function test_the_publish_timeout_is_bounded(): void
    {
        $client = config('broadcasting.connections.reverb.client_options');

        $this->assertLessThanOrEqual(5, $client['timeout']);
        $this->assertLessThanOrEqual(5, $client['connect_timeout']);
    }
}
