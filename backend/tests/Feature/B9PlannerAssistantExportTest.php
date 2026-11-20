<?php

namespace Tests\Feature;

use App\Jobs\DispatchDueRemindersJob;
use App\Models\AppNotification;
use App\Models\Course;
use App\Models\StudentAssignment;
use App\Models\StudentGoal;
use App\Models\StudentReminder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Batch 9: planner (assignments, goals, reminders), assistant privacy preferences, data export. Owner scoping, validation, auth, delivery. */
class B9PlannerAssistantExportTest extends TestCase
{
    use RefreshDatabase;

    private function student(string $email = 'planner@example.com'): User
    {
        return User::create(['name' => 'Planner '.$email, 'email' => $email, 'password' => 'password', 'role' => 'student', 'locale' => 'en']);
    }

    private function as(User $u): void
    {
        Sanctum::actingAs($u);
    }

    public function test_every_planner_and_preference_route_requires_authentication(): void
    {
        foreach (['assignments', 'goals', 'reminders'] as $r) {
            $this->getJson("/api/v1/assistant/$r")->assertStatus(401);
            $this->postJson("/api/v1/assistant/$r", [])->assertStatus(401);
            $this->putJson("/api/v1/assistant/$r/1", [])->assertStatus(401);
            $this->deleteJson("/api/v1/assistant/$r/1")->assertStatus(401);
        }
        $this->getJson('/api/v1/assistant/preferences')->assertStatus(401);
        $this->putJson('/api/v1/assistant/preferences', [])->assertStatus(401);
        $this->postJson('/api/v1/assistant/preferences/wellbeing-consent', ['consented' => true])->assertStatus(401);
        $this->getJson('/api/v1/profile/export')->assertStatus(401);
    }

    public function test_assignment_crud_validation_filter_and_ordering(): void
    {
        $me = $this->student();
        $this->as($me);
        $course = Course::create(['user_id' => $me->id, 'name' => 'Physics']);

        $this->postJson('/api/v1/assistant/assignments', [])->assertStatus(422)->assertJsonValidationErrors(['title']);
        $this->postJson('/api/v1/assistant/assignments', ['title' => 'x', 'status' => 'bogus'])->assertStatus(422)->assertJsonValidationErrors(['status']);
        $this->postJson('/api/v1/assistant/assignments', ['title' => str_repeat('a', 201)])->assertStatus(422);

        $late = $this->postJson('/api/v1/assistant/assignments', ['title' => 'Late', 'due_at' => '2030-02-01T10:00:00Z', 'course_id' => $course->id])->assertStatus(201);
        $this->assertSame('pending', $late->json('assignment.status'));
        $this->assertSame('Physics', $late->json('assignment.course_name'));
        $this->postJson('/api/v1/assistant/assignments', ['title' => 'Early', 'due_at' => '2030-01-01T10:00:00Z'])->assertStatus(201);
        $this->postJson('/api/v1/assistant/assignments', ['title' => 'No date'])->assertStatus(201);

        $titles = collect($this->getJson('/api/v1/assistant/assignments')->assertOk()->json('data'))->pluck('title')->all();
        $this->assertSame(['Early', 'Late', 'No date'], $titles, 'earliest due first, undated last');

        $id = $late->json('assignment.id');
        $this->putJson("/api/v1/assistant/assignments/$id", ['status' => 'done'])->assertOk()->assertJsonPath('assignment.status', 'done');
        $this->assertCount(1, $this->getJson('/api/v1/assistant/assignments?status=done')->json('data'));
        $this->assertSame('Late', $this->getJson("/api/v1/assistant/assignments/$id")->json('assignment.title'), 'a partial update keeps the other fields');
        $this->deleteJson("/api/v1/assistant/assignments/$id")->assertOk();
        $this->getJson("/api/v1/assistant/assignments/$id")->assertStatus(404);
    }

