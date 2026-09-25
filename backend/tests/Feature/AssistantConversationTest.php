<?php

namespace Tests\Feature;

use App\Models\AssistantConversation;
use App\Models\User;
use App\Services\AiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Assistant chats are saved per student, resumed by id, and deletable. */
class AssistantConversationTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email = 'student@example.com'): User
    {
        return User::create(['name' => 'Student', 'email' => $email, 'password' => 'password', 'role' => 'student', 'locale' => 'he']);
    }

    private function fakeAi(string ...$answers): void
    {
        $this->mock(AiService::class, function ($mock) use ($answers) {
            $expectation = $mock->shouldReceive('answerQuestion');
            foreach ($answers as $answer) {
                $expectation->andReturn($answer);
            }
        });
    }

    public function test_a_chat_is_saved_and_continued_with_its_own_context(): void
    {
        $user = $this->makeUser();
        $this->mock(AiService::class, function ($mock) {
            $mock->shouldReceive('answerQuestion')
                ->once()
                ->withArgs(fn (string $context, string $question) => ! str_contains($context, 'Conversation so far') && $question === 'How do I make a quiz?')
                ->andReturn('Open Study tools.');
            $mock->shouldReceive('answerQuestion')
                ->once()
                // The second turn is answered with the saved first turn as context.
                ->withArgs(fn (string $context) => str_contains($context, 'Student: How do I make a quiz?') && str_contains($context, 'Assistant: Open Study tools.'))
                ->andReturn('Yes, from any summary.');
        });

        $first = $this->actingAs($user)->postJson('/api/v1/assistant/chat', ['message' => 'How do I make a quiz?', 'locale' => 'en'])
            ->assertOk()
            ->assertJsonPath('answer', 'Open Study tools.')
            ->assertJsonPath('title', 'How do I make a quiz?')
            ->json();

        $this->actingAs($user)->postJson('/api/v1/assistant/chat', ['message' => 'From a summary too?', 'conversation_id' => $first['conversation_id']])
            ->assertOk()
            ->assertJsonPath('conversation_id', $first['conversation_id']);

        $this->assertSame(1, AssistantConversation::count());
        $this->assertCount(4, AssistantConversation::first()->messages);
    }

    public function test_the_answer_is_asked_for_in_the_ui_language(): void
    {
        $user = $this->makeUser();
        $this->mock(AiService::class, function ($mock) {
            $mock->shouldReceive('answerQuestion')
                ->once()
                ->withArgs(fn (string $context) => str_contains($context, 'if unclear, use Hebrew') && str_contains($context, 'Never use markdown headings'))
                ->andReturn('פתחו את כלי הלמידה.');
        });

        $this->actingAs($user)->postJson('/api/v1/assistant/chat', ['message' => 'איך יוצרים בוחן?', 'locale' => 'he'])->assertOk();
    }

    public function test_chats_are_listed_read_and_deleted_only_by_their_owner(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser('other@example.com');
        $this->fakeAi('Answer one', 'Answer two');

        $this->actingAs($owner)->postJson('/api/v1/assistant/chat', ['message' => 'First question'])->assertOk();
        $id = $this->actingAs($owner)->postJson('/api/v1/assistant/chat', ['message' => 'Second question'])->assertOk()->json('conversation_id');

        $this->actingAs($owner)->getJson('/api/v1/assistant/conversations')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.message_count', 2);

        $this->actingAs($owner)->getJson("/api/v1/assistant/conversations/{$id}")
            ->assertOk()
            ->assertJsonPath('conversation.messages.0.role', 'user')
            ->assertJsonPath('conversation.messages.0.text', 'Second question');

        $this->actingAs($other)->getJson("/api/v1/assistant/conversations/{$id}")->assertNotFound();
        $this->actingAs($other)->deleteJson("/api/v1/assistant/conversations/{$id}")->assertNotFound();
        $this->actingAs($other)->postJson('/api/v1/assistant/chat', ['message' => 'Hijack', 'conversation_id' => $id])->assertNotFound();

        $this->actingAs($owner)->deleteJson("/api/v1/assistant/conversations/{$id}")->assertOk();
        $this->assertSame(1, AssistantConversation::count());
    }
}
