<?php

namespace Tests\Feature;

use App\Exceptions\AiRequestFailedException;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\SummaryAiQuestion;
use App\Models\User;
use App\Services\AiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "Ask AI" on a summary keeps every exchange, listed newest first and deletable by its owner. */
class SummaryAiHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email = 'student@example.com'): User
    {
        return User::create(['name' => 'Student', 'email' => $email, 'password' => 'password', 'role' => 'student']);
    }

    private function makeSummary(User $user): Summary
    {
        $course = Course::create(['user_id' => $user->id, 'name' => 'Biology']);
        $lecture = Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'Cells', 'lecture_no' => 1,
            'language' => 'en', 'audio_path' => 'a.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 1, 'status' => 'ready',
        ]);

        return Summary::create([
            'lecture_id' => $lecture->id, 'title' => 'Cells', 'content_markdown' => '# Cells\n\nMitochondria make ATP.',
            'transcript' => '', 'language' => 'en', 'tokens_used' => 0, 'model' => 'test',
        ]);
    }

    public function test_asking_saves_the_exchange_and_history_lists_it_newest_first(): void
    {
        $user = $this->makeUser();
        $summary = $this->makeSummary($user);
        $this->mock(AiService::class, fn ($mock) => $mock->shouldReceive('answerQuestion')->andReturn('First answer', 'Second answer'));

        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'What makes ATP?'])
            ->assertOk()
            ->assertJsonPath('answer', 'First answer')
            ->assertJsonStructure(['history_id']);

        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'Explain simply', 'selection' => 'Mitochondria make ATP.'])
            ->assertOk();

        $this->actingAs($user)->getJson("/api/v1/summaries/{$summary->id}/ai-history")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.question', 'Explain simply')
            ->assertJsonPath('data.0.selection', 'Mitochondria make ATP.')
            ->assertJsonPath('data.0.answer', 'Second answer')
            ->assertJsonPath('data.1.question', 'What makes ATP?');
    }

    public function test_a_history_entry_can_be_deleted_only_by_its_owner(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser('other@example.com');
        $summary = $this->makeSummary($owner);
        $entry = SummaryAiQuestion::create(['user_id' => $owner->id, 'summary_id' => $summary->id, 'question' => 'Q', 'answer' => 'A']);

        $this->actingAs($other)->getJson("/api/v1/summaries/{$summary->id}/ai-history")->assertNotFound();
        $this->actingAs($other)->deleteJson("/api/v1/summaries/{$summary->id}/ai-history/{$entry->id}")->assertNotFound();
        $this->assertSame(1, SummaryAiQuestion::count());

        $this->actingAs($owner)->deleteJson("/api/v1/summaries/{$summary->id}/ai-history/{$entry->id}")->assertOk();
        $this->assertSame(0, SummaryAiQuestion::count());
    }

    public function test_a_failed_answer_is_not_saved(): void
    {
        $user = $this->makeUser();
        $summary = $this->makeSummary($user);
        $this->mock(AiService::class, fn ($mock) => $mock->shouldReceive('answerQuestion')->andThrow(new AiRequestFailedException('boom')));

        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'Anything?'])->assertStatus(502);
        $this->assertSame(0, SummaryAiQuestion::count());
    }
}