    public function test_planner_data_is_private_to_its_owner_and_a_foreign_course_is_refused(): void
    {
        $a = $this->student('a@example.com'); $b = $this->student('b@example.com');
        $courseB = Course::create(['user_id' => $b->id, 'name' => 'B course']);
        $as = StudentAssignment::create(['user_id' => $b->id, 'title' => 'B task', 'status' => 'pending']);
        $go = StudentGoal::create(['user_id' => $b->id, 'title' => 'B goal']);
        $re = StudentReminder::create(['user_id' => $b->id, 'title' => 'B rem', 'remind_at' => now()->addDay(), 'channel' => StudentReminder::CHANNEL_IN_APP]);

        $this->as($a);
        foreach (['assignments' => $as->id, 'goals' => $go->id, 'reminders' => $re->id] as $r => $id) {
            $this->getJson("/api/v1/assistant/$r/$id")->assertStatus(404);
            $this->putJson("/api/v1/assistant/$r/$id", ['title' => 'hijack'])->assertStatus(404);
            $this->deleteJson("/api/v1/assistant/$r/$id")->assertStatus(404);
            $this->assertSame([], $this->getJson("/api/v1/assistant/$r")->json('data'), "$r list must not show another user's rows");
        }
        $this->postJson('/api/v1/assistant/assignments', ['title' => 'x', 'course_id' => $courseB->id])->assertStatus(422);
        $this->assertSame('B task', $as->fresh()->title);
    }

    public function test_goal_validation_and_crud(): void
    {
        $this->as($this->student());
        $this->postJson('/api/v1/assistant/goals', [])->assertStatus(422)->assertJsonValidationErrors(['title']);
        $this->postJson('/api/v1/assistant/goals', ['title' => 'g', 'target' => 0])->assertStatus(422);
        $this->postJson('/api/v1/assistant/goals', ['title' => 'g', 'period' => 'decade'])->assertStatus(422);
        $this->postJson('/api/v1/assistant/goals', ['title' => 'g', 'progress' => -1])->assertStatus(422);
        $id = $this->postJson('/api/v1/assistant/goals', ['title' => 'Read', 'target' => 10, 'progress' => 2, 'period' => StudentGoal::PERIODS[0]])->assertStatus(201)->json('goal.id');
        $this->putJson("/api/v1/assistant/goals/$id", ['progress' => 5])->assertOk()->assertJsonPath('goal.progress', 5)->assertJsonPath('goal.title', 'Read')->assertJsonPath('goal.target', 10);
        $this->deleteJson("/api/v1/assistant/goals/$id")->assertOk();
        $this->assertSame(0, StudentGoal::count());
    }

    public function test_reminders_keep_their_relation_on_a_partial_update_and_refuse_foreign_targets(): void
    {
        $me = $this->student(); $other = $this->student('o@example.com');
        $this->as($me);
        $task = StudentAssignment::create(['user_id' => $me->id, 'title' => 'Essay', 'status' => 'pending']);
        $foreign = StudentAssignment::create(['user_id' => $other->id, 'title' => 'Foreign', 'status' => 'pending']);

        $this->postJson('/api/v1/assistant/reminders', [])->assertStatus(422);
        $this->postJson('/api/v1/assistant/reminders', ['title' => 'r', 'remind_at' => 'not a date'])->assertStatus(422);
        $this->postJson('/api/v1/assistant/reminders', ['title' => 'r', 'remind_at' => now()->addDay()->toIso8601String(), 'related_type' => 'assignment'])->assertStatus(422);
        $this->postJson('/api/v1/assistant/reminders', ['title' => 'r', 'remind_at' => now()->addDay()->toIso8601String(), 'related_type' => 'user', 'related_id' => 1])->assertStatus(422);
        $this->postJson('/api/v1/assistant/reminders', ['title' => 'r', 'remind_at' => now()->addDay()->toIso8601String(), 'related_type' => 'assignment', 'related_id' => $foreign->id])->assertStatus(404);

        $r = $this->postJson('/api/v1/assistant/reminders', ['title' => 'Start essay', 'remind_at' => now()->addDay()->toIso8601String(), 'related_type' => 'assignment', 'related_id' => $task->id, 'channel' => 'email'])->assertStatus(201);
        $this->assertSame(StudentReminder::CHANNEL_IN_APP, StudentReminder::find($r->json('reminder.id'))->channel, 'the channel cannot be chosen by the client in this phase');

        $this->putJson('/api/v1/assistant/reminders/'.$r->json('reminder.id'), ['title' => 'Renamed'])->assertOk();
        $row = StudentReminder::find($r->json('reminder.id'));
        $this->assertSame('Renamed', $row->title);
        $this->assertSame($task->id, (int) $row->related_id, 'renaming a reminder must not drop its link to the assignment');
        $this->assertSame(StudentAssignment::class, $row->related_type);
    }

