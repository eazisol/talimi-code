<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\FlashcardDeck;
use App\Models\Folder;
use App\Models\GlossaryTerm;
use App\Models\Lecture;
use App\Models\Quiz;
use App\Models\Summary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Runtime audit of the learning journeys: ownership 404s, validation, archived items, quiz scoring. */
class LearningJourneysAuditTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email): User
    {
        return User::create(['name' => 'S', 'email' => $email, 'password' => 'password', 'role' => 'student']);
    }

    private function summary(User $user, bool $archived = false): Summary
    {
        $course = Course::create(['user_id' => $user->id, 'name' => 'Bio']);
        $lecture = Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'Cells', 'lecture_no' => 1,
            'language' => 'en', 'audio_path' => 'a.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 1, 'status' => 'ready',
        ]);
        if ($archived) {
            $lecture->forceFill(['archived_at' => now()])->save();
        }

        return Summary::create([
            'lecture_id' => $lecture->id, 'title' => 'Cells', 'content_markdown' => '# Cells',
            'transcript' => '', 'language' => 'en', 'tokens_used' => 0, 'model' => 'test',
        ]);
    }

    public function test_foreign_lecture_deck_card_quiz_folder_course_routes_are_404(): void
    {
        $owner = $this->user('o@example.com');
        $other = $this->user('x@example.com');
        $s = $this->summary($owner);
        $deck = FlashcardDeck::create(['user_id' => $owner->id, 'name' => 'D']);
        $card = $deck->flashcards()->create(['front' => 'a', 'back' => 'b']);
        $quiz = $owner->quizzes()->create(['title' => 'Q', 'summary_id' => $s->id, 'status' => Quiz::STATUS_READY]);
        $quiz->questions()->create(['question' => 'q', 'options' => ['a', 'b'], 'correct_index' => 0, 'position' => 0]);
        $folder = Folder::create(['user_id' => $owner->id, 'name' => 'F']);
        $course = Course::where('user_id', $owner->id)->first();

        $routes = [
            ['getJson', "/api/v1/lectures/{$s->lecture_id}"],
            ['deleteJson', "/api/v1/lectures/{$s->lecture_id}"],
            ['postJson', "/api/v1/lectures/{$s->lecture_id}/retry"],
            ['getJson', "/api/v1/decks/{$deck->id}"],
            ['putJson', "/api/v1/decks/{$deck->id}", ['name' => 'x']],
            ['deleteJson', "/api/v1/decks/{$deck->id}"],
            ['postJson', "/api/v1/decks/{$deck->id}/cards", ['front' => 'a', 'back' => 'b']],
            ['putJson', "/api/v1/cards/{$card->id}", ['front' => 'z', 'back' => 'z']],
            ['deleteJson', "/api/v1/cards/{$card->id}"],
            ['postJson', "/api/v1/study/cards/{$card->id}/review", ['grade' => 4]],
            ['getJson', "/api/v1/quizzes/{$quiz->id}"],
            ['postJson', "/api/v1/quizzes/{$quiz->id}/attempts", ['answers' => [0]]],
            ['getJson', "/api/v1/folders/{$folder->id}"],
            ['putJson', "/api/v1/folders/{$folder->id}", ['name' => 'x']],
            ['deleteJson', "/api/v1/folders/{$folder->id}"],
            ['getJson', "/api/v1/folders/{$folder->id}/items"],
            ['getJson', "/api/v1/courses/{$course->id}"],
            ['putJson', "/api/v1/courses/{$course->id}", ['name' => 'x']],
            ['deleteJson', "/api/v1/courses/{$course->id}"],
        ];
        foreach ($routes as $r) {
            $res = $this->actingAs($other)->{$r[0]}($r[1], $r[2] ?? []);
            $this->assertSame(404, $res->getStatusCode(), "{$r[0]} {$r[1]} => {$res->getStatusCode()}");
        }
        $this->assertNotNull($deck->fresh());
        $this->assertSame('a', $card->fresh()->front);
        $this->assertNotNull($folder->fresh());
        $this->assertNotNull($course->fresh());
    }

    public function test_quiz_import_attempt_scores_and_validates(): void
    {
        $u = $this->user('q@example.com');
        $s = $this->summary($u);
        $res = $this->actingAs($u)->postJson('/api/v1/quizzes', [
            'summary_id' => $s->id,
            'questions' => [
                ['question' => 'A?', 'options' => ['1', '2', '3'], 'correct_index' => 1],
                ['question' => 'B?', 'options' => ['1', '2'], 'correct_index' => 0],
            ],
        ])->assertCreated();
        $id = $res->json('quiz.id');
        $this->actingAs($u)->postJson("/api/v1/quizzes/{$id}/attempts", ['answers' => [1, 1]])
            ->assertOk()->assertJson(['score' => 1, 'total' => 2, 'percentage' => 50]);
        $this->actingAs($u)->postJson("/api/v1/quizzes/{$id}/attempts", [])->assertStatus(422);
        $this->actingAs($u)->postJson("/api/v1/quizzes/{$id}/attempts", ['answers' => ['x']])->assertStatus(422);
        $this->actingAs($u)->postJson("/api/v1/quizzes/{$id}/attempts", ['answers' => [1, 0]])
            ->assertOk()->assertJson(['score' => 2]);
        $this->actingAs($u)->postJson('/api/v1/quizzes', [])->assertStatus(422);
    }

    public function test_quiz_and_glossary_refuse_foreign_and_archived_summaries(): void
    {
        Http::fake();
        config()->set('services.gemini.api_key', 'k');
        $owner = $this->user('o@example.com');
        $other = $this->user('x@example.com');
        $foreign = $this->summary($owner);
        $this->actingAs($other)->postJson('/api/v1/quizzes', ['summary_id' => $foreign->id])->assertStatus(422);
        $this->actingAs($other)->postJson('/api/v1/glossary/generate', ['summary_id' => $foreign->id])->assertNotFound();

        $arch = $this->summary($other, true);
        $this->actingAs($other)->postJson('/api/v1/quizzes', ['summary_id' => $arch->id])->assertStatus(422);
        $r = $this->actingAs($other)->postJson('/api/v1/glossary/generate', ['summary_id' => $arch->id]);
        $this->assertSame(404, $r->getStatusCode(), 'glossary generate on an archived lecture summary');
        $this->actingAs($other)->postJson('/api/v1/glossary', ['summary_id' => $arch->id, 'term' => 'T', 'definition' => 'D']);
        $this->assertNull(GlossaryTerm::first()?->summary_id, 'manual term must not link an archived summary');
        Http::assertNothingSent();
    }

    public function test_glossary_deck_folder_course_validation(): void
    {
        $u = $this->user('v@example.com');
        $this->actingAs($u)->postJson('/api/v1/glossary', ['term' => '', 'definition' => ''])->assertStatus(422);
        $this->actingAs($u)->postJson('/api/v1/glossary', ['term' => str_repeat('a', 181), 'definition' => 'x'])->assertStatus(422);
        $this->actingAs($u)->postJson('/api/v1/glossary/generate', [])->assertStatus(422);
        $this->actingAs($u)->postJson('/api/v1/decks', [])->assertStatus(422);
        $this->actingAs($u)->postJson('/api/v1/decks', ['name' => 'D'])->assertCreated();
        $deck = FlashcardDeck::first()->id;
        $this->actingAs($u)->postJson("/api/v1/decks/{$deck}/cards", ['front' => '', 'back' => ''])->assertStatus(422);
        $this->actingAs($u)->postJson("/api/v1/decks/{$deck}/cards", ['front' => 'f', 'back' => 'b'])->assertCreated();
        $card = FlashcardDeck::first()->flashcards()->first()->id;
        $this->actingAs($u)->postJson("/api/v1/study/cards/{$card}/review", ['grade' => 9])->assertStatus(422);
        $this->actingAs($u)->postJson("/api/v1/study/cards/{$card}/review", ['grade' => 4])->assertOk();
        $this->actingAs($u)->postJson('/api/v1/folders', ['name' => ''])->assertStatus(422);
        $this->actingAs($u)->postJson('/api/v1/courses', ['name' => ''])->assertStatus(422);
    }
}
