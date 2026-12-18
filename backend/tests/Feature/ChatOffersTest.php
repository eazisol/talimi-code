<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\ChatOffer;
use App\Models\ChatOfferEvent;
use App\Models\Conversation;
use App\Models\MentorAvailability;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use App\Services\MentorSlotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Provider booking offers and payment requests inside a conversation (client decision 2026-11-27).
 * A booking offer books through the normal booking system with real slots; a payment request never processes or
 * records a payment: it can only be accepted, declined, cancelled or expire.
 */
class ChatOffersTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private User $provider;

    private MentorProfile $profile;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->student = User::create(['name' => 'Stu', 'email' => 's@example.com', 'password' => 'password', 'role' => 'student']);
        $this->provider = User::create(['name' => 'Prov', 'email' => 'p@example.com', 'password' => 'password', 'role' => 'mentor']);
        $this->provider->forceFill(['provider_plan_active' => true, 'provider_plan_activated_at' => now()])->save();
        $this->profile = MentorProfile::create([
            'user_id' => $this->provider->id, 'slug' => 'prov-offer', 'profession' => 'Tutor', 'verification_status' => 'approved',
            'is_listed' => true, 'timezone' => 'Asia/Jerusalem', 'chat_price_cents' => 1000, 'zoom_price_cents' => 2000,
        ]);
        foreach (range(0, 6) as $weekday) {
            MentorAvailability::create(['mentor_profile_id' => $this->profile->id, 'weekday' => $weekday, 'start_time' => '09:00', 'end_time' => '17:00', 'slot_minutes' => 60]);
        }
        $this->conversation = Conversation::create(['student_id' => $this->student->id, 'mentor_id' => $this->provider->id, 'mentor_profile_id' => $this->profile->id]);
    }

    /** @return array<int, string> real bookable slots as "Y-m-d H:i" */
    private function realSlots(int $count = 2): array
    {
        $out = [];
        foreach (app(MentorSlotService::class)->upcoming($this->profile, 14) as $day) {
            foreach ($day['slots'] as $time) {
                $out[] = $day['date'].' '.$time;
                if (count($out) >= $count) {
                    return $out;
                }
            }
        }

        return $out;
    }

    private function bookingPayload(array $over = []): array
    {
        return array_merge(['kind' => 'booking', 'type' => 'zoom', 'duration_minutes' => 60, 'title' => 'Exam prep', 'slots' => $this->realSlots(2)], $over);
    }

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    public function test_only_the_provider_of_the_conversation_can_send_offers_and_only_participants_can_read_them(): void
    {
        $other = User::create(['name' => 'O', 'email' => 'o@example.com', 'password' => 'password', 'role' => 'student']);
        $stranger = User::create(['name' => 'M', 'email' => 'm@example.com', 'password' => 'password', 'role' => 'mentor']);
        $stranger->forceFill(['provider_plan_active' => true])->save();
        $url = "/api/v1/conversations/{$this->conversation->id}/offers";

        $this->as($this->student)->postJson($url, $this->bookingPayload())->assertForbidden();
        $this->as($other)->postJson($url, $this->bookingPayload())->assertForbidden();
        $this->as($stranger)->postJson($url, ['kind' => 'payment', 'amount_cents' => 5000])->assertForbidden();
        $this->as($other)->getJson($url)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->postJson($url, ['kind' => 'payment', 'amount_cents' => 5000])->assertUnauthorized();

        $this->as($this->provider)->postJson($url, ['kind' => 'payment', 'amount_cents' => 5000])->assertCreated();
        $this->as($this->student)->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(0, ChatOffer::where('created_by', $other->id)->count());
    }

    public function test_a_provider_who_is_not_active_cannot_send_offers(): void
    {
        $this->provider->forceFill(['provider_plan_active' => false])->save();
        $this->as($this->provider)->postJson("/api/v1/conversations/{$this->conversation->id}/offers", ['kind' => 'payment', 'amount_cents' => 100])->assertStatus(403);
    }

    public function test_a_booking_offer_needs_real_available_slots_and_the_providers_own_price(): void
    {
        $url = "/api/v1/conversations/{$this->conversation->id}/offers";

        // a slot nobody offered in the availability rules (03:00) and one in the past are refused
        $this->as($this->provider)->postJson($url, $this->bookingPayload(['slots' => [now()->addDays(2)->format('Y-m-d').' 03:00']]))->assertStatus(422);
        $this->as($this->provider)->postJson($url, $this->bookingPayload(['slots' => [now()->subDay()->format('Y-m-d').' 10:00']]))->assertStatus(422);
        $this->as($this->provider)->postJson($url, $this->bookingPayload(['slots' => []]))->assertStatus(422);
        // text that is not a date at all is a validation error, never a server error
        foreach (['not-a-slot', '2026-13-45 99:99', '<script>'] as $junk) {
            $this->as($this->provider)->postJson($url, $this->bookingPayload(['slots' => [$junk]]))->assertStatus(422);
        }

        $r = $this->as($this->provider)->postJson($url, $this->bookingPayload())->assertCreated();
        $this->assertSame('pending', $r->json('data.status'));
        $this->assertSame(2000, $r->json('data.amount_cents'), 'the existing zoom price, not a number the provider typed');
        $this->assertNull($r->json('data.currency'));
        $this->assertSame(2, count($r->json('data.slots')));
        $this->assertFalse($r->json('data.payment_processed'));

        // the offer card is a message of the thread for both sides
        $thread = $this->as($this->student)->getJson("/api/v1/conversations/{$this->conversation->id}")->assertOk()->json('data.messages');
        $this->assertSame('booking', collect($thread)->firstWhere('offer.kind', 'booking')['offer']['kind']);
    }

    public function test_accepting_a_booking_offer_books_the_chosen_slot_through_the_booking_system(): void
    {
        $slots = $this->realSlots(2);
        $offer = $this->as($this->provider)->postJson("/api/v1/conversations/{$this->conversation->id}/offers", $this->bookingPayload(['slots' => $slots]))->json('data');

        // a slot that was not offered is refused, and nobody but the student can answer
        $this->as($this->student)->postJson("/api/v1/offers/{$offer['id']}/accept", ['slot' => '2099-01-01 10:00'])->assertStatus(422);
        $this->as($this->student)->postJson("/api/v1/offers/{$offer['id']}/accept", [])->assertStatus(422);
        $this->as($this->provider)->postJson("/api/v1/offers/{$offer['id']}/accept", ['slot' => $slots[0]])->assertForbidden();

        $accepted = $this->as($this->student)->postJson("/api/v1/offers/{$offer['id']}/accept", ['slot' => $slots[1]])->assertOk();
        $this->assertSame('accepted', $accepted->json('data.status'));

        $session = MentorSession::where('student_id', $this->student->id)->firstOrFail();
        $this->assertSame($session->id, $accepted->json('data.session_id'));
        $this->assertSame('upcoming', $session->status, 'a booking the provider offered needs no second approval');
        $this->assertSame(2000, $session->price_cents);
        $this->assertSame(60, $session->duration_minutes);
        $this->assertNull($session->meeting_url, 'no meeting link is ever invented');
        $this->assertSame(1, MentorSession::count());

        // accepting again is idempotent: no second booking
        $this->as($this->student)->postJson("/api/v1/offers/{$offer['id']}/accept", ['slot' => $slots[1]])->assertOk();
        $this->assertSame(1, MentorSession::count());

        // the slot is taken now: a second offer containing it can no longer be created
        $this->as($this->provider)->postJson("/api/v1/conversations/{$this->conversation->id}/offers", $this->bookingPayload(['slots' => [$slots[1]]]))->assertStatus(422);

        $actions = ChatOfferEvent::where('chat_offer_id', $offer['id'])->pluck('action')->all();
        $this->assertSame(['created', 'accepted'], $actions);
    }

    public function test_the_slot_is_double_booking_protected_when_someone_else_takes_it_first(): void
    {
        $slots = $this->realSlots(1);
        $offer = $this->as($this->provider)->postJson("/api/v1/conversations/{$this->conversation->id}/offers", $this->bookingPayload(['slots' => $slots]))->json('data');

        // another student books that very slot through the normal screen
        $rival = User::create(['name' => 'Rival', 'email' => 'r@example.com', 'password' => 'password', 'role' => 'student']);
        [$date, $time] = explode(' ', $slots[0]);
        $this->as($rival)->postJson('/api/v1/sessions', ['mentor' => $this->profile->slug, 'date' => $date, 'time' => $time, 'type' => 'zoom', 'duration_minutes' => 60])->assertCreated();

        $this->as($this->student)->postJson("/api/v1/offers/{$offer['id']}/accept", ['slot' => $slots[0]])->assertStatus(422);
        $this->assertSame('pending', ChatOffer::find($offer['id'])->status, 'a failed booking leaves the offer pending');
        $this->assertSame(1, MentorSession::count());
    }

    public function test_a_price_change_since_the_offer_requires_a_new_offer(): void
    {
        $slots = $this->realSlots(1);
        $offer = $this->as($this->provider)->postJson("/api/v1/conversations/{$this->conversation->id}/offers", $this->bookingPayload(['slots' => $slots]))->json('data');
        $this->profile->update(['zoom_price_cents' => 9900]);

        $this->as($this->student)->postJson("/api/v1/offers/{$offer['id']}/accept", ['slot' => $slots[0]])
            ->assertStatus(409)->assertJsonPath('code', 'OFFER_PRICE_CHANGED');
        $this->assertSame(0, MentorSession::count());
    }

    public function test_a_payment_request_is_never_paid_and_can_be_accepted_declined_cancelled_or_expire(): void
    {
        $url = "/api/v1/conversations/{$this->conversation->id}/offers";
        $this->as($this->provider)->postJson($url, ['kind' => 'payment', 'amount_cents' => 0])->assertStatus(422);
        $this->as($this->provider)->postJson($url, ['kind' => 'payment', 'amount_cents' => -5])->assertStatus(422);

        $a = $this->as($this->provider)->postJson($url, ['kind' => 'payment', 'amount_cents' => 12500, 'title' => 'Follow-up', 'description' => 'Two more weeks'])->assertCreated()->json('data');
        $this->assertSame(12500, $a['amount_cents']);
        $this->assertNull($a['currency']);
        $this->assertFalse($a['currency_confirmed']);

        $this->as($this->student)->postJson("/api/v1/offers/{$a['id']}/accept")->assertOk()->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.payment_processed', false);
        $this->assertSame(0, MentorSession::count());
        $this->assertSame(0, \App\Models\Order::count(), 'nothing is charged or recorded as an order');
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('chat_offers', 'paid_at'));

        $b = $this->as($this->provider)->postJson($url, ['kind' => 'payment', 'amount_cents' => 3000])->json('data');
        $this->as($this->student)->postJson("/api/v1/offers/{$b['id']}/decline")->assertOk()->assertJsonPath('data.status', 'declined');
        $this->as($this->student)->postJson("/api/v1/offers/{$b['id']}/accept")->assertStatus(409)->assertJsonPath('code', 'OFFER_NOT_PENDING');

        $c = $this->as($this->provider)->postJson($url, ['kind' => 'payment', 'amount_cents' => 4000])->json('data');
        $this->as($this->student)->postJson("/api/v1/offers/{$c['id']}/cancel")->assertForbidden();
        $this->as($this->provider)->postJson("/api/v1/offers/{$c['id']}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        // expiry: due offers expire the moment anyone looks at or answers them
        $d = $this->as($this->provider)->postJson($url, ['kind' => 'payment', 'amount_cents' => 5000])->json('data');
        Carbon::setTestNow(now()->addDays(8));
        $this->as($this->student)->getJson($url)->assertOk();
        $this->assertSame('expired', ChatOffer::find($d['id'])->status);
        $this->as($this->student)->postJson("/api/v1/offers/{$d['id']}/accept")->assertStatus(409);
        Carbon::setTestNow();
    }

    public function test_the_conversation_is_never_blocked_by_an_open_payment_request(): void
    {
        $this->as($this->provider)->postJson("/api/v1/conversations/{$this->conversation->id}/offers", ['kind' => 'payment', 'amount_cents' => 5000])->assertCreated();

        $this->as($this->student)->postJson("/api/v1/conversations/{$this->conversation->id}/messages", ['body' => 'Thanks, one question first'])->assertCreated();
        $this->as($this->provider)->postJson("/api/v1/conversations/{$this->conversation->id}/messages", ['body' => 'Of course'])->assertCreated();
    }

    public function test_idempotency_and_the_open_offer_cap(): void
    {
        $url = "/api/v1/conversations/{$this->conversation->id}/offers";
        $payload = ['kind' => 'payment', 'amount_cents' => 5000];

        $first = $this->as($this->provider)->withHeaders(['Idempotency-Key' => 'abc-1'])->postJson($url, $payload)->assertCreated()->json('data.id');
        $again = $this->as($this->provider)->withHeaders(['Idempotency-Key' => 'abc-1'])->postJson($url, $payload)->assertOk()->json('data.id');
        $this->assertSame($first, $again);
        $this->assertSame(1, ChatOffer::count());
        $this->assertSame(1, \App\Models\ConversationMessage::whereNotNull('chat_offer_id')->count(), 'one card in the thread');

        $this->flushHeaders(); // withHeaders() sticks to later requests in the same test
        $this->as($this->provider)->postJson($url, $payload)->assertCreated();
        $this->as($this->provider)->postJson($url, $payload)->assertCreated();
        $this->as($this->provider)->postJson($url, $payload)->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_OPEN_OFFERS');
    }

    public function test_notifications_audit_history_and_a_deactivated_account(): void
    {
        $url = "/api/v1/conversations/{$this->conversation->id}/offers";
        $offer = $this->as($this->provider)->postJson($url, ['kind' => 'payment', 'amount_cents' => 5000])->json('data');

        $this->assertSame(1, AppNotification::where('user_id', $this->student->id)->where('type', 'offer.payment')->count());
        $this->as($this->student)->postJson("/api/v1/offers/{$offer['id']}/decline")->assertOk();
        $this->assertSame(1, AppNotification::where('user_id', $this->provider->id)->where('type', 'offer.declined')->count());

        $history = $this->as($this->student)->getJson("/api/v1/offers/{$offer['id']}/history")->assertOk()->json('data');
        $this->assertSame(['created', 'declined'], array_column($history, 'action'));
        $this->assertSame(['pending', 'declined'], [$history[1]['from_status'], $history[1]['to_status']]);
        $stranger = User::create(['name' => 'X', 'email' => 'x@example.com', 'password' => 'password', 'role' => 'student']);
        $this->as($stranger)->getJson("/api/v1/offers/{$offer['id']}/history")->assertForbidden();

        $this->student->forceFill(['status' => 'deactivated'])->save();
        $this->as($this->provider)->postJson($url, ['kind' => 'payment', 'amount_cents' => 100])->assertForbidden();
    }

    public function test_the_providers_slot_list_is_real_availability_and_provider_only(): void
    {
        $url = "/api/v1/conversations/{$this->conversation->id}/offer-slots";
        $this->as($this->student)->getJson($url)->assertForbidden();

        $r = $this->as($this->provider)->getJson($url)->assertOk();
        $this->assertSame('Asia/Jerusalem', $r->json('data.timezone'));
        $this->assertNotEmpty($r->json('data.days'));
        $this->assertSame(2000, $r->json('data.prices.zoom'));
    }

    public function test_a_payment_offer_freezes_its_price_breakdown_and_later_setting_changes_do_not_alter_it(): void
    {
        $url = "/api/v1/conversations/{$this->conversation->id}/offers";
        $r = $this->as($this->provider)->postJson($url, ['kind' => 'payment', 'amount_cents' => 11800, 'currency' => 'ILS'])->assertCreated();
        $id = $r->json('data.id') ?? $r->json('data.offer.id') ?? \App\Models\ChatOffer::query()->latest('id')->value('id');
        $frozen = \App\Models\ChatOffer::findOrFail($id)->pricing_snapshot;
        $this->assertSame(1800, $frozen['vat_minor']);
        $this->assertSame('inclusive', $frozen['snapshot']['vat_mode']);

        $admin = User::create(['name' => 'Ad', 'email' => 'ad@example.com', 'password' => 'password', 'role' => 'admin']);
        $this->as($admin)->putJson('/api/v1/admin/settings/payments.vat_rate_percent', ['value' => 10, 'confirm' => true])->assertOk();
        $this->assertSame(1000, config('billing.vat_rate_bps'));
        $this->assertSame(1800, \App\Models\ChatOffer::findOrFail($id)->pricing_snapshot['vat_minor'], 'an existing offer must keep its original calculation');
    }
}
