<?php

namespace Tests\Feature;

use App\Jobs\DispatchDueRemindersJob;
use App\Models\AppNotification;
use App\Models\MentorProfile;
use App\Models\StudentAssignment;
use App\Models\StudentGoal;
use App\Models\StudentReminder;
use App\Models\User;
use App\Models\UserAssistantPreference;
use App\Services\AiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Batch 11 verification: planner status/progress/snooze/dismiss, reminder opt-out, assistant context gating, mentor handoff links, mentor q filter. */
class B11PlannerAssistantVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function student(string $email = 'v@example.com', string $name = 'Vera Student'): User
    {
        return User::create(['name' => $name, 'email' => $email, 'password' => 'password', 'role' => 'student', 'locale' => 'en']);
    }

    private function provider(string $name, bool $plan = true, bool $listed = true, string $status = 'approved', string $field = 'Maths'): MentorProfile
    {
        $u = User::create(['name' => $name, 'email' => uniqid().'@example.com', 'password' => 'password', 'role' => 'mentor']);
        $u->forceFill(['provider_plan_active' => $plan, 'provider_plan_activated_at' => $plan ? now() : null])->save();

        return MentorProfile::create([
            'user_id' => $u->id, 'slug' => 'p-'.$u->id, 'profession' => 'Tutor', 'field' => $field,
            'verification_status' => $status, 'is_listed' => $listed, 'timezone' => 'UTC',
        ]);
    }

    /** Runs a chat turn with a mocked AI and returns [response, capturedContext]. */
    private function chat(User $u, string $message): array
    {
        $captured = (object) ['ctx' => ''];
        $this->mock(AiService::class, function ($mock) use ($captured) {
            $mock->shouldReceive('answerQuestion')->andReturnUsing(function (string $ctx) use ($captured) {
                $captured->ctx = $ctx;

                return 'ok';
            });
        });
        Sanctum::actingAs($u);
        $res = $this->postJson('/api/v1/assistant/chat', ['message' => $message, 'locale' => 'en']);

        return [$res, $captured->ctx];
    }

    public function test_assignment_done_and_reopen_round_trip(): void
    {
        Sanctum::actingAs($this->student());
        $id = $this->postJson('/api/v1/assistant/assignments', ['title' => 'Essay'])->assertCreated()->json('assignment.id');
        $this->putJson("/api/v1/assistant/assignments/$id", ['status' => 'done'])->assertOk()->assertJsonPath('assignment.status', 'done');
        $this->putJson("/api/v1/assistant/assignments/$id", ['status' => 'pending'])->assertOk()->assertJsonPath('assignment.status', 'pending')->assertJsonPath('assignment.title', 'Essay');
        $this->putJson("/api/v1/assistant/assignments/$id", ['status' => 'bogus'])->assertStatus(422);
    }

    public function test_goal_plus_one_and_reached(): void
    {
        Sanctum::actingAs($this->student());
        $g = $this->postJson('/api/v1/assistant/goals', ['title' => 'Read', 'target' => 2, 'progress' => 0])->assertCreated()->json('goal');
        $this->putJson("/api/v1/assistant/goals/{$g['id']}", ['progress' => $g['progress'] + 1])->assertOk()->assertJsonPath('goal.progress', 1);
        $this->putJson("/api/v1/assistant/goals/{$g['id']}", ['progress' => 2])->assertOk()->assertJsonPath('goal.progress', 2)->assertJsonPath('goal.target', 2);
    }

    public function test_reminder_snooze_dismiss_and_pending_filter(): void
    {
        $me = $this->student();
        Sanctum::actingAs($me);
        $at = now()->addHour()->startOfSecond();
        $id = $this->postJson('/api/v1/assistant/reminders', ['title' => 'Call', 'remind_at' => $at->toIso8601String()])->assertCreated()->json('reminder.id');
        $sent = StudentReminder::create(['user_id' => $me->id, 'title' => 'Old', 'remind_at' => now()->subDay(), 'channel' => 'in_app', 'sent_at' => now()->subHours(23)]);

        $this->assertCount(1, $this->getJson('/api/v1/assistant/reminders?pending_only=1')->json('data'));
        $this->assertCount(2, $this->getJson('/api/v1/assistant/reminders')->json('data'));

        $new = $at->copy()->addDay();
        $this->putJson("/api/v1/assistant/reminders/$id", ['remind_at' => $new->toIso8601String()])->assertOk();
        $this->assertTrue(StudentReminder::find($id)->remind_at->equalTo($new), 'snooze moves remind_at');
        $this->assertNull(StudentReminder::find($id)->sent_at);

        // A snoozed pending reminder is not delivered before its new time.
        (new DispatchDueRemindersJob)->handle();
        $this->assertNull(StudentReminder::find($id)->sent_at);

        // Moving the time of a reminder that already fired re-arms it (snooze): it fires again only
        // once the new time has arrived, and not before.
        $this->putJson("/api/v1/assistant/reminders/{$sent->id}", ['remind_at' => now()->addHour()->toIso8601String()])->assertOk();
        $this->assertNull(StudentReminder::find($sent->id)->sent_at);
        (new DispatchDueRemindersJob)->handle();
        $this->assertSame(0, AppNotification::where('user_id', $me->id)->count());

        $this->deleteJson("/api/v1/assistant/reminders/$id")->assertOk();
        $this->getJson("/api/v1/assistant/reminders/$id")->assertNotFound();
        $this->assertDatabaseMissing('student_reminders', ['id' => $id]);
    }

    public function test_foreign_rows_are_404_for_partial_updates_and_progress(): void
    {
        $a = $this->student('fa@example.com');
        $b = $this->student('fb@example.com');
        $goal = StudentGoal::create(['user_id' => $b->id, 'title' => 'B', 'target' => 3]);
        $task = StudentAssignment::create(['user_id' => $b->id, 'title' => 'B', 'status' => 'pending']);
        $rem = StudentReminder::create(['user_id' => $b->id, 'title' => 'B', 'remind_at' => now()->addDay(), 'channel' => 'in_app']);
        Sanctum::actingAs($a);
        $this->putJson("/api/v1/assistant/goals/{$goal->id}", ['progress' => 3])->assertNotFound();
        $this->putJson("/api/v1/assistant/assignments/{$task->id}", ['status' => 'done'])->assertNotFound();
        $this->putJson("/api/v1/assistant/reminders/{$rem->id}", ['remind_at' => now()->addYear()->toIso8601String()])->assertNotFound();
        $this->deleteJson("/api/v1/assistant/reminders/{$rem->id}")->assertNotFound();
        $this->assertSame(0, (int) $goal->fresh()->progress);
        $this->assertSame('pending', $task->fresh()->status);
        $this->assertSame(1, StudentReminder::whereKey($rem->id)->count());
    }

    public function test_opt_out_is_per_user_and_independent_of_other_prefs(): void
    {
        $me = $this->student('oo@example.com');
        $other = $this->student('oo2@example.com');
        Sanctum::actingAs($me);
        $this->putJson('/api/v1/assistant/preferences', ['reminders_enabled' => false])->assertOk();
        $p = $this->getJson('/api/v1/assistant/preferences')->json('preferences');
        $this->assertFalse($p['reminders_enabled']);
        $this->assertTrue($p['personal_context_enabled'], 'opting out of reminders must not change personal context');
        $this->putJson('/api/v1/assistant/preferences', ['personal_context_enabled' => false])->assertOk();
        $this->assertFalse($this->getJson('/api/v1/assistant/preferences')->json('preferences.reminders_enabled'), 'unrelated update keeps the opt-out');
        $this->assertSame(1, UserAssistantPreference::count());
        Sanctum::actingAs($other);
        $this->assertTrue($this->getJson('/api/v1/assistant/preferences')->json('preferences.reminders_enabled'));
    }

    public function test_reminders_context_is_owner_scoped_bounded_and_gated(): void
    {
        $me = $this->student('c1@example.com');
        $other = $this->student('c2@example.com', 'Other Person');
        for ($i = 1; $i <= 8; $i++) {
            StudentReminder::create(['user_id' => $me->id, 'title' => "MyRem$i", 'remind_at' => now()->addHours($i), 'channel' => 'in_app']);
        }
        StudentReminder::create(['user_id' => $me->id, 'title' => 'AlreadySentRem', 'remind_at' => now()->addHour(), 'channel' => 'in_app', 'sent_at' => now()]);
        StudentReminder::create(['user_id' => $me->id, 'title' => 'AncientRem', 'remind_at' => now()->subDays(5), 'channel' => 'in_app']);
        StudentReminder::create(['user_id' => $other->id, 'title' => 'ForeignSecretRem', 'remind_at' => now()->addHour(), 'channel' => 'in_app']);

        [$res, $ctx] = $this->chat($me, 'How do I study?');
        $res->assertOk();
        $this->assertStringContainsString('Pending reminders:', $ctx);
        $this->assertStringContainsString('MyRem1', $ctx);
        $this->assertStringContainsString('MyRem5', $ctx);
        $this->assertStringNotContainsString('MyRem6', $ctx, 'capped at 5');
        $this->assertStringNotContainsString('ForeignSecretRem', $ctx);
        $this->assertStringNotContainsString('AlreadySentRem', $ctx);
        $this->assertStringNotContainsString('AncientRem', $ctx);

        UserAssistantPreference::updateOrCreate(['user_id' => $me->id], ['personal_context_enabled' => false]);
        [, $ctx2] = $this->chat($me, 'How do I study?');
        $this->assertStringNotContainsString('MyRem1', $ctx2, 'personal context off hides reminders');
        $this->assertStringNotContainsString('Pending reminders', $ctx2);
    }

    public function test_provider_handoff_uses_q_and_deep_links_only_public_exact_name(): void
    {
        Http::fake();
        $this->provider('Zainab Alharbi');
        $this->provider('Hidden Hamid', plan: false);
        $this->provider('Unlisted Ula', listed: false);
        $this->provider('Pending Pia', status: 'pending');
        $me = $this->student('h@example.com');

        [$res] = $this->chat($me, 'Please find me a tutor for Physics');
        $s = $res->assertOk()->json('suggestions.0');
        $this->assertSame('/mentors?q=Physics', $s['href']);
        $this->assertNull($s['book_href']);
        $this->assertSame('Physics', $s['filters']['q']);

        [$res] = $this->chat($me, 'Can I book a tutor named zainab alharbi?');
        $s = $res->json('suggestions.0');
        $slug = MentorProfile::whereHas('user', fn ($q) => $q->where('name', 'Zainab Alharbi'))->value('slug');
        $this->assertSame('/mentors/'.$slug, $s['href']);
        $this->assertSame('/mentors/'.$slug, $s['book_href']);

        foreach (['Hidden Hamid', 'Unlisted Ula', 'Pending Pia'] as $name) {
            [$res] = $this->chat($me, "I want a mentor called $name");
            $s = $res->json('suggestions.0');
            $this->assertNull($s['book_href'], "$name is not publicly visible");
            $this->assertStringStartsWith('/mentors', $s['href']);
            $this->assertStringNotContainsString('/mentors/p-', $s['href']);
        }

        [$res] = $this->chat($me, 'What is photosynthesis?');
        $this->assertNull($res->json('suggestions'));
        Http::assertNothingSent();
    }

    public function test_mentor_q_filter_matches_field_profession_and_name_for_public_only(): void
    {
        $this->provider('Alice Gauss', field: 'Quantum Physics');
        $b = $this->provider('Bob Tutor', field: 'History');
        $b->update(['profession' => 'Chemistry coach']);
        $this->provider('Hidden Physics', plan: false, field: 'Physics');
        $this->provider('Unlisted Physics', listed: false, field: 'Physics');

        $names = fn (string $q) => collect($this->getJson('/api/v1/mentors?q='.urlencode($q))->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['Alice Gauss'], $names('physics'));
        $this->assertSame(['Bob Tutor'], $names('chemistry'));
        $this->assertSame(['Alice Gauss'], $names('gauss'));
        $this->assertSame([], $names('nomatchxyz'));
        $this->assertCount(2, $this->getJson('/api/v1/mentors?q=')->json('data'));
    }
}
