<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\StudentReminder;
use App\Models\User;
use App\Models\UserAssistantPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Reminders must fire with the scheduler off (staging): the app delivers a student's own due
 * reminders when it asks for notifications, and snoozing re-arms a reminder that already fired.
 */
class LazyReminderDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email = 'r@example.com'): User
    {
        return User::create(['name' => 'R', 'email' => $email, 'password' => 'password']);
    }

    private function reminder(User $u, string $title, $when): StudentReminder
    {
        return StudentReminder::create([
            'user_id' => $u->id, 'title' => $title, 'remind_at' => $when, 'channel' => StudentReminder::CHANNEL_IN_APP,
        ]);
    }

    public function test_a_due_reminder_becomes_a_notification_when_the_bell_polls(): void
    {
        $u = $this->user();
        $due = $this->reminder($u, 'Physics assignment', now()->subMinute());

        $this->actingAs($u)->getJson('/api/v1/notifications/unread-count')
            ->assertOk()->assertJsonPath('unread_count', 1);

        $this->assertNotNull($due->fresh()->sent_at);
        $this->assertSame(1, AppNotification::where('user_id', $u->id)->where('type', 'reminder.due')->count());
    }

    public function test_polling_again_does_not_duplicate_the_notification(): void
    {
        $u = $this->user();
        $this->reminder($u, 'Once', now()->subMinute());

        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($u)->getJson('/api/v1/notifications/unread-count')->assertOk();
        }
        $this->actingAs($u)->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('unread_count', 1);

        $this->assertSame(1, AppNotification::where('type', 'reminder.due')->count());
    }

    public function test_future_reminders_and_other_users_reminders_are_left_alone(): void
    {
        $u = $this->user();
        $other = $this->user('o@example.com');
        $future = $this->reminder($u, 'Later', now()->addHour());
        $theirs = $this->reminder($other, 'Not mine', now()->subMinute());

        $this->actingAs($u)->getJson('/api/v1/notifications/unread-count')->assertJsonPath('unread_count', 0);

        $this->assertNull($future->fresh()->sent_at);
        $this->assertNull($theirs->fresh()->sent_at);
    }

    public function test_opted_out_students_get_no_delivery(): void
    {
        $u = $this->user();
        UserAssistantPreference::create(['user_id' => $u->id, 'reminders_enabled' => false]);
        $r = $this->reminder($u, 'Muted', now()->subMinute());

        $this->actingAs($u)->getJson('/api/v1/notifications/unread-count')->assertJsonPath('unread_count', 0);

        $this->assertNull($r->fresh()->sent_at);
    }

    public function test_snoozing_a_reminder_that_already_fired_rearms_it(): void
    {
        $u = $this->user();
        $r = $this->reminder($u, 'Fire twice', now()->subMinute());
        $this->actingAs($u)->getJson('/api/v1/notifications/unread-count')->assertOk();
        $this->assertNotNull($r->fresh()->sent_at);

        $later = now()->addHour()->toIso8601String();
        $this->actingAs($u)->putJson("/api/v1/assistant/reminders/{$r->id}", ['remind_at' => $later])
            ->assertOk()->assertJsonPath('reminder.sent_at', null);

        $this->assertNull($r->fresh()->sent_at);

        $this->travelTo(now()->addHours(2));
        $this->actingAs($u)->getJson('/api/v1/notifications/unread-count')->assertOk();
        $this->assertSame(2, AppNotification::where('user_id', $u->id)->where('type', 'reminder.due')->count());
    }

    public function test_renaming_a_reminder_does_not_rearm_it(): void
    {
        $u = $this->user();
        $r = $this->reminder($u, 'Old', now()->subMinute());
        $this->actingAs($u)->getJson('/api/v1/notifications/unread-count')->assertOk();

        $this->actingAs($u)->putJson("/api/v1/assistant/reminders/{$r->id}", ['title' => 'New'])->assertOk();

        $this->assertNotNull($r->fresh()->sent_at);
    }

    public function test_scheduler_and_lazy_delivery_never_double_send(): void
    {
        $u = $this->user();
        $this->reminder($u, 'Both paths', now()->subMinute());

        // The scheduled job runs first (scheduler enabled), then the student opens the app.
        (new \App\Jobs\DispatchDueRemindersJob)->handle();
        $this->actingAs($u)->getJson('/api/v1/notifications/unread-count')->assertOk()->assertJsonPath('unread_count', 1);
        (new \App\Jobs\DispatchDueRemindersJob)->handle();

        $this->assertSame(1, AppNotification::where('user_id', $u->id)->where('type', 'reminder.due')->count());
    }

    public function test_the_scheduler_alone_still_delivers_when_nobody_opens_the_app(): void
    {
        $u = $this->user();
        $r = $this->reminder($u, 'Background', now()->subMinute());

        (new \App\Jobs\DispatchDueRemindersJob)->handle();

        $this->assertNotNull($r->fresh()->sent_at);
        $this->assertSame(1, AppNotification::where('user_id', $u->id)->where('type', 'reminder.due')->count());
    }

    public function test_the_due_instant_is_timezone_independent(): void
    {
        $u = $this->user();
        // Same instant written with two different offsets is due at the same moment.
        $this->actingAs($u)->postJson('/api/v1/assistant/reminders', [
            'title' => 'Offset', 'remind_at' => now()->addMinutes(10)->setTimezone('Asia/Jerusalem')->toIso8601String(),
        ])->assertCreated();
        $this->actingAs($u)->getJson('/api/v1/notifications/unread-count')->assertJsonPath('unread_count', 0);

        $this->travelTo(now()->addMinutes(11));
        $this->actingAs($u)->getJson('/api/v1/notifications/unread-count')->assertJsonPath('unread_count', 1);
    }

    public function test_planner_times_with_an_offset_are_stored_as_the_same_instant(): void
    {
        $u = $this->user();
        $this->actingAs($u)->postJson('/api/v1/assistant/assignments', [
            'title' => 'Essay', 'due_at' => '2026-12-01T12:00:00+02:00',
        ])->assertCreated();
        $this->actingAs($u)->postJson('/api/v1/assistant/reminders', [
            'title' => 'Ping', 'remind_at' => '2026-12-01T12:00:00+02:00',
        ])->assertCreated();

        $this->assertSame('2026-12-01 10:00:00', \App\Models\StudentAssignment::first()->due_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-01 10:00:00', StudentReminder::first()->remind_at->utc()->format('Y-m-d H:i:s'));
    }
}
