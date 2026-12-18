<?php

namespace Tests\Feature;

use App\Events\ConversationMessageSent;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\MentorProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** Batch 12: 20 chat sends per minute per user on POST /conversations/{id}/messages. */
class B12MessageThrottleTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $email): User
    {
        return User::create(['name' => $email, 'email' => $email, 'password' => 'password', 'role' => $role])->fresh();
    }

    /** @return array{0: User, 1: User, 2: Conversation} */
    private function thread(string $tag): array
    {
        $mentor = $this->user('mentor', "m{$tag}@example.com");
        $mentor->forceFill(['provider_plan_active' => true, 'provider_plan_activated_at' => now()])->save();
        $profile = MentorProfile::create([
            'user_id' => $mentor->id, 'slug' => 'm-'.$mentor->id, 'profession' => 'Tutor',
            'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'UTC',
        ]);
        $student = $this->user('student', "s{$tag}@example.com");
        $c = Conversation::create(['student_id' => $student->id, 'mentor_id' => $mentor->id, 'mentor_profile_id' => $profile->id]);

        return [$student, $mentor, $c];
    }

    public function test_twenty_sends_pass_and_the_21st_is_rejected_without_side_effects(): void
    {
        [$student, , $c] = $this->thread('a');
        $url = "/api/v1/conversations/{$c->id}/messages";

        for ($i = 1; $i <= 20; $i++) {
            $this->actingAs($student)->postJson($url, ['body' => "m{$i}"])->assertCreated();
        }

        Event::fake([ConversationMessageSent::class]);
        $res = $this->actingAs($student)->postJson($url, ['body' => 'm21']);
        $res->assertStatus(429)
            ->assertJsonPath('code', 'MESSAGE_RATE_LIMITED')
            ->assertHeader('Retry-After');
        $this->assertGreaterThan(0, (int) $res->headers->get('Retry-After'));
        $this->assertGreaterThan(0, (int) $res->json('retry_after'));
        $this->assertStringContainsString('too fast', $res->json('message'));
        $this->assertSame(20, ConversationMessage::where('conversation_id', $c->id)->count());
        $this->assertDatabaseMissing('conversation_messages', ['body' => 'm21']);
        Event::assertNotDispatched(ConversationMessageSent::class);

        // Polling/read routes are not throttled by the send limiter.
        $this->actingAs($student)->getJson("/api/v1/conversations/{$c->id}/poll")->assertOk();
        $this->actingAs($student)->getJson("/api/v1/conversations/{$c->id}")->assertOk();
    }

    public function test_other_user_is_not_affected_and_limit_resets_after_a_minute(): void
    {
        [$student, $mentor, $c] = $this->thread('b');
        $url = "/api/v1/conversations/{$c->id}/messages";

        for ($i = 1; $i <= 20; $i++) {
            $this->actingAs($student)->postJson($url, ['body' => "m{$i}"])->assertCreated();
        }
        $this->actingAs($student)->postJson($url, ['body' => 'x'])->assertStatus(429);

        // The counterpart has their own bucket.
        $this->actingAs($mentor)->postJson($url, ['body' => 'reply'])->assertCreated();

        $this->travel(61)->seconds();
        $this->actingAs($student)->postJson($url, ['body' => 'again'])->assertCreated();
    }
}
