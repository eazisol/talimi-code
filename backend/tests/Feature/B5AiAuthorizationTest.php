<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Models\Course;
use App\Models\GlossaryTerm;
use App\Models\Lecture;
use App\Models\Plan;
use App\Models\Summary;
use App\Models\UsageCounter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Batch 5 (A): remaining cross-user gaps on summary/glossary routes and retry not re-charging usage. */
class B5AiAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email): User
    {
        return User::create(['name' => 'S', 'email' => $email, 'password' => 'password', 'role' => 'student']);
    }

    private function summary(User $user): Summary
    {
        $course = Course::create(['user_id' => $user->id, 'name' => 'Bio']);
        $lecture = Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'Cells', 'lecture_no' => 1,
            'language' => 'en', 'audio_path' => 'a.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 1, 'status' => 'ready',
        ]);

        return Summary::create([
            'lecture_id' => $lecture->id, 'title' => 'Cells', 'content_markdown' => '# Cells',
            'transcript' => '', 'language' => 'en', 'tokens_used' => 0, 'model' => 'test',
        ]);
    }

    public function test_foreign_summary_routes_are_404_and_guests_401(): void
    {
        $owner = $this->user('o@example.com');
        $other = $this->user('x@example.com');
        $s = $this->summary($owner);

        foreach ([
            ['getJson', "/api/v1/summaries/{$s->id}"],
            ['putJson', "/api/v1/summaries/{$s->id}"],
            ['deleteJson', "/api/v1/summaries/{$s->id}"],
            ['postJson', "/api/v1/summaries/{$s->id}/share"],
            ['getJson', "/api/v1/summaries/{$s->id}/pdf"],
            ['getJson', "/api/v1/summaries/{$s->id}/ai-history"],
        ] as [$method, $url]) {
            $this->actingAs($other)->{$method}($url)->assertNotFound();
        }
        $this->assertNotNull($s->fresh());
        $this->assertNull($s->fresh()->share_token ?? null);
    }

    public function test_guests_get_401_on_summary_and_glossary_routes(): void
    {
        foreach ([
            ['getJson', '/api/v1/summaries/1'], ['putJson', '/api/v1/summaries/1'], ['postJson', '/api/v1/summaries/1/share'],
            ['getJson', '/api/v1/summaries/1/pdf'], ['getJson', '/api/v1/summaries/1/ai-history'],
            ['putJson', '/api/v1/glossary/1'], ['deleteJson', '/api/v1/glossary/1'], ['postJson', '/api/v1/glossary'],
            ['getJson', '/api/v1/quizzes/1'], ['postJson', '/api/v1/quizzes/1/attempts'],
        ] as [$method, $url]) {
            $this->{$method}($url)->assertUnauthorized();
        }
    }

    public function test_glossary_update_and_delete_on_another_users_term_are_404_and_change_nothing(): void
    {
        $owner = $this->user('o@example.com');
        $other = $this->user('x@example.com');
        $term = GlossaryTerm::create(['user_id' => $owner->id, 'summary_id' => $this->summary($owner)->id, 'term' => 'ATP', 'definition' => 'energy', 'source' => GlossaryTerm::SOURCE_MANUAL]);

        $this->actingAs($other)->putJson("/api/v1/glossary/{$term->id}", ['term' => 'Hacked'])->assertNotFound();
        $this->actingAs($other)->deleteJson("/api/v1/glossary/{$term->id}")->assertNotFound();

        $this->assertSame('ATP', $term->fresh()->term);
    }

    public function test_glossary_term_is_never_linked_to_another_users_summary(): void
    {
        $owner = $this->user('o@example.com');
        $other = $this->user('x@example.com');
        $s = $this->summary($owner);

        $this->actingAs($other)->postJson('/api/v1/glossary', ['summary_id' => $s->id, 'term' => 'X', 'definition' => 'Y'])
            ->assertStatus(201)->assertJsonPath('data.summary_id', null);
        $this->assertNull(GlossaryTerm::first()->summary_id);
    }

    public function test_retrying_a_failed_lecture_does_not_charge_the_upload_quota_again(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        Bus::fake();
        Plan::create(['code' => 'free', 'name' => 'Free', 'price_cents' => 0, 'interval' => 'monthly', 'features' => ['uploads_per_month' => 3]]);
        $user = $this->user('o@example.com');
        $course = Course::create(['user_id' => $user->id, 'name' => 'Bio']);
        $lecture = Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'L', 'lecture_no' => 1, 'language' => 'en',
            'audio_path' => 'a.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 1,
            'status' => LectureStatus::Failed, 'failure_reason' => 'Gemini summarization failed (HTTP 500)',
        ]);
        UsageCounter::create(['user_id' => $user->id, 'period' => now()->format('Y-m'), 'uploads_used' => 1]);

        foreach ([1, 2] as $_) {
            Lecture::whereKey($lecture->id)->update(['status' => LectureStatus::Failed->value, 'failure_reason' => 'Gemini summarization failed (HTTP 500)']);
            $this->actingAs($user)->postJson("/api/v1/lectures/{$lecture->id}/retry")->assertSuccessful();
        }

        $this->assertSame(1, (int) UsageCounter::where('user_id', $user->id)->value('uploads_used'));
    }

    public function test_pdf_export_returns_the_pdf_body_for_the_web_app_and_json_otherwise(): void
    {
        Storage::fake('private');
        $user = $this->user('o@example.com');
        $s = $this->summary($user);

        $res = $this->actingAs($user)->get("/api/v1/summaries/{$s->id}/pdf", ['Accept' => 'application/pdf']);
        $res->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $res->headers->get('Content-Type'));

        $this->actingAs($user)->getJson("/api/v1/summaries/{$s->id}/pdf")->assertOk()->assertJsonStructure(['pdf_url']);
    }
}