    public function test_due_reminders_are_delivered_once_and_future_or_foreign_ones_are_not(): void
    {
        $me = $this->student(); $other = $this->student('o2@example.com');
        $due = StudentReminder::create(['user_id' => $me->id, 'title' => 'Due now', 'remind_at' => now()->subMinute(), 'channel' => StudentReminder::CHANNEL_IN_APP]);
        $future = StudentReminder::create(['user_id' => $me->id, 'title' => 'Tomorrow', 'remind_at' => now()->addDay(), 'channel' => StudentReminder::CHANNEL_IN_APP]);
        $done = StudentReminder::create(['user_id' => $other->id, 'title' => 'Already sent', 'remind_at' => now()->subHour(), 'channel' => StudentReminder::CHANNEL_IN_APP, 'sent_at' => now()->subMinutes(30)]);

        (new DispatchDueRemindersJob)->handle();
        (new DispatchDueRemindersJob)->handle();   // overlapping schedule run: no duplicate

        $this->assertNotNull($due->fresh()->sent_at);
        $this->assertNull($future->fresh()->sent_at);
        $this->assertSame(1, AppNotification::where('user_id', $me->id)->where('title', 'Due now')->count(), 'delivered exactly once');
        $this->assertSame(0, AppNotification::where('user_id', $other->id)->count(), 'an already-sent reminder is not sent again');
        $this->assertSame(0, AppNotification::where('title', 'Tomorrow')->count());
    }

    public function test_assistant_preferences_defaults_consent_and_withdrawal(): void
    {
        $me = $this->student();
        $this->as($me);
        $p = $this->getJson('/api/v1/assistant/preferences')->assertOk()->json('preferences');
        $this->assertTrue($p['personal_context_enabled']);
        $this->assertFalse($p['wellbeing_suggestions_enabled']);
        $this->assertNull($p['wellbeing_consented_at']);

        $this->putJson('/api/v1/assistant/preferences', ['wellbeing_suggestions_enabled' => true])->assertOk()->assertJsonPath('preferences.wellbeing_suggestions_enabled', false);   // consent endpoint is required
        $this->putJson('/api/v1/assistant/preferences', ['personal_context_enabled' => 'maybe'])->assertStatus(422);
        $this->postJson('/api/v1/assistant/preferences/wellbeing-consent', [])->assertStatus(422);
        $this->postJson('/api/v1/assistant/preferences/wellbeing-consent', ['consented' => true])->assertOk()->assertJsonPath('preferences.wellbeing_suggestions_enabled', true);
        $this->assertNotNull($this->getJson('/api/v1/assistant/preferences')->json('preferences.wellbeing_consented_at'));
        $this->putJson('/api/v1/assistant/preferences', ['wellbeing_suggestions_enabled' => false])->assertOk()->assertJsonPath('preferences.wellbeing_consented_at', null);
        $this->putJson('/api/v1/assistant/preferences', ['personal_context_enabled' => false])->assertOk()->assertJsonPath('preferences.personal_context_enabled', false);

        $this->as($this->student('p2@example.com'));
        $this->assertTrue($this->getJson('/api/v1/assistant/preferences')->json('preferences.personal_context_enabled'), "another user's preferences are separate");
    }

    public function test_the_data_export_is_throttled_to_three_per_hour(): void
    {
        $this->as($this->student('throttle@example.com'));
        for ($i = 0; $i < 3; $i++) {
            $this->get('/api/v1/profile/export')->assertOk();
        }
        $this->getJson('/api/v1/profile/export')->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_the_data_export_contains_only_the_owners_data_including_the_planner_and_no_secrets(): void
    {
        $me = $this->student('export@example.com'); $other = $this->student('x@example.com');
        StudentAssignment::create(['user_id' => $me->id, 'title' => 'My essay', 'status' => 'pending']);
        StudentGoal::create(['user_id' => $me->id, 'title' => 'My goal']);
        StudentReminder::create(['user_id' => $me->id, 'title' => 'My reminder', 'remind_at' => now()->addDay(), 'channel' => StudentReminder::CHANNEL_IN_APP]);
        StudentAssignment::create(['user_id' => $other->id, 'title' => 'SECRET other essay', 'status' => 'pending']);
        $this->as($me);
        $res = $this->get('/api/v1/profile/export')->assertOk();
        $body = $res->streamedContent();
        $json = json_decode($body, true);
        $this->assertSame('export@example.com', $json['profile']['email']);
        $this->assertStringNotContainsString('SECRET other essay', $body);
        $this->assertStringNotContainsString('x@example.com', $body);
        $this->assertStringNotContainsStringIgnoringCase('password', $body);
        $this->assertStringNotContainsString('remember_token', $body);
        $this->assertStringContainsString('My essay', $body, 'the planner data of the owner is part of the export');
        $this->assertStringContainsString('My goal', $body);
        $this->assertStringContainsString('My reminder', $body);
        $this->assertArrayHasKey('assistant_preferences', $json);
    }
}
