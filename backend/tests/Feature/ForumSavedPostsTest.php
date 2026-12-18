<?php

namespace Tests\Feature;

use App\Models\ForumReaction;
use App\Models\ForumThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** PROVIDER-C-3 / STUDENT-C-2: saving works for every role and the "Saved" filter lists only the viewer's own saves, newest saved first. */
class ForumSavedPostsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email, string $role): User
    {
        return User::create(['name' => ucfirst($role), 'email' => $email, 'password' => 'password', 'role' => $role]);
    }

    private function thread(User $author, string $title): ForumThread
    {
        return ForumThread::create(['user_id' => $author->id, 'title' => $title, 'category' => 'study-tips', 'body' => 'x']);
    }

    public function test_provider_can_save_and_list_only_own_saved_posts_newest_saved_first(): void
    {
        $student = $this->user('s@example.test', 'student');
        $provider = $this->user('p@example.test', 'mentor');
        $a = $this->thread($student, 'A');
        $b = $this->thread($student, 'B');
        $c = $this->thread($student, 'C');

        Sanctum::actingAs($provider);
        $this->postJson("/api/v1/forum/threads/{$a->id}/reactions", ['type' => 'save'])->assertOk()->assertJson(['active' => true]);
        $this->postJson("/api/v1/forum/threads/{$b->id}/reactions", ['type' => 'save'])->assertOk();
        // The save time decides the order, so force B newer than A.
        ForumReaction::where('thread_id', $a->id)->update(['created_at' => now()->subHour()]);
        ForumReaction::where('thread_id', $b->id)->update(['created_at' => now()]);

        // Another user's save must never leak into the provider's list.
        Sanctum::actingAs($student);
        $this->postJson("/api/v1/forum/threads/{$c->id}/reactions", ['type' => 'save'])->assertOk();

        Sanctum::actingAs($provider);
        $titles = collect($this->getJson('/api/v1/forum/threads?saved=1')->assertOk()->json('data'))->pluck('title')->all();
        $this->assertSame(['B', 'A'], $titles);

        // Unsave removes it from the filter.
        $this->postJson("/api/v1/forum/threads/{$b->id}/reactions", ['type' => 'save'])->assertJson(['active' => false]);
        $titles = collect($this->getJson('/api/v1/forum/threads?saved=1')->json('data'))->pluck('title')->all();
        $this->assertSame(['A'], $titles);

        // Without the filter everything is still listed.
        $this->assertCount(3, $this->getJson('/api/v1/forum/threads')->json('data'));
    }

    public function test_saved_filter_is_empty_when_nothing_is_saved(): void
    {
        $student = $this->user('s2@example.test', 'student');
        $this->thread($student, 'Only');
        Sanctum::actingAs($student);
        $this->assertSame([], $this->getJson('/api/v1/forum/threads?saved=1')->assertOk()->json('data'));
    }

    public function test_provider_cannot_report_a_review_again_after_admin_republishes_it(): void
    {
        $admin = $this->user('a@example.test', 'admin');
        $student = $this->user('st@example.test', 'student');
        $providerUser = $this->user('pr@example.test', 'mentor');
        $profile = \App\Models\MentorProfile::create(['user_id' => $providerUser->id, 'slug' => 'pr-one', 'name' => 'Pr']);
        $review = \App\Models\SessionReview::create([
            'mentor_profile_id' => $profile->id, 'student_id' => $student->id, 'rating' => 3, 'status' => 'published',
        ]);

        Sanctum::actingAs($providerUser);
        $this->putJson("/api/v1/reviews/{$review->id}", ['status' => 'flagged'])->assertOk();
        Sanctum::actingAs($admin);
        $this->putJson("/api/v1/admin/reviews/{$review->id}", ['status' => 'published'])->assertOk();
        $this->assertNotNull($review->fresh()->admin_reviewed_at);

        Sanctum::actingAs($providerUser);
        $this->putJson("/api/v1/reviews/{$review->id}", ['status' => 'flagged'])->assertStatus(422);
        $this->assertSame('published', $review->fresh()->status);
    }

    public function test_provider_can_block_a_date_range_in_one_request(): void
    {
        $providerUser = $this->user('range@example.test', 'mentor');
        $providerUser->forceFill(['provider_plan_active' => true, 'status' => 'active'])->save();
        \App\Models\MentorProfile::create(['user_id' => $providerUser->id, 'slug' => 'range-one', 'profession' => 'Tutor', 'field' => 'x', 'verification_status' => 'approved', 'is_listed' => true]);
        Sanctum::actingAs($providerUser);

        $from = now()->addDays(10)->toDateString();
        $to = now()->addDays(14)->toDateString();
        $res = $this->postJson('/api/v1/mentor/availability/exceptions', ['date' => $from, 'end_date' => $to, 'note' => 'Holiday'])->assertCreated();
        $this->assertCount(5, $res->json('data'));
        // Same range again does not duplicate rows.
        $this->postJson('/api/v1/mentor/availability/exceptions', ['date' => $from, 'end_date' => $to])->assertCreated();
        $this->assertSame(5, \App\Models\MentorAvailabilityException::count());

        // End before start and ranges over 92 days are refused.
        $this->postJson('/api/v1/mentor/availability/exceptions', ['date' => $to, 'end_date' => $from])->assertStatus(422);
        $this->postJson('/api/v1/mentor/availability/exceptions', ['date' => $from, 'end_date' => now()->addDays(200)->toDateString()])->assertStatus(422);
        // A single day still works exactly as before.
        $this->postJson('/api/v1/mentor/availability/exceptions', ['date' => now()->addDays(30)->toDateString()])->assertCreated();
        $this->assertSame(6, \App\Models\MentorAvailabilityException::count());
    }
}
