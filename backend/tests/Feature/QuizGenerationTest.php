<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lecture;
use App\Models\Quiz;
use App\Models\Summary;
use App\Models\User;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class QuizGenerationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.gemini.api_key', 'test-key');
        config()->set('services.gemini.summary_model', 'gemini-test');
    }

    private function makeUser(string $email = 'owner@example.com'): User
    {
        return User::create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
        ]);
    }

    private function makeSummary(User $user, array $attributes = []): Summary
    {
        $course = Course::create(['user_id' => $user->id, 'name' => 'Anatomy']);

        $lecture = Lecture::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => 'Lecture 1',
            'lecture_no' => 1,
            'language' => 'en',
            'audio_path' => 'audio/one.mp3',
            'audio_mime' => 'audio/mpeg',
            'audio_size' => 1024,
        ]);

        return Summary::create(array_merge([
            'lecture_id' => $lecture->id,
            'title' => 'Cell Biology',
            'content_markdown' => '# Notes'."\n".'The mitochondria produces ATP.',
            'language' => 'en',
            'model' => 'gemini-test',
        ], $attributes));
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $questions
     */
    private function fakeGeneratedQuestions(?array $questions = null): void
    {
        $questions ??= [
            [
                'question' => 'What does the mitochondria produce?',
                'options' => ['ATP', 'DNA', 'RNA', 'Lipids'],
                'correct_index' => 0,
                'explanation' => 'Mitochondria generate ATP through respiration.',
            ],
            [
                'question' => 'Which organelle is the powerhouse?',
                'options' => ['Nucleus', 'Mitochondria', 'Ribosome', 'Golgi'],
                'correct_index' => 1,
                'explanation' => 'The mitochondria is described as the powerhouse.',
            ],
        ];

        Http::fake(['*:generateContent' => $this->geminiResponse(json_encode($questions))]);
    }

    private function geminiResponse(string $text): PromiseInterface
    {
        return Http::response([
            'candidates' => [['content' => ['parts' => [['text' => $text]]]]],
            'usageMetadata' => ['totalTokenCount' => 900],
        ]);
    }

    public function test_it_generates_a_quiz_from_a_summary(): void
    {
        $this->fakeGeneratedQuestions();
        $user = $this->makeUser();
        $summary = $this->makeSummary($user);

        $response = $this->actingAs($user)
            ->postJson('/api/v1/quizzes', ['summary_id' => $summary->id])
            ->assertStatus(201)
            ->assertJsonPath('quiz.summary_id', $summary->id)
            ->assertJsonPath('quiz.status', 'ready')
            ->assertJsonCount(2, 'quiz.questions')
            ->assertJsonPath('quiz.questions.0.question', 'What does the mitochondria produce?')
            ->assertJsonPath('quiz.questions.0.options', ['ATP', 'DNA', 'RNA', 'Lipids'])
            ->assertJsonPath('quiz.questions.0.correct_index', 0)
            ->assertJsonPath('quiz.questions.1.correct_index', 1)
            ->assertJsonStructure([
                'quiz' => ['id', 'title', 'status', 'summary_id', 'folder_id', 'questions' => [
                    ['id', 'question', 'options', 'correct_index', 'explanation'],
                ]],
            ]);

        $quizId = $response->json('quiz.id');

        $this->assertDatabaseHas('quizzes', [
            'id' => $quizId,
            'user_id' => $user->id,
            'summary_id' => $summary->id,
            'status' => 'ready',
        ]);
        $this->assertDatabaseCount('quiz_questions', 2);
    }

    public function test_it_sends_the_summary_markdown_to_the_model(): void
    {
        $this->fakeGeneratedQuestions();
        $user = $this->makeUser();
        $summary = $this->makeSummary($user);

        $this->actingAs($user)->postJson('/api/v1/quizzes', ['summary_id' => $summary->id]);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), ':generateContent')
            && str_contains($r->data()['contents'][0]['parts'][0]['text'], 'The mitochondria produces ATP.'));
    }

    public function test_it_stores_question_order(): void
    {
        $this->fakeGeneratedQuestions();
        $user = $this->makeUser();

        $this->actingAs($user)->postJson('/api/v1/quizzes', ['summary_id' => $this->makeSummary($user)->id]);

        $this->assertDatabaseHas('quiz_questions', ['position' => 0, 'question' => 'What does the mitochondria produce?']);
        $this->assertDatabaseHas('quiz_questions', ['position' => 1, 'question' => 'Which organelle is the powerhouse?']);
    }

    public function test_it_derives_a_title_from_the_summary(): void
    {
        $this->fakeGeneratedQuestions();
        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/v1/quizzes', ['summary_id' => $this->makeSummary($user)->id])
            ->assertJsonPath('quiz.title', 'Cell Biology - Quiz');
    }

    public function test_it_honours_a_supplied_title(): void
    {
        $this->fakeGeneratedQuestions();
        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/v1/quizzes', [
                'summary_id' => $this->makeSummary($user)->id,
                'title' => 'Midterm prep',
            ])
            ->assertJsonPath('quiz.title', 'Midterm prep');
    }

    public function test_it_passes_the_requested_question_count(): void
    {
        $this->fakeGeneratedQuestions();
        $user = $this->makeUser();

        $this->actingAs($user)->postJson('/api/v1/quizzes', [
            'summary_id' => $this->makeSummary($user)->id,
            'question_count' => 10,
        ]);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), ':generateContent')
            && str_contains($r->data()['contents'][0]['parts'][0]['text'], 'exactly 10 multiple-choice questions'));
    }

    public function test_it_generates_a_quiz_from_a_folder(): void
    {
        $this->fakeGeneratedQuestions();
        $user = $this->makeUser();
        $folder = $user->folders()->create(['name' => 'Exam notes']);
        $folder->items()->create(['text' => 'Osmosis moves solvent across a membrane.']);

        $this->actingAs($user)
            ->postJson('/api/v1/quizzes', ['folder_id' => $folder->id])
            ->assertStatus(201)
            ->assertJsonPath('quiz.folder_id', $folder->id)
            ->assertJsonPath('quiz.title', 'Exam notes - Quiz')
            ->assertJsonCount(2, 'quiz.questions');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), ':generateContent')
            && str_contains($r->data()['contents'][0]['parts'][0]['text'], 'Osmosis moves solvent'));
    }

    public function test_it_accepts_questions_supplied_directly_without_calling_the_model(): void
    {
        Http::fake();
        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/v1/quizzes', [
                'summary_id' => $this->makeSummary($user)->id,
                'questions' => [
                    ['question' => 'Manual?', 'options' => ['Yes', 'No'], 'correct_index' => 0],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonCount(1, 'quiz.questions');

        Http::assertNothingSent();
    }

    public function test_it_rejects_a_request_with_no_source(): void
    {
        $this->fakeGeneratedQuestions();

        $this->actingAs($this->makeUser())
            ->postJson('/api/v1/quizzes', [])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['summary_id']]);
    }

    public function test_it_rejects_a_summary_owned_by_another_user(): void
    {
        $this->fakeGeneratedQuestions();
        $intruder = $this->makeUser('intruder@example.com');
        $foreign = $this->makeSummary($this->makeUser('owner@example.com'));

        $this->actingAs($intruder)
            ->postJson('/api/v1/quizzes', ['summary_id' => $foreign->id])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['summary_id']]);

        $this->assertDatabaseCount('quizzes', 0);
    }

    public function test_it_rejects_a_folder_owned_by_another_user(): void
    {
        $this->fakeGeneratedQuestions();
        $owner = $this->makeUser('owner@example.com');
        $foreignFolder = $owner->folders()->create(['name' => 'Theirs']);

        $this->actingAs($this->makeUser('intruder@example.com'))
            ->postJson('/api/v1/quizzes', ['folder_id' => $foreignFolder->id])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['folder_id']]);
    }

    public function test_it_rejects_a_correct_index_outside_the_supplied_options(): void
    {
        Http::fake();
        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/v1/quizzes', [
                'summary_id' => $this->makeSummary($user)->id,
                'questions' => [
                    ['question' => 'Bad', 'options' => ['a', 'b'], 'correct_index' => 5],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('questions.0.correct_index');
    }

    public function test_it_returns_422_when_the_source_has_no_content(): void
    {
        $this->fakeGeneratedQuestions();
        $user = $this->makeUser();
        $folder = $user->folders()->create(['name' => 'Empty']);

        $this->actingAs($user)
            ->postJson('/api/v1/quizzes', ['folder_id' => $folder->id])
            ->assertStatus(422)
            ->assertJsonPath('code', 'EMPTY_SOURCE')
            ->assertJsonStructure(['message']);
    }

    public function test_it_returns_429_when_the_model_is_rate_limited(): void
    {
        Http::fake(['*:generateContent' => Http::response(['error' => 'quota'], 429)]);
        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/v1/quizzes', ['summary_id' => $this->makeSummary($user)->id])
            ->assertStatus(429)
            ->assertJsonPath('code', 'AI_RATE_LIMITED')
            ->assertJsonStructure(['message']);

        $this->assertDatabaseCount('quizzes', 0);
    }

    public function test_it_returns_502_when_generation_fails(): void
    {
        // B7: 500/502/504 are retryable outages (429 AI_RATE_LIMITED, like 503), so a
        // permanent failure is now represented by a non-retryable status such as 400.
        Http::fake(['*:generateContent' => Http::response(['error' => 'boom'], 400)]);
        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/v1/quizzes', ['summary_id' => $this->makeSummary($user)->id])
            ->assertStatus(502)
            ->assertJsonPath('code', 'AI_GENERATION_FAILED')
            ->assertJsonStructure(['message']);

        $this->assertDatabaseCount('quizzes', 0);
    }

    public function test_it_returns_502_when_the_model_returns_unusable_questions(): void
    {
        Http::fake(['*:generateContent' => $this->geminiResponse(json_encode([
            ['question' => 'No options', 'options' => [], 'correct_index' => 0],
            ['question' => 'Bad key', 'options' => ['a', 'b'], 'correct_index' => 9],
        ]))]);

        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/v1/quizzes', ['summary_id' => $this->makeSummary($user)->id])
            ->assertStatus(502);

        $this->assertDatabaseCount('quizzes', 0);
    }

    public function test_it_drops_only_the_malformed_questions(): void
    {
        Http::fake(['*:generateContent' => $this->geminiResponse(json_encode([
            ['question' => 'Good', 'options' => ['a', 'b'], 'correct_index' => 1, 'explanation' => 'Because'],
            ['question' => 'Bad key', 'options' => ['a', 'b'], 'correct_index' => 9],
        ]))]);

        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/v1/quizzes', ['summary_id' => $this->makeSummary($user)->id])
            ->assertStatus(201)
            ->assertJsonCount(1, 'quiz.questions')
            ->assertJsonPath('quiz.questions.0.question', 'Good');
    }

    public function test_guests_cannot_create_a_quiz(): void
    {
        $this->postJson('/api/v1/quizzes', ['summary_id' => 1])->assertStatus(401);
    }

    public function test_show_returns_the_full_question_list(): void
    {
        $this->fakeGeneratedQuestions();
        $user = $this->makeUser();

        $quizId = $this->actingAs($user)
            ->postJson('/api/v1/quizzes', ['summary_id' => $this->makeSummary($user)->id])
            ->json('quiz.id');

        $this->actingAs($user)
            ->getJson("/api/v1/quizzes/{$quizId}")
            ->assertStatus(200)
            ->assertJsonPath('quiz.id', $quizId)
            ->assertJsonCount(2, 'quiz.questions')
            ->assertJsonPath('quiz.questions.0.correct_index', 0)
            ->assertJsonPath('quiz.questions.0.explanation', 'Mitochondria generate ATP through respiration.')
            ->assertJsonStructure([
                'quiz' => ['id', 'title', 'status', 'questions' => [
                    ['id', 'question', 'options', 'correct_index', 'explanation'],
                ]],
            ]);
    }

    public function test_show_returns_questions_in_position_order(): void
    {
        $user = $this->makeUser();
        $quiz = $user->quizzes()->create(['title' => 'Ordered', 'status' => Quiz::STATUS_READY]);

        foreach ([2, 0, 1] as $position) {
            $quiz->questions()->create([
                'question' => "Question {$position}",
                'options' => ['a', 'b'],
                'correct_index' => 0,
                'position' => $position,
            ]);
        }

        $this->actingAs($user)
            ->getJson("/api/v1/quizzes/{$quiz->id}")
            ->assertStatus(200)
            ->assertJsonPath('quiz.questions.0.question', 'Question 0')
            ->assertJsonPath('quiz.questions.1.question', 'Question 1')
            ->assertJsonPath('quiz.questions.2.question', 'Question 2');
    }

    public function test_show_404s_for_another_users_quiz(): void
    {
        $owner = $this->makeUser('owner@example.com');
        $quiz = $owner->quizzes()->create(['title' => 'Theirs', 'status' => Quiz::STATUS_READY]);

        $this->actingAs($this->makeUser('intruder@example.com'))
            ->getJson("/api/v1/quizzes/{$quiz->id}")
            ->assertStatus(404);
    }

    public function test_it_scores_an_attempt(): void
    {
        $user = $this->makeUser();
        $quiz = $this->makeQuizWithQuestions($user);

        $this->actingAs($user)
            ->postJson("/api/v1/quizzes/{$quiz->id}/attempts", ['answers' => [0, 1, 0]])
            ->assertStatus(200)
            ->assertJsonPath('score', 2)
            ->assertJsonPath('total', 3)
            ->assertJsonPath('percentage', 67);

        $this->assertDatabaseHas('quiz_attempts', [
            'quiz_id' => $quiz->id,
            'user_id' => $user->id,
            'score' => 2,
            'total_questions' => 3,
        ]);
    }

    public function test_it_scores_a_perfect_attempt(): void
    {
        $user = $this->makeUser();
        $quiz = $this->makeQuizWithQuestions($user);

        $this->actingAs($user)
            ->postJson("/api/v1/quizzes/{$quiz->id}/attempts", ['answers' => [0, 1, 1]])
            ->assertStatus(200)
            ->assertJsonPath('score', 3)
            ->assertJsonPath('total', 3)
            ->assertJsonPath('percentage', 100);
    }

    public function test_it_scores_answers_against_position_order(): void
    {
        $user = $this->makeUser();
        $quiz = $user->quizzes()->create(['title' => 'Ordered', 'status' => Quiz::STATUS_READY]);

        // Inserted out of order so a correct answer set only scores if the
        // controller reads questions by position.
        $quiz->questions()->create(['question' => 'Second', 'options' => ['a', 'b'], 'correct_index' => 1, 'position' => 1]);
        $quiz->questions()->create(['question' => 'First', 'options' => ['a', 'b'], 'correct_index' => 0, 'position' => 0]);

        $this->actingAs($user)
            ->postJson("/api/v1/quizzes/{$quiz->id}/attempts", ['answers' => [0, 1]])
            ->assertStatus(200)
            ->assertJsonPath('score', 2);
    }

    public function test_it_rejects_an_attempt_without_answers(): void
    {
        $user = $this->makeUser();
        $quiz = $this->makeQuizWithQuestions($user);

        $this->actingAs($user)
            ->postJson("/api/v1/quizzes/{$quiz->id}/attempts", [])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['answers']]);
    }

    public function test_it_404s_when_attempting_another_users_quiz(): void
    {
        $owner = $this->makeUser('owner@example.com');
        $quiz = $this->makeQuizWithQuestions($owner);

        $this->actingAs($this->makeUser('intruder@example.com'))
            ->postJson("/api/v1/quizzes/{$quiz->id}/attempts", ['answers' => [0, 1, 1]])
            ->assertStatus(404);

        $this->assertDatabaseCount('quiz_attempts', 0);
    }

    public function test_index_reports_question_counts_without_the_question_bodies(): void
    {
        $user = $this->makeUser();
        $this->makeQuizWithQuestions($user);

        $this->actingAs($user)
            ->getJson('/api/v1/quizzes')
            ->assertStatus(200)
            ->assertJsonPath('data.0.questions_count', 3)
            ->assertJsonMissingPath('data.0.questions');
    }

    private function makeQuizWithQuestions(User $user): Quiz
    {
        $quiz = $user->quizzes()->create(['title' => 'Scored', 'status' => Quiz::STATUS_READY]);

        foreach ([0, 1, 1] as $position => $correctIndex) {
            $quiz->questions()->create([
                'question' => "Question {$position}",
                'options' => ['a', 'b'],
                'correct_index' => $correctIndex,
                'position' => $position,
            ]);
        }

        return $quiz;
    }
}
