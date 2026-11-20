<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Missing Google credentials must yield controlled, secret-free responses (no provider calls). */
class IntegrationNotConfiguredTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.google.client_id', '');
        config()->set('services.google.client_secret', '');
        config()->set('app.frontend_url', 'https://app.test');
    }

    public function test_login_redirect_json_reports_google_not_configured(): void
    {
        $this->getJson('/api/v1/auth/google/redirect')
            ->assertStatus(503)
            ->assertJsonPath('code', 'GOOGLE_NOT_CONFIGURED');
    }

    public function test_popup_login_lands_on_the_spa_callback_with_a_readable_error(): void
    {
        $location = (string) $this->get('/api/v1/auth/google/redirect?follow=1')->headers->get('Location');

        $this->assertStringContainsString('/auth/callback?error=', $location);
    }

    public function test_drive_and_calendar_urls_report_not_configured(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/auth/google/drive-url')->assertStatus(503)->assertJsonPath('code', 'GOOGLE_NOT_CONFIGURED');
        $this->actingAs($user)->postJson('/api/v1/auth/google/calendar-url')->assertStatus(503)->assertJsonPath('code', 'GOOGLE_NOT_CONFIGURED');
    }

    public function test_callback_and_exchange_fail_safely_without_google_config(): void
    {
        $location = (string) $this->get('/api/v1/auth/google/callback?code=x&state=nope')->headers->get('Location');
        $this->assertStringContainsString('/auth/callback?error=', $location);

        $this->postJson('/api/v1/auth/google/exchange', ['code' => 'nope'])->assertStatus(400);
    }
}
