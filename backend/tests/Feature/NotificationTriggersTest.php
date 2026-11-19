<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\ForumThread;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers every event that should raise an in-app notification badge:
 * bookings, booking approval, mentor verification and community activity.
 */
class NotificationTriggersTest extends TestCase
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

    private function makeMentorProfile(User $user): MentorProfile
    {
        return MentorProfile::create([
            'user_id' => $user->id,
            'slug' => 'mentor-'.$user->id,
            'profession' => 'Psychologist',
        ]);
    }

    private function makeThread(User $author): ForumThread
    {
        return ForumThread::create([
            'user_id' => $author->id,
            'title' => 'How do you revise anatomy?',
            'category' => 'study-tips',
            'body' => 'Looking for a routine that sticks.',
        ]);
    }

    private function notificationsFor(User $user): \Illuminate\Support\Collection
    {
        return AppNotification::where('user_id', $user->id)->get();
    }

    public function test_booking_request_notifies_the_mentor(): void
    {
        $student = $this->makeUser('student@example.com');
        $mentor = $this->makeUser('mentor@example.com', 'mentor');
        $profile = $this->makeMentorProfile($mentor);

        $session = MentorSession::create([
            'mentor_profile_id' => $profile->id,
            'mentor_id' => $mentor->id,
            'student_id' => $student->id,
            'type' => 'zoom',
            'status' => 'pending',
            'scheduled_at' => now()->addDay(),
        ]);

        app(NotificationService::class)->bookingRequested($session);

        $notification = $this->notificationsFor($mentor)->firstWhere('type', 'booking.requested');

        $this->assertNotNull($notification, 'The mentor should be notified of a new booking.');
        $this->assertSame($student->id, $notification->actor_id);
        $this->assertSame('/mentor/sessions', $notification->action_url);
        $this->assertSame($session->id, $notification->data['session_id']);
        $this->assertNull($notification->read_at, 'A fresh notification must count as unread.');

        // The student who made the request should not be notified.
        $this->assertCount(0, $this->notificationsFor($student));
    }

    public function test_accepting_a_booking_notifies_the_student(): void
    {
        $student = $this->makeUser('student@example.com');
        $mentor = $this->makeUser('mentor@example.com', 'mentor');
        $profile = $this->makeMentorProfile($mentor);

        $session = MentorSession::create([
            'mentor_profile_id' => $profile->id,
            'mentor_id' => $mentor->id,
            'student_id' => $student->id,
            'type' => 'zoom',
            'status' => 'upcoming',
            'scheduled_at' => now()->addDay(),
        ]);

        app(NotificationService::class)->sessionUpdated($session, 'accept', $mentor);

        $notification = $this->notificationsFor($student)->firstWhere('type', 'booking.accepted');

        $this->assertNotNull($notification, 'The student should hear that the booking was approved.');
        $this->assertSame($mentor->id, $notification->actor_id);
        $this->assertSame('/sessions', $notification->action_url);
        $this->assertCount(0, $this->notificationsFor($mentor));
    }

    public function test_forum_reply_notifies_the_thread_author(): void
    {
        $author = $this->makeUser('author@example.com');
        $replier = $this->makeUser('replier@example.com');
        $thread = $this->makeThread($author);

        $this->actingAs($replier)
            ->postJson("/api/v1/forum/threads/{$thread->id}/replies", ['body' => 'Spaced repetition works for me.'])
            ->assertCreated();

        $notification = $this->notificationsFor($author)->firstWhere('type', 'forum.replied');

        $this->assertNotNull($notification, 'The thread author should be notified of a reply.');
        $this->assertSame($replier->id, $notification->actor_id);
        $this->assertSame('/community?thread='.$thread->id, $notification->action_url);
        $this->assertSame($thread->id, $notification->data['thread_id']);
    }

    public function test_replying_to_your_own_thread_notifies_nobody(): void
    {
        $author = $this->makeUser('author@example.com');
        $thread = $this->makeThread($author);

        $this->actingAs($author)
            ->postJson("/api/v1/forum/threads/{$thread->id}/replies", ['body' => 'Adding a thought of my own.'])
            ->assertCreated();

        $this->assertCount(0, $this->notificationsFor($author));
    }

    public function test_upvoting_a_thread_notifies_the_author_once_per_toggle(): void
    {
        $author = $this->makeUser('author@example.com');
        $fan = $this->makeUser('fan@example.com');
        $thread = $this->makeThread($author);

        $this->actingAs($fan)
            ->postJson("/api/v1/forum/threads/{$thread->id}/reactions", ['type' => 'upvote'])
            ->assertOk();

        $this->assertCount(1, $this->notificationsFor($author));
        $notification = $this->notificationsFor($author)->first();
        $this->assertSame('forum.upvote', $notification->type);
        $this->assertSame($fan->id, $notification->actor_id);

        // Removing the reaction must not raise a second notification.
        $this->actingAs($fan)
            ->postJson("/api/v1/forum/threads/{$thread->id}/reactions", ['type' => 'upvote'])
            ->assertOk();

        $this->assertCount(1, $this->notificationsFor($author));
    }

    public function test_saving_a_thread_is_private_and_notifies_nobody(): void
    {
        $author = $this->makeUser('author@example.com');
        $reader = $this->makeUser('reader@example.com');
        $thread = $this->makeThread($author);

        $this->actingAs($reader)
            ->postJson("/api/v1/forum/threads/{$thread->id}/reactions", ['type' => 'save'])
            ->assertOk();

        $this->assertCount(0, $this->notificationsFor($author));
    }

    public function test_reacting_to_your_own_thread_notifies_nobody(): void
    {
        $author = $this->makeUser('author@example.com');
        $thread = $this->makeThread($author);

        $this->actingAs($author)
            ->postJson("/api/v1/forum/threads/{$thread->id}/reactions", ['type' => 'like'])
            ->assertOk();

        $this->assertCount(0, $this->notificationsFor($author));
    }

    public function test_mentor_verification_approval_notifies_the_mentor(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $mentor = $this->makeUser('mentor@example.com', 'mentor');
        $profile = $this->makeMentorProfile($mentor);
        $profile->forceFill(['certificate_path' => 'certificates/'.$mentor->id.'/cert.pdf'])->save();

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/mentors/{$profile->id}/approve")
            ->assertOk();

        $notification = $this->notificationsFor($mentor)->firstWhere('type', 'mentor.approved');

        $this->assertNotNull($notification, 'An approved mentor should be told they are verified.');
        $this->assertSame($admin->id, $notification->actor_id);
        $this->assertSame('/mentor/profile', $notification->action_url);
        $this->assertSame('approved', $notification->data['verification_status']);
    }

    public function test_mentor_rejection_notifies_the_mentor_with_the_reason(): void
    {
        $admin = $this->makeUser('admin@example.com', 'admin');
        $mentor = $this->makeUser('mentor@example.com', 'mentor');
        $profile = $this->makeMentorProfile($mentor);

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/mentors/{$profile->id}/reject", ['reason' => 'Certificate unreadable'])
            ->assertOk();

        $notification = $this->notificationsFor($mentor)->firstWhere('type', 'mentor.rejected');

        $this->assertNotNull($notification);
        $this->assertStringContainsString('Certificate unreadable', $notification->body);
    }

    public function test_unread_count_drives_the_badge_and_clears_on_read(): void
    {
        $author = $this->makeUser('author@example.com');
        $fan = $this->makeUser('fan@example.com');
        $thread = $this->makeThread($author);

        $this->actingAs($fan)
            ->postJson("/api/v1/forum/threads/{$thread->id}/reactions", ['type' => 'upvote'])
            ->assertOk();

        $this->actingAs($author)
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 1);

        $this->actingAs($author)
            ->postJson('/api/v1/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('unread_count', 0);

        $this->actingAs($author)
            ->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('unread_count', 0);
    }
}
