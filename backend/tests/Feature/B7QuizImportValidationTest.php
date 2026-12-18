<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class B7QuizImportValidationTest extends TestCase
{
    use RefreshDatabase;

    private function setUpSummary(): array
    {
        $user = User::create(['name' => 'Student', 'email' => 'quiz@example.com', 'password' => 'password']);
        $course = Course::create(['user_id' => $user->id, 'name' => 'Chem']);
        $lecture = Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'L1', 'lecture_no' => 1,
            'language' => 'en', 'audio_path' => 'lectures/a.mp3', 'audio_mime' => 'audio/mpeg',
            'audio_size' => 10, 'status' => LectureStatus::Ready,
        ]);
        $summary = Summary::create(['lecture_id' => $lecture->id, 'title' => 'S', 'content_markdown' => 'x', 'language' => 'en', 'model' => 'test']);

        return [$user, $lecture, $summary];
    }

    private function payload(int $summaryId, mixed $correctIndex): array
    {
        return [
            'summary_id' => $summaryId,
            'questions' => [['question' => 'Q?', 'options' => ['a', 'b'], 'correct_index' => $correctIndex]],
        ];
    }

    public function test_a_valid_import_is_accepted(): void
    {
        [$user, , $summary] = $this->setUpSummary();

        $this->actingAs($user)->postJson('/api/v1/quizzes', $this->payload($summary->id, 1))->assertCreated();
        $this->assertDatabaseCount('quiz_questions', 1);
    }

    public function test_correct_index_equal_to_the_option_count_is_rejected(): void
    {
        [$user, , $summary] = $this->setUpSummary();

        $this->actingAs($user)->postJson('/api/v1/quizzes', $this->payload($summary->id, 2))
            ->assertStatus(422)->assertJsonValidationErrors('questions.0.correct_index');
        $this->assertDatabaseCount('quizzes', 0);
    }

    public function test_a_numeric_string_index_cannot_bypass_the_bound(): void
    {
        [$user, , $summary] = $this->setUpSummary();

        $this->actingAs($user)->postJson('/api/v1/quizzes', $this->payload($summary->id, '5'))
            ->assertStatus(422)->assertJsonValidationErrors('questions.0.correct_index');
        $this->assertDatabaseCount('quizzes', 0);
    }

    public function test_a_negative_index_is_rejected(): void
    {
        [$user, , $summary] = $this->setUpSummary();

        $this->actingAs($user)->postJson('/api/v1/quizzes', $this->payload($summary->id, -1))
            ->assertStatus(422)->assertJsonValidationErrors('questions.0.correct_index');
    }

    public function test_a_summary_of_an_archived_lecture_no_longer_validates(): void
    {
        [$user, $lecture, $summary] = $this->setUpSummary();
        $lecture->delete();

        $this->actingAs($user)->postJson('/api/v1/quizzes', $this->payload($summary->id, 0))
            ->assertStatus(422)->assertJsonValidationErrors('summary_id');
        $this->assertDatabaseCount('quizzes', 0);
    }
}
