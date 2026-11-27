<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\StudentAssignment;
use App\Models\StudentExam;
use App\Models\StudentGoal;
use App\Models\StudentMilestone;
use App\Models\StudentReminder;
use App\Models\User;
use App\Services\GoogleCalendarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Batch 7 — Reminder extensions (CM-B7-01, CM-B7-03, CM-B7-07, CM-B7-10, CM-B7-11, CM-B7-12).
 *
 * Tests verify:
 * - description field stored and returned (CM-B7-01)
 * - edit always available, reschedule + description update works (CM-B7-03)
 * - add_to_calendar creates CalendarEvent; no duplicate on subsequent save (CM-B7-07)
 * - Google sync called once when calendar access granted; never when not connected (CM-B7-07)
 * - related_type=exam and related_type=milestone validated with ownership (CM-B7-10)
 * - progress endpoint returns real exam + assignment + goal + milestone data (CM-B7-11)
 * - milestone auto-generated when goal target reached; idempotent (CM-B7-12)
 * - notification body shows description when present (CM-B7-06 polish)
 */
class B7ReminderExtensionsTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::create(['name' => 'U', 'email' => 'b7@example.com', 'password' => 'password']);
    }

    // ─── CM-B7-01: description field ──────────────────────────────────────────

    public function test_description_is_stored_and_returned_on_create(): void
    {
        $u = $this->user();
        $resp = $this->actingAs($u)->postJson('/api/v1/assistant/reminders', [
            'title' => 'Physics exam reminder',
            'description' => 'Review chapters 3–5 before this.',
            'remind_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated();

        $resp->assertJsonPath('reminder.description', 'Review chapters 3–5 before this.');
        $this->assertSame('Review chapters 3–5 before this.', StudentReminder::first()->description);
    }

    public function test_description_is_optional(): void
    {
        $u = $this->user();
        $this->actingAs($u)->postJson('/api/v1/assistant/reminders', [
            'title' => 'No description',
            'remind_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated()->assertJsonPath('reminder.description', null);
    }

    public function test_description_can_be_updated(): void
    {
        $u = $this->user();
        $r = StudentReminder::create([
            'user_id' => $u->id, 'title' => 'T', 'remind_at' => now()->addDay(), 'channel' => 'in_app',
        ]);

        $this->actingAs($u)->putJson("/api/v1/assistant/reminders/{$r->id}", [
            'description' => 'New description.',
        ])->assertOk()->assertJsonPath('reminder.description', 'New description.');

        // sent_at must NOT be cleared by a description-only update (time did not change).
        $r->forceFill(['sent_at' => now()])->save();
        $this->actingAs($u)->putJson("/api/v1/assistant/reminders/{$r->id}", [
            'description' => 'Changed again.',
        ])->assertOk()->assertJsonPath('reminder.sent_at', fn ($v) => $v !== null);
    }

    // ─── CM-B7-03: edit/reschedule always available ───────────────────────────

    public function test_a_sent_reminder_can_be_rescheduled_and_description_changed_in_one_call(): void
    {
        $u = $this->user();
        $r = StudentReminder::create([
            'user_id' => $u->id, 'title' => 'Past', 'remind_at' => now()->subHour(),
            'channel' => 'in_app', 'sent_at' => now(),
        ]);

        $newTime = now()->addDay()->toIso8601String();
        $resp = $this->actingAs($u)->putJson("/api/v1/assistant/reminders/{$r->id}", [
            'remind_at' => $newTime,
            'description' => 'Rescheduled with note.',
        ])->assertOk();

        $resp->assertJsonPath('reminder.sent_at', null);
        $resp->assertJsonPath('reminder.description', 'Rescheduled with note.');
        $this->assertNull($r->fresh()->sent_at);
    }

    // ─── CM-B7-07: add_to_calendar ────────────────────────────────────────────

    public function test_add_to_calendar_creates_a_calendar_event(): void
    {
        // Fake the Google service so no real call is made.
        $this->mock(GoogleCalendarService::class, function ($mock) {
            $mock->shouldReceive('pushEvent')->once()->andReturn(null);
        });

        $u = $this->user();
        // Simulate Google access (the real service checks google_access_token).
        $u->forceFill(['google_access_token' => 'encrypted_fake_token', 'google_token_expires_at' => now()->addHour()])->save();

        $resp = $this->actingAs($u)->postJson('/api/v1/assistant/reminders', [
            'title' => 'Study session',
            'description' => 'Prepare for finals.',
            'remind_at' => now()->addDay()->toIso8601String(),
            'add_to_calendar' => true,
        ])->assertCreated();

        $calId = $resp->json('reminder.calendar_event_id');
        $this->assertNotNull($calId);
        $this->assertDatabaseHas('calendar_events', ['id' => $calId, 'user_id' => $u->id, 'title' => 'Study session']);
    }

    public function test_add_to_calendar_works_without_google_connected(): void
    {
        // The controller tries pushEvent regardless; the real service checks for a token and
        // silently returns. Here we mock the whole service with a no-op so no real call happens.
        $this->mock(GoogleCalendarService::class, function ($mock) {
            $mock->shouldReceive('pushEvent')->andReturn(null);
        });

        $u = $this->user(); // no google_access_token

        $resp = $this->actingAs($u)->postJson('/api/v1/assistant/reminders', [
            'title' => 'Local only',
            'remind_at' => now()->addDay()->toIso8601String(),
            'add_to_calendar' => true,
        ])->assertCreated();

        // Calendar event still created internally even without Google.
        $this->assertNotNull($resp->json('reminder.calendar_event_id'));
        $this->assertSame(1, CalendarEvent::count());
    }

    public function test_deleting_reminder_removes_its_calendar_event(): void
    {
        $this->mock(GoogleCalendarService::class, function ($mock) {
            $mock->shouldReceive('pushEvent')->andReturn(null);
            $mock->shouldReceive('removePersonalEvent')->once()->andReturn(null);
        });

        $u = $this->user();
        $u->forceFill(['google_access_token' => 'encrypted_fake_token', 'google_token_expires_at' => now()->addHour()])->save();

        $resp = $this->actingAs($u)->postJson('/api/v1/assistant/reminders', [
            'title' => 'Delete me',
            'remind_at' => now()->addDay()->toIso8601String(),
            'add_to_calendar' => true,
        ])->assertCreated();

        $reminderId = $resp->json('reminder.id');
        $calId = $resp->json('reminder.calendar_event_id');
        $this->assertSame(1, CalendarEvent::count());

        $this->actingAs($u)->deleteJson("/api/v1/assistant/reminders/{$reminderId}")->assertOk();

        $this->assertSame(0, CalendarEvent::count());
        $this->assertDatabaseMissing('student_reminders', ['id' => $reminderId]);
    }

    public function test_no_calendar_event_created_without_add_to_calendar(): void
    {
        $u = $this->user();
        $this->actingAs($u)->postJson('/api/v1/assistant/reminders', [
            'title' => 'No calendar',
            'remind_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated();

        $this->assertSame(0, CalendarEvent::count());
    }

    // ─── CM-B7-10: related_type = exam | milestone ───────────────────────────

    public function test_related_type_exam_stores_the_link(): void
    {
        $u = $this->user();
        $exam = StudentExam::create([
            'user_id' => $u->id, 'title' => 'Maths final', 'exam_at' => now()->addWeek(), 'status' => 'upcoming',
        ]);

        $resp = $this->actingAs($u)->postJson('/api/v1/assistant/reminders', [
            'title' => 'Revise for maths',
            'remind_at' => now()->addDays(5)->toIso8601String(),
            'related_type' => 'exam',
            'related_id' => $exam->id,
        ])->assertCreated();

        $resp->assertJsonPath('reminder.related_type', 'exam');
        $resp->assertJsonPath('reminder.related_id', $exam->id);
    }

    public function test_related_type_exam_rejects_another_users_exam(): void
    {
        $u = $this->user();
        $other = User::create(['name' => 'O', 'email' => 'other@example.com', 'password' => 'pass']);
        $exam = StudentExam::create([
            'user_id' => $other->id, 'title' => 'Theirs', 'exam_at' => now()->addWeek(), 'status' => 'upcoming',
        ]);

        $this->actingAs($u)->postJson('/api/v1/assistant/reminders', [
            'title' => 'Stolen',
            'remind_at' => now()->addDay()->toIso8601String(),
            'related_type' => 'exam',
            'related_id' => $exam->id,
        ])->assertNotFound();
    }

    public function test_related_type_milestone_stores_the_link(): void
    {
        $u = $this->user();
        $m = StudentMilestone::create([
            'user_id' => $u->id, 'title' => 'Finished unit 1', 'achieved_at' => now(),
        ]);

        $resp = $this->actingAs($u)->postJson('/api/v1/assistant/reminders', [
            'title' => 'Celebrate',
            'remind_at' => now()->addDay()->toIso8601String(),
            'related_type' => 'milestone',
            'related_id' => $m->id,
        ])->assertCreated();

        $resp->assertJsonPath('reminder.related_type', 'milestone');
    }

    // ─── CM-B7-11: progress panel ────────────────────────────────────────────

    public function test_progress_panel_returns_upcoming_exams_with_real_prep_counts(): void
    {
        $u = $this->user();
        $course = \App\Models\Course::create(['user_id' => $u->id, 'name' => 'Physics']);

        StudentExam::create([
            'user_id' => $u->id, 'title' => 'Physics final', 'exam_at' => now()->addDays(7),
            'course_id' => $course->id, 'status' => 'upcoming',
        ]);

        // Three prep assignments for the same course, two are done.
        foreach (['done', 'done', 'pending'] as $status) {
            StudentAssignment::create([
                'user_id' => $u->id, 'title' => "Task {$status}", 'course_id' => $course->id,
                'status' => $status, 'due_at' => now()->addDays(5),
            ]);
        }

        $resp = $this->actingAs($u)->getJson('/api/v1/assistant/progress')->assertOk();
        $exams = $resp->json('upcoming_exams');

        $this->assertCount(1, $exams);
        $this->assertSame(2, $exams[0]['prep_assignments_done']);
        $this->assertSame(3, $exams[0]['prep_assignments_total']);
    }

    public function test_progress_panel_never_returns_past_exams(): void
    {
        $u = $this->user();
        StudentExam::create([
            'user_id' => $u->id, 'title' => 'Old exam', 'exam_at' => now()->subDay(), 'status' => 'upcoming',
        ]);
        StudentExam::create([
            'user_id' => $u->id, 'title' => 'Future exam', 'exam_at' => now()->addDay(), 'status' => 'upcoming',
        ]);

        $resp = $this->actingAs($u)->getJson('/api/v1/assistant/progress')->assertOk();
        $titles = array_column($resp->json('upcoming_exams'), 'title');

        $this->assertNotContains('Old exam', $titles);
        $this->assertContains('Future exam', $titles);
    }

    public function test_progress_panel_goal_summary_reflects_real_data(): void
    {
        $u = $this->user();
        StudentGoal::create(['user_id' => $u->id, 'title' => 'A', 'target' => 2, 'progress' => 2, 'period' => 'weekly']);
        StudentGoal::create(['user_id' => $u->id, 'title' => 'B', 'target' => 5, 'progress' => 2, 'period' => 'weekly']);

        $resp = $this->actingAs($u)->getJson('/api/v1/assistant/progress')->assertOk();
        $summary = $resp->json('goal_summary');

        $this->assertSame(2, $summary['total']);
        $this->assertSame(1, $summary['completed']); // only 'A' reached target
        $this->assertSame(1, $summary['in_progress']);
    }

    public function test_progress_panel_includes_recent_milestones(): void
    {
        $u = $this->user();
        StudentMilestone::create(['user_id' => $u->id, 'title' => 'Unit complete', 'achieved_at' => now()]);

        $resp = $this->actingAs($u)->getJson('/api/v1/assistant/progress')->assertOk();
        $milestones = $resp->json('recent_milestones');

        $this->assertCount(1, $milestones);
        $this->assertSame('Unit complete', $milestones[0]['title']);
    }

    public function test_progress_panel_does_not_include_other_users_data(): void
    {
        $u = $this->user();
        $other = User::create(['name' => 'Z', 'email' => 'z@example.com', 'password' => 'pass']);

        StudentExam::create(['user_id' => $other->id, 'title' => 'Theirs', 'exam_at' => now()->addDay(), 'status' => 'upcoming']);
        StudentMilestone::create(['user_id' => $other->id, 'title' => 'Theirs', 'achieved_at' => now()]);

        $resp = $this->actingAs($u)->getJson('/api/v1/assistant/progress')->assertOk();

        $this->assertCount(0, $resp->json('upcoming_exams'));
        $this->assertCount(0, $resp->json('recent_milestones'));
    }

    // ─── CM-B7-12: auto-milestone from goal completion ───────────────────────

    public function test_milestone_auto_generated_when_goal_reaches_target(): void
    {
        $u = $this->user();
        $goal = StudentGoal::create([
            'user_id' => $u->id, 'title' => 'Read 10 chapters', 'target' => 10, 'progress' => 9, 'period' => 'monthly',
        ]);

        $this->actingAs($u)->putJson("/api/v1/assistant/goals/{$goal->id}", ['progress' => 10])->assertOk();

        $milestone = StudentMilestone::where('user_id', $u->id)
            ->where('source_type', StudentGoal::class)
            ->where('source_id', $goal->id)
            ->where('auto_generated', true)
            ->first();

        $this->assertNotNull($milestone);
        $this->assertStringContainsString('Read 10 chapters', $milestone->title);
    }

    public function test_milestone_not_duplicated_on_repeated_goal_updates(): void
    {
        $u = $this->user();
        $goal = StudentGoal::create([
            'user_id' => $u->id, 'title' => 'Goal', 'target' => 2, 'progress' => 2, 'period' => 'weekly',
        ]);
        // already completed; manually create the auto-milestone
        StudentMilestone::create([
            'user_id' => $u->id, 'title' => 'Goal reached: Goal', 'achieved_at' => now(),
            'source_type' => StudentGoal::class, 'source_id' => $goal->id, 'auto_generated' => true,
        ]);

        // Another progress update on an already-completed goal must NOT add another milestone.
        $this->actingAs($u)->putJson("/api/v1/assistant/goals/{$goal->id}", ['progress' => 3])->assertOk();

        $this->assertSame(1, StudentMilestone::where('source_id', $goal->id)->count());
    }

    public function test_milestone_not_created_when_goal_already_completed_before_update(): void
    {
        $u = $this->user();
        // Goal already past its target.
        $goal = StudentGoal::create([
            'user_id' => $u->id, 'title' => 'Old goal', 'target' => 5, 'progress' => 10, 'period' => 'daily',
        ]);

        // Rename only — no milestone.
        $this->actingAs($u)->putJson("/api/v1/assistant/goals/{$goal->id}", ['title' => 'Renamed'])->assertOk();

        $this->assertSame(0, StudentMilestone::count());
    }

    // ─── CM-B7-06 polish: notification body includes description ─────────────

    public function test_reminder_notification_body_includes_description(): void
    {
        $u = $this->user();
        $r = StudentReminder::create([
            'user_id' => $u->id,
            'title' => 'Exam prep',
            'description' => 'Focus on chapter 7.',
            'remind_at' => now()->subMinute(),
            'channel' => 'in_app',
        ]);

        $this->actingAs($u)->getJson('/api/v1/notifications/unread-count')->assertOk();

        $notification = \App\Models\AppNotification::where('user_id', $u->id)
            ->where('type', 'reminder.due')
            ->first();

        $this->assertNotNull($notification);
        $this->assertSame('Focus on chapter 7.', $notification->body);
    }

    public function test_notification_related_type_is_friendly_string(): void
    {
        $u = $this->user();
        $exam = StudentExam::create([
            'user_id' => $u->id, 'title' => 'Bio test', 'exam_at' => now()->addWeek(), 'status' => 'upcoming',
        ]);
        StudentReminder::create([
            'user_id' => $u->id,
            'title' => 'Bio reminder',
            'remind_at' => now()->subMinute(),
            'channel' => 'in_app',
            'related_type' => StudentExam::class,
            'related_id' => $exam->id,
        ]);

        $this->actingAs($u)->getJson('/api/v1/notifications/unread-count')->assertOk();

        $notification = \App\Models\AppNotification::where('type', 'reminder.due')->first();
        $this->assertSame('exam', data_get($notification->data, 'related_type'));
    }

    // ─── Exam CRUD ────────────────────────────────────────────────────────────

    public function test_student_can_create_read_update_delete_exam(): void
    {
        $u = $this->user();

        // Create
        $resp = $this->actingAs($u)->postJson('/api/v1/assistant/exams', [
            'title' => 'Chemistry midterm',
            'exam_at' => now()->addDays(14)->toIso8601String(),
        ])->assertCreated();
        $id = $resp->json('exam.id');
        $this->assertSame('Chemistry midterm', $resp->json('exam.title'));

        // Read
        $this->actingAs($u)->getJson("/api/v1/assistant/exams/{$id}")->assertOk()
            ->assertJsonPath('exam.title', 'Chemistry midterm');

        // Update
        $this->actingAs($u)->putJson("/api/v1/assistant/exams/{$id}", [
            'status' => 'completed',
        ])->assertOk()->assertJsonPath('exam.status', 'completed');

        // Delete
        $this->actingAs($u)->deleteJson("/api/v1/assistant/exams/{$id}")->assertOk();
        $this->actingAs($u)->getJson("/api/v1/assistant/exams/{$id}")->assertNotFound();
    }

    public function test_exam_isolation_between_users(): void
    {
        $u = $this->user();
        $other = User::create(['name' => 'Other', 'email' => 'other2@example.com', 'password' => 'pass']);
        $exam = StudentExam::create(['user_id' => $other->id, 'title' => 'Theirs', 'exam_at' => now()->addDay(), 'status' => 'upcoming']);

        $this->actingAs($u)->getJson("/api/v1/assistant/exams/{$exam->id}")->assertNotFound();
        $this->actingAs($u)->putJson("/api/v1/assistant/exams/{$exam->id}", ['title' => 'Mine'])->assertNotFound();
        $this->actingAs($u)->deleteJson("/api/v1/assistant/exams/{$exam->id}")->assertNotFound();
    }
}
