<?php

namespace Tests\Feature;

use App\Exceptions\AiRequestFailedException;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use App\Services\AiService;
use App\Support\EditIntent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** STUDENT-AI-4 (persisted edits, honest failure, undo, concurrency) and AI-6 (answer source). Mocked AI only. */
class AskTalimiEditsTest extends TestCase
{
    use RefreshDatabase;

    private function summary(User $u, string $title = 'A very long summary title about cells'): Summary
    {
        $c = Course::create(['user_id' => $u->id, 'name' => 'Biology']);
        $l = Lecture::create(['user_id' => $u->id, 'course_id' => $c->id, 'title' => 'L', 'lecture_no' => 1, 'language' => 'en', 'audio_path' => 'a', 'audio_mime' => 'a/b', 'audio_size' => 1, 'status' => 'ready']);

        return Summary::create(['lecture_id' => $l->id, 'title' => $title, 'content_markdown' => 'Mitochondria make ATP.', 'transcript' => '', 'language' => 'en', 'tokens_used' => 0, 'model' => 't']);
    }

    private function student(string $email = 's@example.com'): User
    {
        return User::create(['name' => 'S', 'email' => $email, 'password' => 'password', 'role' => 'student']);
    }

    #[DataProvider('intents')]
    public function test_edit_intent_detection(string $msg, ?string $expected): void
    {
        $this->assertSame($expected, EditIntent::detect($msg));
    }

    public static function intents(): array
    {
        return [
            ['make the title shorter', 'title'], ['Please change the heading to something clearer', 'title'], ['Can you rename it?', 'body'],
            ['اختصر العنوان', 'title'], ['שנה את הכותרת', 'title'], ['rewrite the second paragraph', 'body'], ['delete the last section', 'body'],
            ['What does the title of this lecture mean?', null], ['Why do we change the pH?', null], ['What is ATP?', null], ['ما هو ATP؟', null],
        ];
    }

    public function test_title_edit_is_saved_before_success_is_reported_and_can_be_undone(): void
    {
        $u = $this->student();
        $s = $this->summary($u);
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('rewritePassage')->once()->andReturn(['original' => $s->title, 'proposed' => 'Cells overview']));

        $r = $this->actingAs($u)->postJson('/api/v1/ask', ['summary_id' => $s->id, 'question' => 'make the title shorter'])->assertOk();
        $r->assertJsonPath('edit.applied', true)->assertJsonPath('edit.after', 'Cells overview');
        $this->assertSame('Cells overview', $s->fresh()->title);   // really persisted

