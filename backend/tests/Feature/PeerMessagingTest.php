<?php

namespace Tests\Feature;

use App\Models\ForumThread;
use App\Models\PeerConversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PeerMessagingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function student(string $username): User
    {
        $u = User::factory()->create(['role' => 'student', 'status' => 'active', 'name' => ucfirst($username).' Real']);
        $u->forceFill(['username' => $username, 'username_lower' => strtolower($username)])->save();

        return $u;
    }

    private function request(User $from, string $toUsername, string $body = 'hi'): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($from);

        return $this->postJson('/api/v1/peer/conversations', ['username' => $toUsername, 'body' => $body]);
    }

    public function test_first_message_lands_in_requests_not_inbox_and_accept_opens_chat(): void
    {
        $a = $this->student('alice');
        $b = $this->student('bobby');
        $id = $this->request($a, 'bobby')->assertCreated()->json('data.id');

        // Sender cannot send more before acceptance.
        Sanctum::actingAs($a);
        $this->postJson("/api/v1/peer/conversations/$id/messages", ['body' => 'again'])->assertForbidden();

        Sanctum::actingAs($b);
        $this->getJson('/api/v1/peer/conversations?box=inbox')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/peer/conversations?box=requests')->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/peer/conversations/$id/accept")->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->getJson('/api/v1/peer/conversations?box=inbox')->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/peer/conversations/$id/messages", ['body' => 'yo'])->assertCreated();

        Sanctum::actingAs($a);
        $this->postJson("/api/v1/peer/conversations/$id/messages", ['body' => 'now ok'])->assertCreated();
    }

    public function test_decline_and_block_are_silent_and_stop_the_sender(): void
    {
        $a = $this->student('alice');
        $b = $this->student('bobby');
        $id = $this->request($a, 'bobby')->json('data.id');
        Sanctum::actingAs($b);
        $this->postJson("/api/v1/peer/conversations/$id/decline")->assertOk();

        Sanctum::actingAs($a);
        $this->getJson("/api/v1/peer/conversations/$id")->assertJsonPath('data.status', 'pending'); // not told
        $this->postJson("/api/v1/peer/conversations/$id/messages", ['body' => 'x'])->assertForbidden();
        $this->request($a, 'bobby', 'retry')->assertOk(); // no second request stored
        $this->assertSame(1, PeerConversation::count());

        // Block: blocked user can no longer find or message the blocker.
        $c = $this->student('carol');
        $id2 = $this->request($c, 'bobby')->json('data.id');
        Sanctum::actingAs($b);
        $this->postJson("/api/v1/peer/conversations/$id2/block")->assertOk();
        Sanctum::actingAs($c);
        $this->getJson('/api/v1/users/by-username/bobby')->assertNotFound();
        $this->request($c, 'bobby')->assertOk();
        $this->assertSame(2, PeerConversation::count());
    }

    public function test_requests_off_blocked_and_unknown_do_not_deliver_or_leak(): void
    {
        $a = $this->student('alice');
        $b = $this->student('bobby');
        $b->forceFill(['accept_message_requests' => false])->save();
        $this->request($a, 'bobby')->assertStatus(202)->assertJsonPath('data.status', 'pending');
        $this->assertSame(0, PeerConversation::count());
        $this->request($a, 'nobody_here')->assertNotFound();
    }

    public function test_only_students_and_not_self(): void
    {
        $a = $this->student('alice');
        $prov = User::factory()->create(['role' => 'mentor', 'status' => 'active']);
        $prov->forceFill(['username' => 'provider1', 'username_lower' => 'provider1'])->save();
        $this->request($a, 'provider1')->assertStatus(202);
        $this->assertSame(0, PeerConversation::count());
        $this->request($a, 'alice')->assertNotFound();
        Sanctum::actingAs($prov);
        $this->getJson('/api/v1/peer/conversations')->assertForbidden();
    }

    public function test_third_party_cannot_read_or_act(): void
    {
        $a = $this->student('alice');
        $b = $this->student('bobby');
        $x = $this->student('xavier');
        $id = $this->request($a, 'bobby')->json('data.id');
        Sanctum::actingAs($x);
        $this->getJson("/api/v1/peer/conversations/$id")->assertNotFound();
        $this->postJson("/api/v1/peer/conversations/$id/accept")->assertNotFound();
        Sanctum::actingAs($a);
        $this->postJson("/api/v1/peer/conversations/$id/accept")->assertForbidden(); // initiator cannot accept own request
    }

    public function test_anonymous_author_identity_hidden_until_explicit_reveal(): void
    {
        $author = $this->student('secretauthor');
        $reader = $this->student('curious');
        // Simulate an anonymous post/comment (C-4 will set this when the column exists).
        $thread = ForumThread::create(['user_id' => $author->id, 'title' => 'T', 'body' => 'b']);
        Sanctum::actingAs($reader);
        $res = $this->postJson('/api/v1/peer/conversations', ['forum_thread_id' => $thread->id, 'body' => 'hello'])->assertCreated();
        $id = $res->json('data.id');
        PeerConversation::whereKey($id)->update(['recipient_anonymous' => true]);

        Sanctum::actingAs($author);
        $this->postJson("/api/v1/peer/conversations/$id/accept")->assertOk();

        Sanctum::actingAs($reader);
        $json = $this->getJson("/api/v1/peer/conversations/$id")->assertOk();
        $json->assertJsonPath('data.counterpart.anonymous', true);
        $raw = $json->getContent();
        foreach ([$author->name, 'secretauthor', $author->email, '"id":'.$author->id.',"name"'] as $leak) {
            $this->assertStringNotContainsString($leak, $raw);
        }
        $this->getJson('/api/v1/peer/conversations?box=inbox')->assertJsonPath('data.0.counterpart.anonymous', true);
        // Reader cannot reveal for the author.
        $this->postJson("/api/v1/peer/conversations/$id/reveal")->assertForbidden();

        // The notification sent to the reader must not name the author.
        Sanctum::actingAs($author);
        $this->postJson("/api/v1/peer/conversations/$id/messages", ['body' => 'hi from author'])->assertCreated();
        $n = \App\Models\AppNotification::where('user_id', $reader->id)->where('type', 'peer.message')->first();
        $this->assertNull($n->actor_id);

        $this->postJson("/api/v1/peer/conversations/$id/reveal")->assertOk();
        Sanctum::actingAs($reader);
        $this->getJson("/api/v1/peer/conversations/$id")->assertJsonPath('data.counterpart.username', 'secretauthor');
    }
}
