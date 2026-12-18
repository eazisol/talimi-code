<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsAppGroup;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppSummaryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F-1: WhatsApp summary limits are Platform Settings enforced by the real service. Mocked data only. */
class WhatsAppSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_message_limit_is_a_setting_and_keeps_the_newest_messages(): void
    {
        $admin = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
        $g = WhatsAppGroup::create(['chat_id' => 'x@g.us', 'name' => 'Bio', 'admin_approved' => true, 'active' => true]);
        foreach (range(1, 60) as $i) {
            WhatsAppMessage::create(['whatsapp_group_id' => $g->id, 'green_api_message_id' => "m$i", 'sender_jid' => 'a@c.us', 'body' => "msg $i", 'type' => 'textMessage', 'sent_at' => now()->subHours(100 - $i)]);
        }
        $svc = app(WhatsAppSummaryService::class);
        $from = Carbon::now()->subDays(10);
        $to = Carbon::now();
        $this->assertSame(60, $svc->buildTranscript($g, $from, $to)['count']);

        $this->actingAs($admin)->putJson('/api/v1/admin/settings/communication.whatsapp_max_messages_per_summary', ['value' => 50])->assertOk();
        $r = $svc->buildTranscript($g, $from, $to);
        $this->assertSame(50, $r['count']);
        $this->assertStringContainsString('msg 60', $r['text']);
        $this->assertStringNotContainsString('msg 1:', $r['text']);

        $this->actingAs($admin)->putJson('/api/v1/admin/settings/communication.whatsapp_max_messages_per_summary', ['value' => 10])->assertStatus(422);
        $this->actingAs($admin)->putJson('/api/v1/admin/settings/communication.whatsapp_max_days', ['value' => 7])->assertOk();
        $this->assertSame(7, WhatsAppSummaryService::maxDays());
    }
}
