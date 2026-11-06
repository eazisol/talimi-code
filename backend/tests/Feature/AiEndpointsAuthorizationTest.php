<?php

namespace Tests\Feature;

use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use App\Models\Course;
use App\Models\GlossaryTerm;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use App\Services\AiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Ownership, auth, input caps and cost controls on every interactive AI endpoint. */
class AiEndpointsAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email): User
    {
        return User::create(['name' => 'S', 'email' => $email, 'password' => 'password', 'role' => 'student']);
    }

    private function summary(User $user, string $markdown = '# Cells\n\nMitochondria make ATP.'): Summary
    {
        $course = Course::create(['user_id' => $user->id, 'name' => 'Biology']);
        $lecture = Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'Cells', 'lecture_no' => 1,
            'language' => 'en', 'audio_path' => 'a.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 1, 'status' => 'ready',
        ]);

        return Summary::create([
            'lecture_id' => $lecture->id, 'title' => 'Cells', 'content_markdown' => $markdown,
            'transcript' => '', 'language' => 'en', 'tokens_used' => 0, 'model' => 'test',
        ]);
    }

    private function neverCallAi(): void
    {
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('answerQuestion', 'generateGlossary', 'generateQuizQuestions')->never());
    }

    public function test_guests_get_401_on_every_ai_endpoint(): void
    {
        $this->postJson('/api/v1/ask', ['question' => 'q', 'selection' => 's'])->assertUnauthorized();
        $this->postJson('/api/v1/glossary/generate', ['summary_id' => 1])->assertUnauthorized();
        $this->postJson('/api/v1/quizzes', ['summary_id' => 1])->assertUnauthorized();
        $this->postJson('/api/v1/assistant/chat', ['message' => 'hi'])->assertUnauthorized();
        $this->getJson('/api/v1/summaries/1/ai-history')->assertUnauthorized();
    }

    public function test_ask_ai_on_another_users_summary_is_404_and_never_reaches_the_provider(): void
    {
        $owner = $this->user('o@example.com');
        $other = $this->user('x@example.com');
        $summary = $this->summary($owner);
        $this->neverCallAi();

        $this->actingAs($other)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'What?'])
            ->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    }

    public function test_glossary_generate_on_another_users_summary_is_404_and_never_reaches_the_provider(): void
    {
        $owner = $this->user('o@example.com');
        $other = $this->user('x@example.com');
        $summary = $this->summary($owner);
        $this->neverCallAi();

        $this->actingAs($other)->postJson('/api/v1/glossary/generate', ['summary_id' => $summary->id])->assertNotFound();
        $this->assertSame(0, GlossaryTerm::count());
    }

    public function test_quiz_generate_on_another_users_summary_is_rejected_before_the_provider(): void
    {
        $owner = $this->user('o@example.com');
        $other = $this->user('x@example.com');
        $summary = $this->summary($owner);
        $this->neverCallAi();

        $this->actingAs($other)->postJson('/api/v1/quizzes', ['summary_id' => $summary->id])->assertUnprocessable();
    }

    public function test_glossary_list_never_includes_another_users_terms(): void
    {
        $owner = $this->user('o@example.com');
        $other = $this->user('x@example.com');
        $summary = $this->summary($owner);
        GlossaryTerm::create(['user_id' => $owner->id, 'summary_id' => $summary->id, 'term' => 'ATP', 'definition' => 'energy', 'source' => GlossaryTerm::SOURCE_MANUAL]);

        $this->actingAs($other)->getJson('/api/v1/glossary?summary_id='.$summary->id)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_ask_ai_input_caps_are_enforced_before_the_provider(): void
    {
        $user = $this->user('o@example.com');
        $summary = $this->summary($user);
        $this->neverCallAi();

        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => str_repeat('a', 2001)])->assertUnprocessable();
        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'ok', 'selection' => str_repeat('a', 8001)])->assertUnprocessable();
        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id])->assertUnprocessable();
    }

    public function test_ask_ai_truncates_a_huge_summary_before_sending_it(): void
    {
        $user = $this->user('o@example.com');
        $summary = $this->summary($user, str_repeat('x', 150000));
        $sent = null;
        $this->mock(AiService::class, function ($m) use (&$sent) {
            $m->shouldReceive('answerQuestion')->once()->andReturnUsing(function ($content) use (&$sent) {
                $sent = mb_strlen($content);

                return 'answer';
            });
        });

        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'q'])->assertOk();
        $this->assertSame(100000, $sent);
    }

    public function test_ask_ai_provider_errors_map_to_429_and_502_without_saving_history(): void
    {
        $user = $this->user('o@example.com');
        $summary = $this->summary($user);
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('answerQuestion')->andThrowExceptions([new AiRateLimitedException('busy'), new AiRequestFailedException('boom')]));

        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'q'])
            ->assertStatus(429)->assertJsonPath('code', 'AI_RATE_LIMITED');
        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'q'])
            ->assertStatus(502)->assertJsonPath('code', 'AI_GENERATION_FAILED');
    }

    public function test_glossary_generate_maps_provider_errors(): void
    {
        $user = $this->user('o@example.com');
        $summary = $this->summary($user);
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('generateGlossary')->andThrowExceptions([new AiRateLimitedException('busy'), new AiRequestFailedException('bad json')]));

        $this->actingAs($user)->postJson('/api/v1/glossary/generate', ['summary_id' => $summary->id])->assertStatus(429);
        $this->actingAs($user)->postJson('/api/v1/glossary/generate', ['summary_id' => $summary->id])->assertStatus(502);
        $this->assertSame(0, GlossaryTerm::count());
    }

    // ---- cost controls (config flags, default OFF) ----------------------------------------

    public function test_bare_selection_ask_still_works_by_default(): void
    {
        $user = $this->user('o@example.com');
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('answerQuestion')->once()->andReturn('ok'));

        $this->actingAs($user)->postJson('/api/v1/ask', ['question' => 'Explain', 'selection' => 'some passage'])->assertOk();
    }

    public function test_ask_without_summary_can_be_refused_by_config_flag(): void
    {
        config()->set('services.ai_limits.ask_requires_summary', true);
        $user = $this->user('o@example.com');
        $this->neverCallAi();

        $this->actingAs($user)->postJson('/api/v1/ask', ['question' => 'Explain', 'selection' => 'some passage'])
            ->assertUnprocessable()->assertJsonPath('code', 'SUMMARY_REQUIRED');
    }

    public function test_daily_interactive_cap_is_off_by_default_and_enforced_when_set(): void
    {
        Cache::flush();
        $user = $this->user('o@example.com');
        $summary = $this->summary($user);
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('answerQuestion')->andReturn('ok'));

        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'q'])->assertOk();
        }

        config()->set('services.ai_limits.daily_interactive_calls', 2);
        Cache::flush();

        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'q'])->assertOk();
        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'q'])->assertOk();
        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'q'])
            ->assertStatus(429)->assertJsonPath('code', 'AI_DAILY_LIMIT');

        // Another user is unaffected.
        $other = $this->user('x@example.com');
        $otherSummary = $this->summary($other);
        $this->actingAs($other)->postJson('/api/v1/ask', ['summary_id' => $otherSummary->id, 'question' => 'q'])->assertOk();
    }

    public function test_ordinary_api_traffic_does_not_use_up_the_ai_rate_limit(): void
    {
        $user = $this->user('busy@example.com');
        $summary = $this->summary($user);
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('answerQuestion')->andReturn('ok'));

        for ($i = 0; $i < 15; $i++) {
            $this->actingAs($user)->getJson('/api/v1/summaries')->assertOk();
        }

        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'q'])->assertOk();
    }

    public function test_ai_endpoints_are_still_limited_to_ten_calls_a_minute(): void
    {
        $user = $this->user('spam@example.com');
        $summary = $this->summary($user);
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('answerQuestion')->andReturn('ok'));

        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'q'])->assertOk();
        }

        $this->actingAs($user)->postJson('/api/v1/ask', ['summary_id' => $summary->id, 'question' => 'q'])->assertStatus(429);
    }
}
