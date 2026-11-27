<?php

namespace Tests\Feature;

use App\Exceptions\AiNotConfiguredException;
use App\Exceptions\AiRequestFailedException;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\SummaryAiQuestion;
use App\Models\User;
use App\Services\AiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CM-B3-01..13 — Persistent chatbot panel: thread follow-ups, rewrite action,
 * graph action, ownership (IDOR), plan limits, and AI-not-configured path.
 */
class AskAiChatPanelTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email = 'student@example.com'): User
    {
        return User::create(['name' => 'Student', 'email' => $email, 'password' => 'password', 'role' => 'student']);
    }

    private function makeSummary(User $user, string $content = '# Cells\n\nMitochondria make ATP.'): Summary
    {
        $course  = Course::create(['user_id' => $user->id, 'name' => 'Biology']);
        $lecture = Lecture::create([
            'user_id'     => $user->id,
            'course_id'   => $course->id,
            'title'       => 'Cells',
            'lecture_no'  => 1,
            'language'    => 'en',
            'audio_path'  => 'a.mp3',
            'audio_mime'  => 'audio/mpeg',
            'audio_size'  => 1,
            'status'      => 'ready',
        ]);

        return Summary::create([
            'lecture_id'       => $lecture->id,
            'title'            => 'Cells',
            'content_markdown' => $content,
            'transcript'       => '',
            'language'         => 'en',
            'tokens_used'      => 0,
            'model'            => 'test',
        ]);
    }

    // -------------------------------------------------------------------------
    // Thread / follow-up (CM-B3-04)
    // -------------------------------------------------------------------------

    public function test_first_ask_returns_history_id_and_null_thread(): void
    {
        $user    = $this->makeUser();
        $summary = $this->makeSummary($user);
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('answerQuestion')->once()->andReturn('ATP is energy.'));

        $response = $this->actingAs($user)->postJson('/api/v1/ask', [
            'summary_id' => $summary->id,
            'question'   => 'What is ATP?',
        ]);

        $response->assertOk()
            ->assertJsonPath('answer', 'ATP is energy.')
            ->assertJsonStructure(['history_id', 'thread_id']);

        $this->assertNull($response->json('thread_id'));
        $this->assertNotNull($response->json('history_id'));
    }

    public function test_follow_up_with_thread_id_uses_context_path(): void
    {
        $user    = $this->makeUser();
        $summary = $this->makeSummary($user);

        // Seed the initial turn.
        $first = SummaryAiQuestion::create([
            'user_id'    => $user->id,
            'summary_id' => $summary->id,
            'question'   => 'What is ATP?',
            'answer'     => 'ATP is energy.',
            'action'     => 'ask',
        ]);

        $this->mock(AiService::class, function ($m) {
            $m->shouldReceive('answerQuestionWithContext')->once()->andReturn('Mitochondria produce it.');
            $m->shouldNotReceive('answerQuestion');
        });

        $response = $this->actingAs($user)->postJson('/api/v1/ask', [
            'summary_id' => $summary->id,
            'question'   => 'Who produces it?',
            'thread_id'  => $first->id,
        ]);

        $response->assertOk()
            ->assertJsonPath('answer', 'Mitochondria produce it.')
            ->assertJsonPath('thread_id', $first->id);
    }

    public function test_another_user_cannot_supply_a_thread_id_from_a_different_owner(): void
    {
        $owner    = $this->makeUser('owner@example.com');
        $attacker = $this->makeUser('attacker@example.com');

        $ownerSummary = $this->makeSummary($owner);
        // Attacker has their own summary so they can reach the ask endpoint.
        $attackerSummary = $this->makeSummary($attacker);

        // Owner's history entry that the attacker tries to use as thread context.
        $ownerEntry = SummaryAiQuestion::create([
            'user_id'    => $owner->id,
            'summary_id' => $ownerSummary->id,
            'question'   => 'Secret Q?',
            'answer'     => 'Secret A.',
            'action'     => 'ask',
        ]);

        // The backend scopes thread lookup to (user_id + summary_id), so the attacker's
        // attempt is silently treated as an empty thread (no context leak) and falls back
        // to the plain ask path.
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('answerQuestion')->once()->andReturn('Safe answer.'));

        $response = $this->actingAs($attacker)->postJson('/api/v1/ask', [
            'summary_id' => $attackerSummary->id,
            'question'   => 'Leak it.',
            'thread_id'  => $ownerEntry->id,  // cross-user thread id
        ]);

        $response->assertOk()->assertJsonPath('answer', 'Safe answer.');
    }

    // -------------------------------------------------------------------------
    // Rewrite action (CM-B3-06, CM-B3-08)
    // -------------------------------------------------------------------------

    public function test_rewrite_action_returns_proposal_and_saves_it(): void
    {
        $user    = $this->makeUser();
        $summary = $this->makeSummary($user);

        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('rewritePassage')
            ->once()
            ->andReturn(['original' => 'ATP is stuff.', 'proposed' => 'ATP is the cell\'s primary energy currency.']));

        $response = $this->actingAs($user)->postJson('/api/v1/ask', [
            'summary_id'  => $summary->id,
            'question'    => 'Make it clearer',
            'selection'   => 'ATP is stuff.',
            'action'      => 'rewrite',
        ]);

        $response->assertOk()
            ->assertJsonPath('action', 'rewrite')
            ->assertJsonPath('proposal.original', 'ATP is stuff.')
            ->assertJsonPath('proposal.proposed', 'ATP is the cell\'s primary energy currency.')
            ->assertJsonStructure(['history_id']);

        $saved = SummaryAiQuestion::first();
        $this->assertSame('rewrite', $saved->action);
        $this->assertNotNull($saved->proposal);
    }

    public function test_rewrite_without_selection_returns_422(): void
    {
        $user    = $this->makeUser();
        $summary = $this->makeSummary($user);

        $this->actingAs($user)->postJson('/api/v1/ask', [
            'summary_id' => $summary->id,
            'question'   => 'Improve it',
            'action'     => 'rewrite',
            // no selection
        ])->assertStatus(422)->assertJsonPath('code', 'SELECTION_REQUIRED');
    }

    // -------------------------------------------------------------------------
    // Graph action (CM-B3-07)
    // -------------------------------------------------------------------------

    public function test_graph_action_returns_proposal_when_data_found(): void
    {
        $user    = $this->makeUser();
        $summary = $this->makeSummary($user, 'Efficiency: Mitochondria 95%, Nucleus 5%.');

        $graphProposal = [
            'type'   => 'bar',
            'title'  => 'Cellular Efficiency',
            'labels' => ['Mitochondria', 'Nucleus'],
            'data'   => [95, 5],
        ];

        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('suggestGraph')
            ->once()
            ->andReturn($graphProposal));

        $response = $this->actingAs($user)->postJson('/api/v1/ask', [
            'summary_id' => $summary->id,
            'question'   => 'Show a graph',
            'action'     => 'graph',
        ]);

        $response->assertOk()
            ->assertJsonPath('action', 'graph')
            ->assertJsonPath('proposal.type', 'bar')
            ->assertJsonPath('proposal.labels.0', 'Mitochondria');
    }

    public function test_graph_action_returns_null_proposal_when_no_data(): void
    {
        $user    = $this->makeUser();
        $summary = $this->makeSummary($user, 'Mitochondria make ATP. Nucleus holds DNA.');

        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('suggestGraph')
            ->once()
            ->andReturn(null));

        $response = $this->actingAs($user)->postJson('/api/v1/ask', [
            'summary_id' => $summary->id,
            'question'   => 'Show a graph',
            'action'     => 'graph',
        ]);

        $response->assertOk()
            ->assertJsonPath('action', 'graph')
            ->assertJsonPath('proposal', null);

        // No history row saved when nothing was generated.
        $this->assertSame(0, SummaryAiQuestion::count());
    }

    // -------------------------------------------------------------------------
    // Ownership / IDOR (CM-B3-10)
    // -------------------------------------------------------------------------

    public function test_another_user_cannot_ask_about_someone_elses_summary(): void
    {
        $owner  = $this->makeUser('owner@example.com');
        $other  = $this->makeUser('other@example.com');
        $summary = $this->makeSummary($owner);

        $this->actingAs($other)->postJson('/api/v1/ask', [
            'summary_id' => $summary->id,
            'question'   => 'Leak?',
        ])->assertStatus(404);
    }

    public function test_another_user_cannot_view_ai_history_of_a_different_owner(): void
    {
        $owner  = $this->makeUser('owner2@example.com');
        $other  = $this->makeUser('other2@example.com');
        $summary = $this->makeSummary($owner);
        SummaryAiQuestion::create(['user_id' => $owner->id, 'summary_id' => $summary->id, 'question' => 'Q', 'answer' => 'A']);

        $this->actingAs($other)->getJson("/api/v1/summaries/{$summary->id}/ai-history")
            ->assertNotFound();
    }

    public function test_another_user_cannot_delete_ai_history_of_a_different_owner(): void
    {
        $owner  = $this->makeUser('owner3@example.com');
        $other  = $this->makeUser('other3@example.com');
        $summary = $this->makeSummary($owner);
        $entry   = SummaryAiQuestion::create(['user_id' => $owner->id, 'summary_id' => $summary->id, 'question' => 'Q', 'answer' => 'A']);

        $this->actingAs($other)->deleteJson("/api/v1/summaries/{$summary->id}/ai-history/{$entry->id}")
            ->assertNotFound();

        $this->assertSame(1, SummaryAiQuestion::count());
    }

    // -------------------------------------------------------------------------
    // Plan limits (CM-B3-09)
    // -------------------------------------------------------------------------

    public function test_daily_limit_is_enforced_when_configured(): void
    {
        config(['services.ai_limits.daily_interactive_calls' => 1]);
        $user    = $this->makeUser();
        $summary = $this->makeSummary($user);
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('answerQuestion')->once()->andReturn('OK'));

        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'First'])->assertOk();
        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'Second'])->assertStatus(429);
    }

    // -------------------------------------------------------------------------
    // AI not configured (CM-B3-11)
    // -------------------------------------------------------------------------

    public function test_ai_not_configured_returns_503_not_a_crash(): void
    {
        $user    = $this->makeUser();
        $summary = $this->makeSummary($user);
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('answerQuestion')
            ->andThrow(AiNotConfiguredException::make()));

        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'Anything?'])
            ->assertStatus(503)
            ->assertJsonPath('code', AiNotConfiguredException::CODE);
    }

    // -------------------------------------------------------------------------
    // History row contains new fields (CM-B3-03)
    // -------------------------------------------------------------------------

    public function test_history_includes_action_and_thread_fields(): void
    {
        $user    = $this->makeUser();
        $summary = $this->makeSummary($user);
        SummaryAiQuestion::create([
            'user_id'    => $user->id,
            'summary_id' => $summary->id,
            'question'   => 'Q?',
            'answer'     => 'A.',
            'action'     => 'ask',
            'thread_id'  => null,
        ]);

        $this->actingAs($user)->getJson("/api/v1/summaries/{$summary->id}/ai-history")
            ->assertOk()
            ->assertJsonPath('data.0.action', 'ask')
            ->assertJsonPath('data.0.thread_id', null);
    }
}
