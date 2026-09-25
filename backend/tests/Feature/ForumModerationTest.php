<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\ForumReply;
use App\Models\ForumReport;
use App\Models\ForumThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Forum listing (pagination + sorting) and the report moderation flow:
 * hide / delete / ban, author notifications and admin gating.
 */
class ForumModerationTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email, string $role = 'student'): User
    {
        return User::create([
            'name' => ucfirst(explode('@', $email)[0]),
            'email' => $email,
            'password' => 'password',
            'role' => $role,
        ]);
    }

    /** `created_at` is not fillable on the forum models, so timestamps are forced after creation. */
    private function makeThread(User $author, string $title, array $attrs = []): ForumThread
    {
        $createdAt = $attrs['created_at'] ?? null;
        unset($attrs['created_at']);

        $thread = ForumThread::create(['user_id' => $author->id, 'title' => $title, 'category' => 'study-tips', ...$attrs]);
        if ($createdAt) {
            $thread->forceFill(['created_at' => $createdAt])->save();
        }

        return $thread;
    }

    private function makeReply(ForumThread $thread, User $author, string $body, $createdAt = null): ForumReply
    {
        $reply = ForumReply::create(['thread_id' => $thread->id, 'user_id' => $author->id, 'body' => $body]);
        if ($createdAt) {
            $reply->forceFill(['created_at' => $createdAt])->save();
        }

        return $reply;
    }

    private function makeReport(User $reporter, string $type, int $id, string $title = 'Reported'): ForumReport
    {
        return ForumReport::create([
            'user_id' => $reporter->id,
            'target_type' => $type,
            'target_id' => $id,
            'target_title' => $title,
            'reason' => 'spam',
        ]);
    }

    public function test_index_is_paginated_with_pinned_threads_first_and_clamped_bounds(): void
    {
        $author = $this->makeUser('author@example.com');
        foreach (range(1, 25) as $i) {
            $this->makeThread($author, "Thread {$i}", ['created_at' => now()->subMinutes(100 - $i)]);
        }
        $pinned = $this->makeThread($author, 'Pinned one', ['pinned' => true, 'created_at' => now()->subDays(3)]);
        $this->makeThread($author, 'Hidden one', ['status' => 'hidden']);

        $page1 = $this->actingAs($author)->getJson('/api/v1/forum/threads')
            ->assertOk()
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('total', 26)
            ->assertJsonPath('per_page', 20)
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('data.0.id', $pinned->id)
            ->assertJsonPath('data.1.title', 'Thread 25');

        $this->assertNotContains('Hidden one', array_column($page1->json('data'), 'title'));

        $this->actingAs($author)->getJson('/api/v1/forum/threads?page=2')
            ->assertOk()
            ->assertJsonPath('current_page', 2)
            ->assertJsonCount(6, 'data')
            ->assertJsonPath('data.5.title', 'Thread 1');

        // Beyond the last page: empty but well-formed.
        $this->actingAs($author)->getJson('/api/v1/forum/threads?page=9')
            ->assertOk()
            ->assertJsonPath('current_page', 9)
            ->assertJsonPath('last_page', 2)
            ->assertJsonCount(0, 'data');

        // per_page is capped at 50 and floored at 1; page floors at 1.
        $this->actingAs($author)->getJson('/api/v1/forum/threads?per_page=500&page=0')
            ->assertOk()
            ->assertJsonPath('per_page', 50)
            ->assertJsonPath('current_page', 1)
            ->assertJsonCount(26, 'data');

        $this->actingAs($author)->getJson('/api/v1/forum/threads?per_page=5&category=qa&q=nothing')
            ->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonPath('last_page', 1);
    }

    public function test_sort_active_orders_by_latest_reply_then_reply_count(): void
    {
        $author = $this->makeUser('author@example.com');
        $other = $this->makeUser('other@example.com');

        $quiet = $this->makeThread($author, 'Newest but quiet', ['created_at' => now()->subDays(3)]);
        $busy = $this->makeThread($author, 'Old and busy', ['created_at' => now()->subDays(5)]);
        $recent = $this->makeThread($author, 'Old with a fresh reply', ['created_at' => now()->subDays(4)]);

        foreach (range(1, 3) as $i) {
            $this->makeReply($busy, $other, "r{$i}", now()->subDays(2));
        }
        $this->makeReply($recent, $other, 'fresh', now()->subMinutes(5));

        $this->actingAs($author)->getJson('/api/v1/forum/threads?sort=active')
            ->assertOk()
            ->assertJsonPath('sort', 'active')
            ->assertJsonPath('data.0.id', $recent->id)
            ->assertJsonPath('data.1.id', $busy->id)
            ->assertJsonPath('data.2.id', $quiet->id)
            ->assertJsonPath('data.1.replies_count', 3);

        $this->actingAs($author)->getJson('/api/v1/forum/threads')
            ->assertOk()
            ->assertJsonPath('sort', 'latest')
            ->assertJsonPath('data.0.id', $quiet->id);
    }

    public function test_hiding_a_reported_thread_removes_it_for_others_and_notifies_the_author(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $author = $this->makeUser('author@example.com');
        $reporter = $this->makeUser('reporter@example.com');
        $thread = $this->makeThread($author, 'Buy my notes');
        $report = $this->makeReport($reporter, 'thread', $thread->id, $thread->title);

        $this->actingAs($admin)->putJson("/api/v1/admin/forum/reports/{$report->id}", ['status' => 'reviewed', 'action' => 'hide'])
            ->assertOk()
            ->assertJsonPath('data.id', $report->id)
            ->assertJsonPath('data.status', 'reviewed')
            ->assertJsonPath('data.action', 'hide');

        $this->assertSame('hidden', $thread->fresh()->status);
        $this->assertSame('hide', $report->fresh()->action);

        $this->actingAs($reporter)->getJson('/api/v1/forum/threads')->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($reporter)->getJson("/api/v1/forum/threads/{$thread->id}")->assertNotFound();

        $notification = AppNotification::where('user_id', $author->id)->first();
        $this->assertNotNull($notification);
        $this->assertSame('forum.hidden', $notification->type);
        $this->assertStringContainsString('Buy my notes', $notification->body);
        $this->assertSame('hide', $notification->data['action']);
        $this->assertSame(0, AppNotification::where('user_id', $reporter->id)->count());
        $this->assertSame('active', $author->fresh()->status);

        $this->actingAs($admin)->getJson('/api/v1/admin/forum/reports')
            ->assertOk()
            ->assertJsonPath('data.0.action', 'hide');
    }

    public function test_deleting_reported_content_removes_it_and_notifies_the_author(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $author = $this->makeUser('author@example.com');
        $reporter = $this->makeUser('reporter@example.com');
        $thread = $this->makeThread($author, 'Spam thread');
        $report = $this->makeReport($reporter, 'thread', $thread->id, $thread->title);

        $this->actingAs($admin)->putJson("/api/v1/admin/forum/reports/{$report->id}", ['status' => 'reviewed', 'action' => 'delete'])
            ->assertOk()
            ->assertJsonPath('data.action', 'delete');

        $this->assertDatabaseMissing('forum_threads', ['id' => $thread->id]);
        $this->assertSame('forum.removed', AppNotification::where('user_id', $author->id)->value('type'));

        // A reply has no hidden state: "hide" removes it and the report records what happened.
        $keeper = $this->makeThread($reporter, 'Keeper');
        $reply = $this->makeReply($keeper, $author, 'rude');
        $replyReport = $this->makeReport($reporter, 'reply', $reply->id, 'Reply on "Keeper"');

        $this->actingAs($admin)->putJson("/api/v1/admin/forum/reports/{$replyReport->id}", ['status' => 'reviewed', 'action' => 'hide'])
            ->assertOk()
            ->assertJsonPath('data.action', 'delete');

        $this->assertDatabaseMissing('forum_replies', ['id' => $reply->id]);
        $this->assertSame('published', $keeper->fresh()->status);
        $this->assertSame(2, AppNotification::where('user_id', $author->id)->count());
    }

    public function test_ban_suspends_the_author_hides_the_content_and_notifies_them(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $author = $this->makeUser('author@example.com');
        $reporter = $this->makeUser('reporter@example.com');
        $thread = $this->makeThread($author, 'Hateful post');
        $report = $this->makeReport($reporter, 'thread', $thread->id, $thread->title);

        $this->actingAs($admin)->putJson("/api/v1/admin/forum/reports/{$report->id}", ['status' => 'reviewed', 'action' => 'ban'])
            ->assertOk()
            ->assertJsonPath('data.action', 'ban')
            ->assertJsonPath('data.status', 'reviewed');

        $this->assertSame('suspended', $author->fresh()->status);
        $this->assertSame('hidden', $thread->fresh()->status);
        $this->assertSame('active', $reporter->fresh()->status);

        $notification = AppNotification::where('user_id', $author->id)->first();
        $this->assertSame('forum.banned', $notification->type);
        $this->assertStringContainsString('suspended', $notification->body);
        $this->assertSame(0, AppNotification::where('user_id', $reporter->id)->count());

        // Suspended users can no longer sign in.
        $this->postJson('/api/v1/auth/login', ['email' => 'author@example.com', 'password' => 'password'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'ACCOUNT_SUSPENDED');
    }

    public function test_ban_refuses_to_suspend_an_admin(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $reporter = $this->makeUser('reporter@example.com');
        $thread = $this->makeThread($admin, 'Admin post');
        $report = $this->makeReport($reporter, 'thread', $thread->id);

        $this->actingAs($admin)->putJson("/api/v1/admin/forum/reports/{$report->id}", ['status' => 'reviewed', 'action' => 'ban'])
            ->assertStatus(422);

        $this->assertSame('active', $admin->fresh()->status);
        $this->assertSame('published', $thread->fresh()->status);
    }

    public function test_non_admins_cannot_resolve_reports_and_bad_actions_are_rejected(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $student = $this->makeUser('student@example.com');
        $thread = $this->makeThread($student, 'Post');
        $report = $this->makeReport($student, 'thread', $thread->id);

        $this->actingAs($student)->putJson("/api/v1/admin/forum/reports/{$report->id}", ['status' => 'reviewed', 'action' => 'delete'])
            ->assertForbidden();
        $this->assertSame('open', $report->fresh()->status);
        $this->assertDatabaseHas('forum_threads', ['id' => $thread->id]);

        $this->actingAs($admin)->putJson("/api/v1/admin/forum/reports/{$report->id}", ['status' => 'reviewed', 'action' => 'nuke'])
            ->assertStatus(422);
    }
}
