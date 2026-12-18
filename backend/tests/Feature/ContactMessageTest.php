<?php

namespace Tests\Feature;

use App\Models\ContactMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** QA B-44 / LP-07: the public contact form stores every message; no real e-mail is ever sent from a test. */
class ContactMessageTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_visitor_can_send_a_message_and_it_is_stored(): void
    {
        Http::fake();
        config(['services.talimi_email.api_key' => '', 'services.talimi_email.contact_to' => '']);

        $this->postJson('/api/v1/contact', [
            'name' => 'Rina', 'email' => 'rina@example.test', 'subject' => 'Demo', 'message' => 'Please contact me about a demo.', 'locale' => 'he',
        ])->assertCreated();

        $row = ContactMessage::firstOrFail();
        $this->assertSame('new', $row->status);
        $this->assertSame('skipped', $row->email_status);
        Http::assertNothingSent();
    }

    public function test_it_is_e_mailed_to_the_team_when_delivery_is_configured(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        config([
            'services.talimi_email.enabled' => true,
            'services.talimi_email.api_key' => 'test-key-not-real',
            'services.talimi_email.contact_to' => 'team@example.test',
        ]);

        $this->postJson('/api/v1/contact', ['name' => 'Omar', 'email' => 'omar@example.test', 'message' => 'Hello, I have a question.'])->assertCreated();

        $this->assertSame('sent', ContactMessage::firstOrFail()->email_status);
        Http::assertSentCount(1);
    }

    public function test_validation_and_honeypot(): void
    {
        $this->postJson('/api/v1/contact', ['name' => '', 'email' => 'nope', 'message' => 'x'])->assertUnprocessable();
        $this->postJson('/api/v1/contact', ['name' => 'Bot', 'email' => 'bot@example.test', 'message' => 'spam spam spam', 'website' => 'http://spam'])->assertCreated();
        $this->assertSame(0, ContactMessage::count());
    }

    public function test_only_admins_can_read_and_update_messages(): void
    {
        $message = ContactMessage::create(['name' => 'A', 'email' => 'a@example.test', 'message' => 'Hello there', 'status' => 'new']);
        $student = User::create(['name' => 'S', 'email' => 's@example.test', 'password' => 'password', 'role' => 'student']);
        $admin = User::create(['name' => 'Ad', 'email' => 'ad@example.test', 'password' => 'password', 'role' => 'admin']);

        $this->actingAs($student)->getJson('/api/v1/admin/contact-messages')->assertForbidden();
        $this->actingAs($admin)->getJson('/api/v1/admin/contact-messages')->assertOk()->assertJsonPath('stats.new', 1);
        $this->actingAs($admin)->putJson("/api/v1/admin/contact-messages/{$message->id}", ['status' => 'handled'])->assertOk();
        $this->assertSame('handled', $message->fresh()->status);
    }
}
