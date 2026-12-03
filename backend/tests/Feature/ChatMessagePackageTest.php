<?php

namespace Tests\Feature;

use App\Models\ChatMessagePackage;
use App\Models\Conversation;
use App\Models\MentorProfile;
use App\Models\User;
use App\Services\ChatPackageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/** Client decision 2026-12-01: paid chat offers are packages of messages. Real payment stays disabled. */
class ChatMessagePackageTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private User $provider;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->student = User::create(['name' => 'Stu', 'email' => 's@example.com', 'password' => 'password', 'role' => 'student']);
        $this->provider = User::create(['name' => 'Prov', 'email' => 'p@example.com', 'password' => 'password', 'role' => 'mentor']);
        $this->provider->forceFill(['provider_plan_active' => true, 'provider_plan_activated_at' => now()])->save();
        $profile = MentorProfile::create(['user_id' => $this->provider->id, 'slug' => 'prov-pkg', 'profession' => 'Tutor', 'verification_status' => 'approved',
            'is_listed' => true, 'timezone' => 'Asia/Jerusalem', 'chat_price_cents' => 1000, 'zoom_price_cents' => 2000]);
        $this->conversation = Conversation::create(['student_id' => $this->student->id, 'mentor_id' => $this->provider->id, 'mentor_profile_id' => $profile->id]);
    }

    private function offer(array $extra = []): array
    {
        return $this->actingAs($this->provider)->postJson("/api/v1/conversations/{$this->conversation->id}/offers", array_merge([
            'kind' => 'payment', 'amount_cents' => 5000, 'message_quantity' => 20, 'title' => '20 messages',
        ], $extra))->assertCreated()->json('data');
    }

    public function test_provider_sends_a_message_package_offer_with_quantity_and_price(): void
    {
        $o = $this->offer();
        $this->assertSame(20, $o['message_quantity']);
        $this->assertSame(5000, $o['amount_cents']);
        $this->assertFalse($o['payment_processed']);
        $this->assertNull($o['package']); // nothing exists until the student accepts
    }

    public function test_quantity_is_validated(): void
    {
        foreach ([0, -1, 5000] as $bad) {
            $this->actingAs($this->provider)->postJson("/api/v1/conversations/{$this->conversation->id}/offers", [
                'kind' => 'payment', 'amount_cents' => 5000, 'message_quantity' => $bad,
            ])->assertStatus(422);
        }
    }

    public function test_accepting_creates_a_pending_package_and_grants_nothing(): void
    {
        $o = $this->offer();
        $r = $this->actingAs($this->student)->postJson("/api/v1/offers/{$o['id']}/accept")->assertOk();
        $r->assertJsonPath('data.package.status', 'pending_payment')->assertJsonPath('data.package.remaining', 20)->assertJsonPath('data.package.active', false);
        $this->assertSame(1, ChatMessagePackage::count());
        // accepting twice does not duplicate it
        $this->actingAs($this->student)->postJson("/api/v1/offers/{$o['id']}/accept")->assertOk();
        $this->assertSame(1, ChatMessagePackage::count());
    }

    public function test_package_cannot_be_activated_while_payments_are_disabled(): void
    {
        $o = $this->offer();
        $this->actingAs($this->student)->postJson("/api/v1/offers/{$o['id']}/accept")->assertOk();
        $pkg = ChatMessagePackage::first();
        $this->expectException(RuntimeException::class);
        app(ChatPackageService::class)->activateAfterConfirmedPayment($pkg, 'ref-1');
    }

    public function test_consumption_is_blocked_until_the_counting_rule_is_confirmed(): void
    {
        $o = $this->offer(['message_quantity' => 3]);
        $this->actingAs($this->student)->postJson("/api/v1/offers/{$o['id']}/accept")->assertOk();
        config(['chat_packages.payment_confirmation_enabled' => true]); // simulate a future verified payment
        $pkg = app(ChatPackageService::class)->activateAfterConfirmedPayment(ChatMessagePackage::first(), 'ref-1');
        $this->assertSame('active', $pkg->status);

        $this->actingAs($this->student)->postJson("/api/v1/conversations/{$this->conversation->id}/messages", ['body' => 'First question'])->assertCreated();
        $this->assertSame(0, ChatMessagePackage::first()->used_messages); // rule not confirmed: nothing counted
    }

    public function test_confirmed_rule_counts_only_the_agreed_messages_down_to_exhausted(): void
    {
        $o = $this->offer(['message_quantity' => 2]);
        $this->actingAs($this->student)->postJson("/api/v1/offers/{$o['id']}/accept")->assertOk();
        config(['chat_packages.payment_confirmation_enabled' => true, 'chat_packages.counting_rule' => 'student_messages']);
        app(ChatPackageService::class)->activateAfterConfirmedPayment(ChatMessagePackage::first(), 'ref-1');

        $send = fn (User $u, string $b) => $this->actingAs($u)->postJson("/api/v1/conversations/{$this->conversation->id}/messages", ['body' => $b])->assertCreated();
        $send($this->provider, 'Provider reply'); // not counted under this rule
        $this->assertSame(0, ChatMessagePackage::first()->used_messages);
        $send($this->student, 'Q1');
        $send($this->student, 'Q2');
        $pkg = ChatMessagePackage::first();
        $this->assertSame(2, $pkg->used_messages);
        $this->assertSame('exhausted', $pkg->status);
        $send($this->student, 'Q3'); // never below zero
        $this->assertSame(2, ChatMessagePackage::first()->used_messages);
    }

    public function test_plain_payment_requests_without_quantity_are_unchanged(): void
    {
        $o = $this->actingAs($this->provider)->postJson("/api/v1/conversations/{$this->conversation->id}/offers", ['kind' => 'payment', 'amount_cents' => 2000])
            ->assertCreated()->json('data');
        $this->assertNull($o['message_quantity']);
        $this->assertNull($o['package']);
        $this->actingAs($this->student)->postJson("/api/v1/offers/{$o['id']}/accept")->assertOk();
        $this->assertSame(0, ChatMessagePackage::count());
    }

    public function test_provider_chosen_currency_is_stored_and_validated_without_conversion(): void
    {
        $o = $this->offer(['currency' => 'usd']);
        $this->assertSame('USD', $o['currency']);
        $this->assertTrue($o['currency_confirmed']);
        $this->assertSame(5000, $o['amount_cents']); // amount is never converted
        $this->assertDatabaseHas('chat_offers', ['id' => $o['id'], 'currency' => 'USD', 'price_cents' => 5000]);
        $this->actingAs($this->provider)->postJson("/api/v1/conversations/{$this->conversation->id}/offers", [
            'kind' => 'payment', 'amount_cents' => 5000, 'currency' => 'EUR',
        ])->assertStatus(422);
        $this->assertNull($this->offer()['currency']); // optional: unset stays null (not assumed)
    }

    public function test_no_automatic_restriction_a_pending_package_never_blocks_chatting(): void
    {
        $o = $this->offer(['message_quantity' => 1]);
        $this->actingAs($this->student)->postJson("/api/v1/offers/{$o['id']}/accept")->assertOk();
        $cid = $this->conversation->id;
        foreach (range(1, 3) as $i) {
            $this->actingAs($this->student)->postJson("/api/v1/conversations/{$cid}/messages", ['body' => "hello {$i}"])->assertCreated();
            $this->actingAs($this->provider)->postJson("/api/v1/conversations/{$cid}/messages", ['body' => "reply {$i}"])->assertCreated();
        }
        $this->assertSame(0, ChatMessagePackage::first()->used_messages); // nothing counted, nothing restricted
    }
}
