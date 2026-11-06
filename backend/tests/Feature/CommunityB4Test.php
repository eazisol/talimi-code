<?php

namespace Tests\Feature;

use App\Models\ForumReply;
use App\Models\ForumReport;
use App\Models\ForumThread;
use App\Models\MentorProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Batch 4 / agent E: community reports, edit own thread, mentor badge, moderation guards. */
class CommunityB4Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Cache::flush();
    }

    private function makeUser(string $email, string $role = 'student'): User
    {
        return User::create([
            'name' => ucfirst(explode('@', $email)[0]),
            'email' => $email,
            'password' => 'password',
            'role' => $role,
        ]);
    }

    private function thread(User $u, string $title = 'Hello', array $attrs = []): ForumThread
    {
        return ForumThread::create(['user_id' => $u->id, 'title' => $title, 'category' => 'qa', ...$attrs]);
    }

    private function mentor(string $email, string $status): User
    {
        $u = $this->makeUser($email, 'mentor');
        MentorProfile::create([
            'user_id' => $u->id,
            'slug' => 'm-'.$u->id,
            'profession' => 'Tutor',
            'field' => 'Biology',
            'verification_status' => $status,
        ]);

        return $u;
    }

    public function test_group_post_report_is_persisted_and_visible_to_admin(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $student = $this->makeUser('s@example.com');

        $this->actingAs($student)->postJson('/api/v1/forum/reports', [
            'target_type' => 'post',
            'target_ref' => 'biology-tau:p1',
            'target_title' => 'Posted the lab notes',
            'reason' => 'spam',
        ])->assertCreated();

        $this->assertDatabaseHas('forum_reports', ['target_type' => 'post', 'target_ref' => 'biology-tau:p1', 'target_id' => 0, 'status' => 'open']);

        $this->actingAs($admin)->getJson('/api/v1/admin/forum/reports?type=post')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.target_ref', 'biology-tau:p1')
            ->assertJsonPath('data.0.target_type', 'post');
        $this->actingAs($admin)->getJson('/api/v1/admin/forum/reports?type=thread')->assertJsonPath('total', 0);

        // Dismissing a group report works and needs no backend content.
        $id = ForumReport::first()->id;
        $this->actingAs($admin)->putJson("/api/v1/admin/forum/reports/{$id}", ['status' => 'dismissed'])
            ->assertOk()->assertJsonPath('data.status', 'dismissed');
        $this->actingAs($admin)->putJson("/api/v1/admin/forum/reports/{$id}", ['status' => 'reviewed', 'action' => 'delete'])
            ->assertStatus(409);
    }

    public function test_report_validation_and_target_checks(): void
    {
        $student = $this->makeUser('s@example.com');
        $other = $this->makeUser('o@example.com');
        $hidden = $this->thread($other, 'Hidden', ['status' => 'hidden']);

        $post = fn (array $d) => $this->actingAs($student)->postJson('/api/v1/forum/reports', $d + ['reason' => 'spam']);

        $post(['target_type' => 'group'])->assertStatus(422);
        $post(['target_type' => 'group', 'target_ref' => 'bad ref!'])->assertStatus(422);
        $post(['target_type' => 'thread', 'target_id' => 9999])->assertNotFound();
        $post(['target_type' => 'thread', 'target_id' => $hidden->id])->assertNotFound();
        $post(['target_type' => 'reply', 'target_id' => 9999])->assertNotFound();
        \Illuminate\Support\Facades\Cache::flush();
        $post(['target_type' => 'nope', 'target_id' => 1])->assertStatus(422);
        $this->actingAs($student)->postJson('/api/v1/forum/reports', ['target_type' => 'group', 'target_ref' => 'x', 'reason' => 'weird'])->assertStatus(422);
        $this->assertSame(0, ForumReport::count());

        auth()->forgetGuards();
        $this->postJson('/api/v1/forum/reports', ['target_type' => 'group', 'target_ref' => 'x', 'reason' => 'spam'])->assertUnauthorized();
    }

    public function test_duplicate_open_report_by_same_user_is_refused_but_other_users_can_report(): void
    {
        $a = $this->makeUser('a@example.com');
        $b = $this->makeUser('b@example.com');
        $t = $this->thread($a);
        $body = ['target_type' => 'thread', 'target_id' => $t->id, 'reason' => 'spam'];

        $this->actingAs($b)->postJson('/api/v1/forum/reports', $body)->assertCreated();
        $this->actingAs($b)->postJson('/api/v1/forum/reports', $body)->assertStatus(422);
        $this->actingAs($this->makeUser('c@example.com'))->postJson('/api/v1/forum/reports', $body)->assertCreated();
        $this->assertSame(2, ForumReport::count());
        $this->assertSame('Hello', ForumReport::first()->target_title);
    }

    public function test_report_endpoint_is_rate_limited(): void
    {
        $b = $this->makeUser('b@example.com');
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($b)->postJson('/api/v1/forum/reports', ['target_type' => 'group', 'target_ref' => "g{$i}", 'reason' => 'spam'])->assertCreated();
        }
        $this->actingAs($b)->postJson('/api/v1/forum/reports', ['target_type' => 'group', 'target_ref' => 'g11', 'reason' => 'spam'])->assertStatus(429);
    }

    public function test_resolving_with_removal_closes_sibling_reports_and_blocks_double_handling(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $author = $this->makeUser('a@example.com');
        $t = $this->thread($author);
        $r1 = ForumReport::create(['user_id' => $this->makeUser('r1@example.com')->id, 'target_type' => 'thread', 'target_id' => $t->id, 'reason' => 'spam']);
        $r2 = ForumReport::create(['user_id' => $this->makeUser('r2@example.com')->id, 'target_type' => 'thread', 'target_id' => $t->id, 'reason' => 'hate']);

        $this->actingAs($admin)->putJson("/api/v1/admin/forum/reports/{$r1->id}", ['status' => 'reviewed', 'action' => 'hide'])->assertOk();
        $this->assertSame('reviewed', $r2->fresh()->status);
        $this->assertSame('hide', $r2->fresh()->action);

        $this->actingAs($admin)->putJson("/api/v1/admin/forum/reports/{$r2->id}", ['status' => 'dismissed'])->assertStatus(409);
        $this->assertSame('reviewed', $r2->fresh()->status);

        $this->actingAs($admin)->getJson('/api/v1/admin/forum/reports?status=open')->assertJsonPath('total', 0);
    }

    public function test_admin_queue_is_admin_only_and_paginated(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $student = $this->makeUser('s@example.com');
        foreach (range(1, 5) as $i) {
            ForumReport::create(['user_id' => $student->id, 'target_type' => 'group', 'target_id' => 0, 'target_ref' => "g{$i}", 'reason' => 'spam']);
        }

        $this->actingAs($student)->getJson('/api/v1/admin/forum/reports')->assertForbidden();
        $this->actingAs($student)->putJson('/api/v1/admin/forum/reports/1', ['status' => 'dismissed'])->assertForbidden();
        $this->actingAs($admin)->getJson('/api/v1/admin/forum/reports?per_page=2&page=3')
            ->assertOk()->assertJsonPath('last_page', 3)->assertJsonCount(1, 'data')->assertJsonPath('total', 5);
    }

    public function test_only_the_author_can_edit_a_thread_and_validation_applies(): void
    {
        $a = $this->makeUser('a@example.com');
        $b = $this->makeUser('b@example.com');
        $admin = $this->makeUser('admin@example.com', 'admin');
        $t = $this->thread($a, 'Old');

        $this->actingAs($a)->putJson("/api/v1/forum/threads/{$t->id}", ['title' => 'New', 'body' => 'edited', 'category' => 'resources'])
            ->assertOk()->assertJsonPath('thread.title', 'New')->assertJsonPath('thread.category', 'resources');
        $this->assertSame('New', $t->fresh()->title);

        $this->actingAs($b)->putJson("/api/v1/forum/threads/{$t->id}", ['title' => 'Hijack'])->assertForbidden();
        $this->actingAs($admin)->putJson("/api/v1/forum/threads/{$t->id}", ['title' => 'Hijack'])->assertForbidden();
        $this->actingAs($a)->putJson("/api/v1/forum/threads/{$t->id}", ['title' => ''])->assertStatus(422);
        $this->actingAs($a)->putJson("/api/v1/forum/threads/{$t->id}", ['title' => str_repeat('x', 181)])->assertStatus(422);
        $this->actingAs($a)->putJson("/api/v1/forum/threads/{$t->id}", ['category' => 'bogus'])->assertStatus(422);
        $this->actingAs($a)->putJson('/api/v1/forum/threads/9999', ['title' => 'x'])->assertNotFound();
        $this->assertSame('New', $t->fresh()->title);

        $hidden = $this->thread($a, 'Hid', ['status' => 'hidden']);
        $this->actingAs($a)->putJson("/api/v1/forum/threads/{$hidden->id}", ['title' => 'Unhide?'])->assertNotFound();

        auth()->forgetGuards();
        $this->putJson("/api/v1/forum/threads/{$t->id}", ['title' => 'x'])->assertUnauthorized();
    }

    public function test_mentor_badge_flag_requires_an_approved_mentor_in_threads_and_replies(): void
    {
        $approved = $this->mentor('m1@example.com', 'approved');
        $pending = $this->mentor('m2@example.com', 'pending');
        $student = $this->makeUser('s@example.com');
        $t = $this->thread($approved, 'By approved');
        $this->thread($pending, 'By pending');
        ForumReply::create(['thread_id' => $t->id, 'user_id' => $pending->id, 'body' => 'r1']);
        ForumReply::create(['thread_id' => $t->id, 'user_id' => $student->id, 'body' => 'r2']);

        $list = $this->actingAs($student)->getJson('/api/v1/forum/threads')->assertOk()->json('data');
        $byTitle = collect($list)->keyBy('title');
        $this->assertTrue($byTitle['By approved']['author']['mentor_verified']);
        $this->assertSame('mentor', $byTitle['By approved']['author']['role']);
        $this->assertFalse($byTitle['By pending']['author']['mentor_verified']);

        $detail = $this->actingAs($student)->getJson("/api/v1/forum/threads/{$t->id}")->assertOk();
        $this->assertTrue($detail->json('thread.author.mentor_verified'));
        $this->assertFalse($detail->json('thread.replies.0.author.mentor_verified'));
        $this->assertFalse($detail->json('thread.replies.1.author.mentor_verified'));

        $reply = $this->actingAs($approved)->postJson("/api/v1/forum/threads/{$t->id}/replies", ['body' => 'hi'])->assertCreated();
        $this->assertTrue($reply->json('reply.author.mentor_verified'));
    }

    public function test_hidden_threads_are_invisible_and_reactions_are_one_per_user(): void
    {
        $a = $this->makeUser('a@example.com');
        $b = $this->makeUser('b@example.com');
        $t = $this->thread($a);
        $h = $this->thread($a, 'Hidden', ['status' => 'hidden']);

        $this->actingAs($b)->postJson("/api/v1/forum/threads/{$t->id}/reactions", ['type' => 'like'])->assertJsonPath('count', 1)->assertJsonPath('active', true);
        $this->actingAs($b)->postJson("/api/v1/forum/threads/{$t->id}/reactions", ['type' => 'like'])->assertJsonPath('count', 0)->assertJsonPath('active', false);
        $this->actingAs($b)->postJson("/api/v1/forum/threads/{$t->id}/reactions", ['type' => 'bogus'])->assertStatus(422);
        $this->actingAs($b)->postJson("/api/v1/forum/threads/{$h->id}/reactions", ['type' => 'like'])->assertNotFound();
        $this->actingAs($b)->postJson("/api/v1/forum/threads/{$h->id}/replies", ['body' => 'x'])->assertNotFound();
        $this->actingAs($b)->postJson("/api/v1/forum/threads/{$t->id}/replies", ['body' => ''])->assertStatus(422);
        $this->actingAs($b)->postJson("/api/v1/forum/threads/{$t->id}/replies", ['body' => str_repeat('a', 8001)])->assertStatus(422);
        $this->actingAs($b)->deleteJson("/api/v1/forum/threads/{$t->id}")->assertForbidden();
    }

    public function test_html_in_posts_is_stored_verbatim_for_client_side_escaping(): void
    {
        $a = $this->makeUser('a@example.com');
        $payload = '<script>alert(1)</script>';
        $this->actingAs($a)->postJson('/api/v1/forum/threads', ['title' => $payload, 'category' => 'qa', 'body' => $payload])
            ->assertCreated()->assertJsonPath('thread.title', $payload);
    }

    public function test_demo_seeder_is_idempotent_and_blocked_in_production(): void
    {
        $this->seed(\Database\Seeders\ForumDemoSeeder::class);
        $count = ForumThread::count();
        $this->assertGreaterThan(3, $count);
        $this->seed(\Database\Seeders\ForumDemoSeeder::class);
        $this->assertSame($count, ForumThread::count());

        $this->app['env'] = 'production';
        $this->expectException(\RuntimeException::class);
        (new \Database\Seeders\ForumDemoSeeder)->run();
    }
}
