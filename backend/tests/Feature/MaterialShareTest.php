<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MaterialShareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function student(string $username): User
    {
        $u = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $u->forceFill(['username' => $username, 'username_lower' => $username])->save();

        return $u;
    }

    private function summaryOf(User $u): Summary
    {
        $c = Course::create(['user_id' => $u->id, 'name' => 'C']);
        $l = Lecture::create(['user_id' => $u->id, 'course_id' => $c->id, 'title' => 'L', 'lecture_no' => 1, 'language' => 'en', 'audio_path' => 'x', 'audio_mime' => 'a/b', 'audio_size' => 1, 'status' => 'ready']);

        return Summary::create(['lecture_id' => $l->id, 'title' => 'Secret notes', 'content_markdown' => 'm', 'content_html' => '<p>m</p>', 'transcript' => 't', 'language' => 'en', 'tokens_used' => 1, 'model' => 'x']);
    }

    public function test_share_waits_for_acceptance_then_recipient_can_view_read_only(): void
    {
        $owner = $this->student('owner1');
        $rcpt = $this->student('rcpt1');
        $sum = $this->summaryOf($owner);

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/shares', ['username' => 'RCPT1', 'item_type' => 'summary', 'item_id' => $sum->id])->assertCreated()->assertJsonPath('data.status', 'pending');

        Sanctum::actingAs($rcpt);
        $this->getJson('/api/v1/shares/received')->assertJsonCount(0, 'data'); // not visible before accepting
        $conv = $this->getJson('/api/v1/peer/conversations?box=requests')->json('data.0.id');
        $this->postJson("/api/v1/peer/conversations/$conv/accept")->assertOk();

        $list = $this->getJson('/api/v1/shares/received')->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame('Secret notes', $list['title']);
        $view = $this->getJson('/api/v1/shares/received/'.$list['id'])->assertOk();
        $view->assertJsonPath('data.read_only', true);
        $this->assertNotNull(\App\Models\AppNotification::where('user_id', $rcpt->id)->where('type', 'share.received')->first());

        // Owner revokes: access ends.
        Sanctum::actingAs($owner);
        $this->deleteJson('/api/v1/shares/'.$list['id'])->assertOk();
        Sanctum::actingAs($rcpt);
        $this->getJson('/api/v1/shares/received/'.$list['id'])->assertNotFound();
    }

    public function test_cannot_share_someone_elses_summary_or_view_without_a_share(): void
    {
        $owner = $this->student('owner1');
        $other = $this->student('other1');
        $stranger = $this->student('stranger1');
        $sum = $this->summaryOf($owner);

        Sanctum::actingAs($other);
        $this->postJson('/api/v1/shares', ['username' => 'stranger1', 'item_type' => 'summary', 'item_id' => $sum->id])->assertNotFound();

        Sanctum::actingAs($stranger);
        $this->getJson('/api/v1/shares/received/1')->assertNotFound();
        $this->getJson('/api/v1/summaries/'.$sum->id)->assertStatus(404);
    }

    public function test_blocked_recipient_gets_nothing_and_sender_is_not_told(): void
    {
        $owner = $this->student('owner1');
        $rcpt = $this->student('rcpt1');
        \App\Models\UserBlock::create(['blocker_id' => $rcpt->id, 'blocked_id' => $owner->id]);
        $sum = $this->summaryOf($owner);
        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/shares', ['username' => 'rcpt1', 'item_type' => 'summary', 'item_id' => $sum->id])->assertStatus(202);
        $this->assertSame(0, \App\Models\MaterialShare::count());
    }
}