        $hid = $r->json('edit.history_id');
        $this->actingAs($u)->postJson("/api/v1/summaries/{$s->id}/ai-history/{$hid}/undo")->assertOk()->assertJsonPath('title', 'A very long summary title about cells');
        $this->assertSame('A very long summary title about cells', $s->fresh()->title);
        $this->actingAs($u)->postJson("/api/v1/summaries/{$s->id}/ai-history/{$hid}/undo")->assertStatus(409)->assertJsonPath('code', 'ALREADY_UNDONE');
    }

    public function test_undo_never_overwrites_a_newer_title(): void
    {
        $u = $this->student();
        $s = $this->summary($u);
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('rewritePassage')->andReturn(['original' => '', 'proposed' => 'Short']));
        $hid = $this->actingAs($u)->postJson('/api/v1/ask', ['summary_id' => $s->id, 'question' => 'make the title shorter'])->json('edit.history_id');
        $s->refresh()->update(['title' => 'Typed by the student later']);

        $this->actingAs($u)->postJson("/api/v1/summaries/{$s->id}/ai-history/{$hid}/undo")->assertStatus(409)->assertJsonPath('code', 'CHANGED_SINCE');
        $this->assertSame('Typed by the student later', $s->fresh()->title);
    }

    public function test_stale_base_version_is_a_conflict_and_changes_nothing(): void
    {
        $u = $this->student();
        $s = $this->summary($u);
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('rewritePassage')->andReturn(['original' => '', 'proposed' => 'Short']));

        $this->actingAs($u)->postJson('/api/v1/ask', ['summary_id' => $s->id, 'question' => 'shorten the title', 'base_updated_at' => '2000-01-01T00:00:00+00:00'])
            ->assertStatus(409)->assertJsonPath('code', 'EDIT_CONFLICT');
        $this->assertSame('A very long summary title about cells', $s->fresh()->title);
    }

    public function test_failed_ai_never_claims_a_change_and_body_edits_are_refused_honestly_without_an_ai_call(): void
    {
        $u = $this->student();
        $s = $this->summary($u);
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('rewritePassage')->once()->andThrow(new AiRequestFailedException('down')));
        $this->actingAs($u)->postJson('/api/v1/ask', ['summary_id' => $s->id, 'question' => 'make the title shorter'])->assertStatus(502);
        $this->assertSame('A very long summary title about cells', $s->fresh()->title);

        $this->mock(AiService::class, fn ($m) => $m->shouldNotReceive('answerQuestion'));
        $this->actingAs($u)->postJson('/api/v1/ask', ['summary_id' => $s->id, 'question' => 'rewrite the second paragraph'])
            ->assertOk()->assertJsonPath('edit.applied', false)->assertJsonPath('edit.reason', 'EDIT_NOT_SUPPORTED');
    }

    public function test_other_students_cannot_edit_or_undo(): void
    {
        $u = $this->student();
        $s = $this->summary($u);
        $other = $this->student('o@example.com');
        $this->mock(AiService::class, fn ($m) => $m->shouldReceive('rewritePassage')->andReturn(['original' => '', 'proposed' => 'Short']));

        $this->actingAs($other)->postJson('/api/v1/ask', ['summary_id' => $s->id, 'question' => 'make the title shorter'])->assertNotFound();
        $hid = $this->actingAs($u)->postJson('/api/v1/ask', ['summary_id' => $s->id, 'question' => 'make the title shorter'])->json('edit.history_id');
        $this->actingAs($other)->postJson("/api/v1/summaries/{$s->id}/ai-history/{$hid}/undo")->assertNotFound();
        $this->assertSame('Short', $s->fresh()->title);
    }

    public function test_material_mode_is_default_labelled_and_reports_when_the_answer_is_not_in_the_material(): void
    {
        $u = $this->student();
        $s = $this->summary($u);
        $seen = [];
        $this->mock(AiService::class, function ($m) use (&$seen) {
            $m->shouldReceive('answerQuestion')->andReturnUsing(function ($content, $q) use (&$seen) {
                $seen[] = $q;

                return str_contains($q, 'STRICT MODE') ? 'NOT_IN_MATERIAL' : 'Paris is the capital of France.';
            });
        });

        $a = $this->actingAs($u)->postJson('/api/v1/ask', ['summary_id' => $s->id, 'question' => 'Capital of France?'])->assertOk();
        $a->assertJsonPath('source', 'material')->assertJsonPath('not_in_material', true)->assertJsonPath('answer', '');

        $b = $this->actingAs($u)->postJson('/api/v1/ask', ['summary_id' => $s->id, 'question' => 'Capital of France?', 'source' => 'general'])->assertOk();
        $b->assertJsonPath('source', 'general')->assertJsonPath('not_in_material', false)->assertJsonPath('answer', 'Paris is the capital of France.');
        $this->assertStringContainsString('GENERAL MODE', $seen[1]);

        $h = $this->actingAs($u)->getJson("/api/v1/summaries/{$s->id}/ai-history")->assertOk()->json('data');
        $this->assertSame('general', $h[0]['proposal']['source']);
        $this->assertTrue($h[1]['proposal']['not_in_material']);
    }

    public function test_material_mode_only_uses_the_students_own_course_material(): void
    {
        $u = $this->student();
        $s = $this->summary($u);
        $s2 = $this->summary($u); // different course, same user
        $s2->update(['content_markdown' => 'OTHER COURSE SECRET']);
        $stranger = $this->student('x@example.com');
        $this->summary($stranger)->update(['content_markdown' => 'STRANGER SECRET']);
        $seen = '';
        $this->mock(AiService::class, function ($m) use (&$seen) {
            $m->shouldReceive('answerQuestion')->andReturnUsing(function ($content) use (&$seen) {
                $seen = $content;

                return 'ok';
            });
        });

        $this->actingAs($u)->postJson('/api/v1/ask', ['summary_id' => $s->id, 'question' => 'What is ATP?'])->assertOk();
        $this->assertStringContainsString('Mitochondria make ATP.', $seen);
        $this->assertStringNotContainsString('STRANGER SECRET', $seen);
        $this->assertStringNotContainsString('OTHER COURSE SECRET', $seen);
    }
}
