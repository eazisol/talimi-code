<?php

namespace Tests\Feature;

use App\Jobs\DispatchDueRemindersJob;
use App\Models\StudentReminder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class B9ReminderOptOutTest extends TestCase
{
    use RefreshDatabase;

    public function test_opted_out_student_gets_no_delivery_and_can_opt_back_in(): void
    {
        $me = User::create(['name' => 'Opt', 'email' => 'optout@example.com', 'password' => 'password', 'role' => 'student', 'locale' => 'en']);
        $other = User::create(['name' => 'Other', 'email' => 'other-optin@example.com', 'password' => 'password', 'role' => 'student', 'locale' => 'en']);
        Sanctum::actingAs($me);

        $this->getJson('/api/v1/assistant/preferences')->assertOk()->assertJsonPath('preferences.reminders_enabled', true);
        $this->putJson('/api/v1/assistant/preferences', ['reminders_enabled' => 'nope'])->assertStatus(422);
        $this->putJson('/api/v1/assistant/preferences', ['reminders_enabled' => false])
            ->assertOk()->assertJsonPath('preferences.reminders_enabled', false);

        $mine = StudentReminder::create(['user_id' => $me->id, 'title' => 'Mine', 'remind_at' => now()->subMinute(), 'channel' => 'in_app']);
        $theirs = StudentReminder::create(['user_id' => $other->id, 'title' => 'Theirs', 'remind_at' => now()->subMinute(), 'channel' => 'in_app']);

        (new DispatchDueRemindersJob)->handle();
        $this->assertNull($mine->fresh()->sent_at);
        $this->assertNotNull($theirs->fresh()->sent_at);

        $this->putJson('/api/v1/assistant/preferences', ['reminders_enabled' => true])->assertOk();
        (new DispatchDueRemindersJob)->handle();
        $this->assertNotNull($mine->fresh()->sent_at);
    }
}
