<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use App\Services\AiService;
use App\Support\AiLanguage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** STUDENT-L-9: questions follow the summary's language by default; the student can pick another one. Mocked AI only. */
class QuizLanguageTest extends TestCase
{
    use RefreshDatabase;

    private function summaryIn(User $u, string $lang): Summary
    {
        $c = Course::create(['user_id' => $u->id, 'name' => 'C']);
        $l = Lecture::create(['user_id' => $u->id, 'course_id' => $c->id, 'title' => 'L', 'lecture_no' => 1, 'language' => $lang, 'audio_path' => 'a', 'audio_mime' => 'a/b', 'audio_size' => 1, 'status' => 'ready']);

        return Summary::create(['lecture_id' => $l->id, 'title' => 'S', 'content_markdown' => 'Material text.', 'transcript' => '', 'language' => $lang, 'tokens_used' => 0, 'model' => 't']);
    }

    private function ask(User $u, Summary $s, array $extra, ?string &$language): void
    {
        $this->mock(AiService::class, function ($m) use (&$language) {
            $m->shouldReceive('generateQuizQuestions')->andReturnUsing(function ($content, $count, $lecture, $lang = null) use (&$language) {
                $language = $lang;

                return [['question' => 'Q?', 'options' => ['a', 'b', 'c', 'd'], 'correct_index' => 0, 'explanation' => 'e']];
            });
        });
        $this->actingAs($u)->postJson('/api/v1/quizzes', ['summary_id' => $s->id] + $extra)->assertCreated();
    }

    public function test_hebrew_summary_generates_hebrew_questions_by_default_and_a_choice_overrides_it(): void
    {
        $u = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password', 'role' => 'student']);
        $s = $this->summaryIn($u, 'he');

        $this->ask($u, $s, [], $language);
        $this->assertSame('he', $language);

        $this->ask($u, $s, ['language' => 'ar'], $language);
        $this->assertSame('ar', $language);

        $this->actingAs($u)->postJson('/api/v1/quizzes', ['summary_id' => $s->id, 'language' => 'xx'])->assertUnprocessable();
    }

    public function test_language_rule_names_the_language_and_is_empty_for_unknown_codes(): void
    {
        $this->assertStringContainsString('Hebrew', AiLanguage::rule('he'));
        $this->assertStringContainsString('Arabic', AiLanguage::rule('AR'));
        $this->assertSame('', AiLanguage::rule('zz'));
        $this->assertSame('', AiLanguage::rule(null));
    }
}
