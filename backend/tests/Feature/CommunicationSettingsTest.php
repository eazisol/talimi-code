<?php

namespace Tests\Feature;

use App\Jobs\SendNotificationEmailJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** H-1: communication settings are enforced by the real notification and contact code. No e-mail is sent. */
class CommunicationSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_categories_can_be_switched_off_by_an_administrator(): void
    {
        $admin = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
        $this->assertTrue(SendNotificationEmailJob::categoryEnabled('message.received'));
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/communication.email_categories', ['value' => ['summaries', 'sessions']])->assertOk();
        $this->assertFalse(SendNotificationEmailJob::categoryEnabled('message.received'));
        $this->assertFalse(SendNotificationEmailJob::categoryEnabled('offer.payment'));
        $this->assertTrue(SendNotificationEmailJob::categoryEnabled('lecture.ready'));
        $this->assertTrue(SendNotificationEmailJob::categoryEnabled('meeting.reminder'));
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/communication.email_categories', ['value' => ['bogus']])->assertStatus(422);
    }

    public function test_support_email_is_public_and_validated_as_text(): void
    {
        $admin = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
        $this->getJson('/api/v1/public-settings')->assertOk()->assertJsonPath('data.support_email', '');
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/communication.support_email', ['value' => 'help@example.com'])->assertOk();
        $this->getJson('/api/v1/public-settings')->assertJsonPath('data.support_email', 'help@example.com');
    }

    public function test_offer_and_assistant_limits_are_settings_enforced_by_the_code(): void
    {
        $admin = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
        $this->assertSame(1_000_000, \App\Services\ChatOfferService::maxAmountCents());
        $this->assertSame(5, \App\Services\ChatOfferService::maxSlots());
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/payments.offer_max_amount', ['value' => 500, 'confirm' => true])->assertOk();
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/payments.offer_max_slots', ['value' => 2])->assertOk();
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/payments.offer_max_open', ['value' => 1])->assertOk();
        $this->assertSame(50_000, \App\Services\ChatOfferService::maxAmountCents());
        $this->assertSame(2, \App\Services\ChatOfferService::maxSlots());
        $this->assertSame(1, \App\Services\ChatOfferService::maxPending());
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/payments.offer_max_amount', ['value' => 500])->assertStatus(422); // financial change needs confirmation
    }

    public function test_email_greeting_and_footer_are_editable_per_language_and_reach_the_rendered_email(): void
    {
        $admin = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
        $he = User::create(['name' => 'Dana', 'email' => 'd@example.com', 'password' => 'password', 'role' => 'student', 'locale' => 'he']);
        $mail = fn () => app(\App\Services\EmailService::class)->renderNotification($he, ['title' => 'T', 'body' => 'B']);
        $html = $mail();
        $this->assertStringContainsString('שלום Dana,', $html);
        $this->assertStringContainsString('תלימי', $html);
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/communication.email_greeting_he', ['value' => 'היי {name}!'])->assertOk();
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/communication.email_footer_he', ['value' => 'טקסט תחתית מותאם'])->assertOk();
        $html = $mail();
        $this->assertStringContainsString('היי Dana!', $html);
        $this->assertStringContainsString('טקסט תחתית מותאם', $html);
    }
}
