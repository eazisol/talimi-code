<?php

namespace Tests\Feature;

use App\Jobs\SendNotificationEmailJob;
use App\Models\AppNotification;
use App\Models\ForumThread;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use App\Services\EmailService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotificationEmailTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => 'Reem',
            'email' => 'reem-'.uniqid().'@example.com',
            'password' => 'password',
            'role' => 'student',
        ], $attributes));
    }

    /* --------------------------- Dispatch on create --------------------------- */

    public function test_a_console_context_sends_inline_so_no_worker_is_needed(): void
    {
        Bus::fake();
        $user = $this->makeUser();

        app(NotificationService::class)->create($user, 'forum.replied', 'New reply on your discussion');

        // Queue jobs and commands must not defer: a worker never fires
        // terminating callbacks, so an after-response email would never arrive.
        Bus::assertDispatchedSync(SendNotificationEmailJob::class);
    }

    public function test_a_web_request_sends_after_the_response(): void
    {
        Bus::fake();
        $user = $this->makeUser();

        (new WebContextNotificationService)->create($user, 'forum.replied', 'New reply');

        Bus::assertDispatchedAfterResponse(SendNotificationEmailJob::class);
    }

    public function test_a_real_queue_is_used_only_when_explicitly_enabled(): void
    {
        Bus::fake();
        config(['services.talimi_email.queue' => true]);
        $user = $this->makeUser();

        app(NotificationService::class)->create($user, 'forum.replied', 'New reply');

        Bus::assertDispatched(SendNotificationEmailJob::class);
        Bus::assertNotDispatchedSync(SendNotificationEmailJob::class);
    }

    public function test_nothing_is_left_stranded_in_the_jobs_table(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        $user = $this->makeUser();

        app(NotificationService::class)->create($user, 'lecture.ready', 'Summary ready', null, '/summaries/1');

        $this->assertSame(0, DB::table('jobs')->count(), 'The email was queued but no worker will run it.');
        Http::assertSent(fn ($request) => $request['recipients'] === $user->email);
    }

    /** The interactions the product actually fires, all funnelled through create(). */
    public static function notificationTypes(): array
    {
        return [
            'forum reply' => ['forum.replied', 'New reply on your discussion'],
            'forum reaction' => ['forum.upvote', 'Your discussion was upvoted'],
            'summary ready' => ['lecture.ready', 'Summary ready'],
            'recording uploaded' => ['lecture.uploaded', 'Recording uploaded'],
            'recording failed' => ['lecture.failed', 'Recording failed'],
            'booking requested' => ['booking.requested', 'New booking request'],
            'booking accepted' => ['booking.accepted', 'Booking accepted'],
            'booking declined' => ['booking.declined', 'Booking declined'],
            'session completed' => ['session.completed', 'Session completed'],
            'session cancelled' => ['session.cancelled', 'Session cancelled'],
            'direct message' => ['message.received', 'New message'],
            'mentor approved' => ['mentor.approved', 'You are verified'],
            'mentor rejected' => ['mentor.rejected', 'Verification needs changes'],
        ];
    }

    #[DataProvider('notificationTypes')]
    public function test_every_interaction_type_sends_an_email(string $type, string $title): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        $user = $this->makeUser();

        // In a console context create() delivers inline (dispatchSync), so the
        // notification alone must produce exactly one CRM request.
        app(NotificationService::class)->create($user, $type, $title, 'Something happened.', '/summaries/1');

        // phpunit.xml pins a dummy key; prove that pin is what reaches the payload
        // (never a real credential from .env or a config default).
        $this->assertSame('test-dummy-webxceed-key', config('services.talimi_email.api_key'));

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($user, $title) {
            return $request->method() === 'POST'
                && $request->url() === 'https://crm.webxceed.com/api/send-email'
                && $request['subject'] === $title
                && $request['recipients'] === $user->email
                && $request['from'] === 'Talimi'
                && $request['from_name'] === 'Talimi'
                && $request['api_key'] === config('services.talimi_email.api_key')
                && $request['api_key'] === 'test-dummy-webxceed-key'
                && str_contains($request['content'], $title);
        });
    }

    public function test_a_failing_email_never_breaks_the_interaction(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);
        $user = $this->makeUser();

        $notification = app(NotificationService::class)->create($user, 'forum.replied', 'New reply');
        app(SendNotificationEmailJob::class, ['notification' => $notification])->handle(app(EmailService::class));

        $this->assertDatabaseHas('notifications', ['id' => $notification->id]);
    }

    /* -------------------------------- Content -------------------------------- */

    public function test_the_email_links_back_to_the_frontend(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        config(['app.frontend_url' => 'https://talimi.co']);
        $user = $this->makeUser(['name' => 'Reem']);

        $notification = app(NotificationService::class)->create(
            $user, 'lecture.ready', 'Summary ready', 'Your recording has been summarized.', '/summaries/42',
        );
        app(SendNotificationEmailJob::class, ['notification' => $notification])->handle(app(EmailService::class));

        Http::assertSent(function ($request) {
            $content = $request['content'];

            return str_contains($content, 'https://talimi.co/summaries/42')
                && str_contains($content, 'Your recording has been summarized.')
                && str_contains($content, 'Read the summary')
                && str_contains($content, 'Hi Reem,');
        });
    }

    public function test_an_rtl_user_gets_an_rtl_email(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        $user = $this->makeUser(['locale' => 'ar']);

        app(EmailService::class)->sendToUser($user, 'Test', ['title' => 'Test', 'body' => 'Body']);

        Http::assertSent(fn ($request) => str_contains($request['content'], 'dir="rtl"'));
    }

    /* ------------------------------- Preferences ------------------------------ */

    public function test_a_user_who_turned_off_summary_emails_gets_none(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        $user = $this->makeUser([
            'notification_preferences' => ['email_summaries' => false, 'email_sessions' => true],
        ]);

        $notification = app(NotificationService::class)->create($user, 'lecture.ready', 'Summary ready');
        app(SendNotificationEmailJob::class, ['notification' => $notification])->handle(app(EmailService::class));

        Http::assertNothingSent();
    }

    public function test_a_user_who_turned_off_session_emails_gets_none(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        $user = $this->makeUser([
            'notification_preferences' => ['email_summaries' => true, 'email_sessions' => false],
        ]);

        foreach (['booking.accepted', 'booking.declined', 'session.cancelled'] as $type) {
            $notification = app(NotificationService::class)->create($user, $type, 'Session update');
            app(SendNotificationEmailJob::class, ['notification' => $notification])->handle(app(EmailService::class));
        }

        Http::assertNothingSent();
    }

    public function test_types_without_a_preference_switch_always_send(): void
    {
        $off = ['email_summaries' => false, 'email_sessions' => false];

        foreach (['message.received', 'forum.replied', 'forum.upvote', 'mentor.approved'] as $type) {
            $this->assertTrue(SendNotificationEmailJob::wantsEmail($off, $type), $type.' should still email.');
        }
    }

    public function test_preferences_default_to_on_when_unset(): void
    {
        $this->assertTrue(SendNotificationEmailJob::wantsEmail(null, 'lecture.ready'));
        $this->assertTrue(SendNotificationEmailJob::wantsEmail([], 'booking.accepted'));
    }

    /* ------------------------- End to end through the API ---------------------- */

    public function test_replying_in_the_forum_emails_the_thread_author(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        $author = $this->makeUser(['name' => 'Author']);
        $replier = $this->makeUser(['name' => 'Sara']);
        $thread = ForumThread::create([
            'user_id' => $author->id, 'title' => 'How do I revise fast?', 'body' => 'Any tips?',
        ]);

        $this->actingAs($replier)
            ->postJson("/api/v1/forum/threads/{$thread->id}/replies", ['body' => 'Use spaced repetition.'])
            ->assertCreated();

        $this->runQueuedEmails();

        Http::assertSent(fn ($request) => $request['recipients'] === $author->email
            && $request['subject'] === 'New reply on your discussion'
            && str_contains($request['content'], 'Sara replied to'));
    }

    public function test_accepting_a_booking_emails_the_student(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        [$mentor, $student, $session] = $this->makeSession();

        $this->actingAs($mentor)
            ->postJson("/api/v1/sessions/{$session->id}", ['action' => 'accept'])
            ->assertOk();

        $this->runQueuedEmails();

        Http::assertSent(fn ($request) => $request['recipients'] === $student->email
            && $request['subject'] === 'Booking accepted');
    }

    public function test_declining_a_booking_emails_the_student(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        [$mentor, $student, $session] = $this->makeSession();

        $this->actingAs($mentor)
            ->postJson("/api/v1/sessions/{$session->id}", ['action' => 'decline', 'reason' => 'Fully booked'])
            ->assertOk();

        $this->runQueuedEmails();

        Http::assertSent(fn ($request) => $request['recipients'] === $student->email
            && $request['subject'] === 'Booking declined');
    }

    /** @return array{0: User, 1: User, 2: MentorSession} */
    private function makeSession(): array
    {
        $mentor = $this->makeUser(['role' => 'mentor', 'name' => 'Dr. Chen']);
        // Accepting/declining is gated on an active provider plan.
        $mentor->forceFill(['provider_plan_active' => true])->save();
        $student = $this->makeUser(['name' => 'Reem']);
        $profile = MentorProfile::create([
            'user_id' => $mentor->id,
            'slug' => 'dr-chen-'.uniqid(),
            'profession' => 'Tutor',
            'verification_status' => 'approved',
        ]);
        $session = MentorSession::create([
            'mentor_profile_id' => $profile->id,
            'mentor_id' => $mentor->id,
            'student_id' => $student->id,
            'status' => 'pending',
            'scheduled_at' => now()->addDay(),
        ]);

        return [$mentor, $student, $session];
    }

    /** The queue is sync in tests, but dispatches still need draining after the request. */
    private function runQueuedEmails(): void
    {
        foreach (AppNotification::all() as $notification) {
            app(SendNotificationEmailJob::class, ['notification' => $notification])
                ->handle(app(EmailService::class));
        }
    }

    /* -------------------------------- Recipients ------------------------------- */

    public function test_an_invalid_recipient_is_never_posted(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);

        app(EmailService::class)->sendEmail('<p>Hi</p>', 'not-an-email', 'Test');

        Http::assertNothingSent();
    }

    public function test_multiple_recipients_are_sent_as_a_list(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);

        app(EmailService::class)->sendEmail('<p>Hi</p>', ['a@example.com', 'b@example.com'], 'Test');

        Http::assertSent(fn ($request) => $request['recipients'] === ['a@example.com', 'b@example.com']);
    }

    public function test_sending_can_be_disabled(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        config(['services.talimi_email.enabled' => false]);

        app(EmailService::class)->sendEmail('<p>Hi</p>', 'a@example.com', 'Test');

        Http::assertNothingSent();
    }

    public function test_a_user_without_an_email_address_is_skipped(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        $user = $this->makeUser();
        $notification = AppNotification::create([
            'user_id' => $user->id, 'type' => 'forum.replied', 'title' => 'Reply',
        ]);
        DB::table('users')->where('id', $user->id)->update(['email' => '']);

        app(SendNotificationEmailJob::class, ['notification' => $notification->fresh()])
            ->handle(app(EmailService::class));

        Http::assertNothingSent();
    }
}

/** Pretends to be an HTTP request so the after-response path can be asserted. */
class WebContextNotificationService extends NotificationService
{
    protected function runningInConsole(): bool
    {
        return false;
    }
}
