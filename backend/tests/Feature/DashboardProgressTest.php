<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Flashcard;
use App\Models\FlashcardDeck;
use App\Models\Lecture;
use App\Models\Quiz;
use App\Models\QuizQuestion;
use App\Models\StudyActivity;
use App\Models\Summary;
use App\Models\User;
use App\Models\WeeklyGoal;
use App\Services\StudyActivityService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DashboardProgressTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email = 'student@example.com'): User
    {
        return User::create(['name' => 'Reem Ahmad', 'email' => $email, 'password' => 'password']);
    }

    private function makeSummary(User $user, Course $course, string $title): Summary
    {
        $lecture = Lecture::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => $title,
            'lecture_no' => 1,
            'language' => 'en',
            'audio_path' => 'lectures/a.mp3',
            'audio_mime' => 'audio/mpeg',
            'audio_size' => 10,
            'duration_seconds' => 600,
            'status' => 'ready',
        ]);

        return Summary::create([
            'lecture_id' => $lecture->id,
            'title' => $title,
            'content_markdown' => '# Notes',
            'transcript' => 'words',
            'language' => 'en',
            'tokens_used' => 0,
            'model' => 'test',
        ]);
    }

    public function test_dashboard_returns_progress_blocks(): void
    {
        // Pin time so week and streak math is deterministic (a Wednesday).
        Carbon::setTestNow('2026-09-02 10:00:00');
        CarbonImmutable::setTestNow('2026-09-02 10:00:00');

        $user = $this->makeUser();
        $course = Course::create(['user_id' => $user->id, 'name' => 'Anatomy']);
        $this->makeSummary($user, $course, 'Lecture A');
        $this->makeSummary($user, $course, 'Lecture B');
        $deck = FlashcardDeck::create(['user_id' => $user->id, 'course_id' => $course->id, 'name' => 'Deck']);
        Flashcard::create(['deck_id' => $deck->id, 'front' => 'q', 'back' => 'a']);
        Quiz::create(['user_id' => $user->id, 'title' => 'Quiz', 'status' => Quiz::STATUS_READY]);

        $service = app(StudyActivityService::class);
        $service->record($user, 600, CarbonImmutable::parse('2026-09-02'));
        $service->record($user, 300, CarbonImmutable::parse('2026-09-01'));
        $service->record($user, 300, CarbonImmutable::parse('2026-08-31'));
        // A gap two days before the streak started.
        $service->record($user, 300, CarbonImmutable::parse('2026-08-28'));

        WeeklyGoal::create(['user_id' => $user->id, 'week_start' => '2026-08-24', 'target_minutes' => 120]);

        $response = $this->actingAs($user)->getJson('/api/v1/dashboard')->assertOk();

        $response->assertJsonPath('greeting_name', 'Reem')
            ->assertJsonPath('streak', 3)
            ->assertJsonPath('counts.summaries', 2)
            ->assertJsonPath('counts.flashcards', 1)
            ->assertJsonPath('counts.quizzes', 1)
            ->assertJsonPath('weekly_goal.target_minutes', 120)
            ->assertJsonPath('weekly_goal.completed_minutes', 20)
            ->assertJsonCount(2, 'recent_summaries')
            ->assertJsonPath('recent_summaries.0.title', 'Lecture B')
            ->assertJsonPath('recent_summaries.0.course.name', 'Anatomy')
            ->assertJsonCount(1, 'courses')
            ->assertJsonPath('courses.0.summaries_count', 2)
            ->assertJsonCount(7, 'week_days');

        // Longest run is the three-day one; the earlier single day does not beat it.
        $response->assertJsonPath('streak_longest', 3)
            ->assertJsonPath('last_active_date', '2026-09-02')
            ->assertJsonPath('counts.flashcards_due', 1)
            ->assertJsonPath('counts.upcoming_sessions', 0);

        $days = $response->json('week_days');
        // The week starts on Sunday (30 Aug); activity was on Mon 31 Aug, Tue 1 Sep and Wed 2 Sep.
        $this->assertSame('Sun', $days[0]['label']);
        $this->assertFalse($days[0]['done']);
        $this->assertTrue($days[1]['done']);
        $this->assertTrue($days[2]['done']);
        $this->assertTrue($days[3]['done']);
        $this->assertFalse($days[4]['done']);

        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    public function test_streak_survives_a_quiet_day_today_but_not_a_gap(): void
    {
        Carbon::setTestNow('2026-09-02 10:00:00');
        CarbonImmutable::setTestNow('2026-09-02 10:00:00');

        $user = $this->makeUser();
        $service = app(StudyActivityService::class);
        $service->record($user, 60, CarbonImmutable::parse('2026-09-01'));
        $service->record($user, 60, CarbonImmutable::parse('2026-08-31'));

        $this->assertSame(2, $service->streak($user));

        $other = $this->makeUser('other@example.com');
        $service->record($other, 60, CarbonImmutable::parse('2026-08-31'));
        $this->assertSame(0, $service->streak($other));

        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    public function test_weekly_goal_can_be_set_and_is_reflected_on_the_dashboard(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('weekly_goal', null);

        $this->actingAs($user)->putJson('/api/v1/me/weekly-goal', ['target_minutes' => 5])
            ->assertStatus(422);

        $this->actingAs($user)->putJson('/api/v1/me/weekly-goal', ['target_minutes' => 150])
            ->assertOk()
            ->assertJsonPath('weekly_goal.target_minutes', 150)
            ->assertJsonPath('weekly_goal.completed_minutes', 0);

        $this->actingAs($user)->putJson('/api/v1/me/weekly-goal', ['target_minutes' => 200])->assertOk();

        $this->assertSame(1, WeeklyGoal::where('user_id', $user->id)->count());

        $this->actingAs($user)->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('weekly_goal.target_minutes', 200);
    }

    public function test_card_reviews_and_quiz_attempts_record_study_activity(): void
    {
        $user = $this->makeUser();
        $deck = FlashcardDeck::create(['user_id' => $user->id, 'name' => 'Deck']);
        $card = Flashcard::create(['deck_id' => $deck->id, 'front' => 'q', 'back' => 'a']);

        $this->actingAs($user)->postJson("/api/v1/study/cards/{$card->id}/review", ['grade' => 4])->assertOk();

        $quiz = Quiz::create(['user_id' => $user->id, 'title' => 'Quiz', 'status' => Quiz::STATUS_READY]);
        QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => '1+1?', 'options' => ['1', '2'], 'correct_index' => 1, 'position' => 0]);
        QuizQuestion::create(['quiz_id' => $quiz->id, 'question' => '2+2?', 'options' => ['3', '4'], 'correct_index' => 1, 'position' => 1]);

        $this->actingAs($user)->postJson("/api/v1/quizzes/{$quiz->id}/attempts", ['answers' => [1, 0]])->assertOk();

        $row = StudyActivity::where('user_id', $user->id)->whereDate('activity_date', today())->first();
        $this->assertNotNull($row);
        $this->assertSame(StudyActivityService::CARD_REVIEW_SECONDS + 2 * StudyActivityService::QUIZ_QUESTION_SECONDS, $row->seconds);
        $this->assertSame(2, $row->events);

        $this->actingAs($user)->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('streak', 1);
    }
}
