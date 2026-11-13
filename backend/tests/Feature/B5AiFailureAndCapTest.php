<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Jobs\ProcessLectureJob;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use App\Services\AiService;
use App\Support\LectureFailure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Batch 5 (A): stable failure codes, summary size cap, truthful WhatsApp assistant prompt. */
class B5AiFailureAndCapTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email = 'a@example.com'): User
    {
        return User::create(['name' => 'S', 'email' => $email, 'password' => 'password', 'role' => 'student']);
    }

    private function lecture(User $user, ?string $reason, LectureStatus $status = LectureStatus::Failed): Lecture
    {
        $course = Course::create(['user_id' => $user->id, 'name' => 'Bio']);

        return Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'L', 'lecture_no' => 1,
            'language' => 'en', 'audio_path' => 'a.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 10,
            'status' => $status, 'failure_reason' => $reason,
        ]);
    }

    public static function reasons(): array
    {
        return [
            'timeout' => [ProcessLectureJob::TIMEOUT_FAILURE_REASON, 'timeout'],
            'http 500' => ['Gemini summarization failed (HTTP 500)', 'provider_unavailable'],
            'http 503 text' => ['Gemini summarization failed (HTTP 503): This model is currently experiencing high demand', 'provider_unavailable'],
            'retrying' => [Lecture::RETRYING_AFTER_PROVIDER_OUTAGE, 'provider_unavailable'],
            'empty summary' => ['Gemini returned an empty summary', 'provider_blocked'],
            'silent audio' => ['Gemini could not transcribe this audio after trying all configured transcription models. The recording may be silent, muted, or unsupported.', 'provider_blocked'],
            'quota' => ['Gemini summarization failed (HTTP 429): Quota exceeded', 'quota'],
            'too big' => ['OpenAI transcription accepts files up to 25 MB. Please upload a shorter or compressed audio file.', 'invalid_file'],
            'bad request' => ['Gemini transcription failed (HTTP 400): Invalid argument', 'invalid_file'],
            'other' => ['Something odd', 'processing_failed'],
        ];
    }

    #[DataProvider('reasons')]
    public function test_failure_reasons_map_to_stable_codes(string $reason, string $code): void
    {
        $this->assertSame($code, LectureFailure::code($reason));
        $this->assertContains($code, LectureFailure::CODES);
    }

    public function test_no_reason_means_no_code(): void
    {
        $this->assertNull(LectureFailure::code(null));
        $this->assertNull(LectureFailure::code('  '));
    }

    public function test_lecture_api_exposes_code_and_keeps_the_old_text(): void
    {
        $user = $this->user();
        $lecture = $this->lecture($user, 'Gemini summarization failed (HTTP 500)');

        $this->actingAs($user)->getJson("/api/v1/lectures/{$lecture->id}")
            ->assertOk()
            ->assertJsonPath('lecture.failure_reason', 'Gemini summarization failed (HTTP 500)')
            ->assertJsonPath('lecture.failure_code', 'provider_unavailable');
    }

    public function test_ready_lecture_has_null_failure_code(): void
    {
        $user = $this->user();
        $lecture = $this->lecture($user, null, LectureStatus::Queued);

        $this->actingAs($user)->getJson("/api/v1/lectures/{$lecture->id}")
            ->assertOk()->assertJsonPath('lecture.failure_code', null);
    }

    public function test_another_user_cannot_read_the_failure(): void
    {
        $lecture = $this->lecture($this->user(), 'Gemini returned an empty summary');
        $this->actingAs($this->user('b@example.com'))->getJson("/api/v1/lectures/{$lecture->id}")->assertNotFound();
    }

    public function test_guest_cannot_read_a_lecture(): void
    {
        $lecture = $this->lecture($this->user(), null);
        $this->getJson("/api/v1/lectures/{$lecture->id}")->assertUnauthorized();
    }

    private function summary(User $user): Summary
    {
        $lecture = $this->lecture($user, null, LectureStatus::Ready);

        return Summary::create(['lecture_id' => $lecture->id, 'title' => 'T', 'content_markdown' => '# a', 'language' => 'en', 'model' => 'm']);
    }

    public function test_summary_markdown_over_the_cap_is_rejected_with_422(): void
    {
        config(['services.summary.max_content_chars' => 5000]);
        $user = $this->user();
        $summary = $this->summary($user);

        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", ['content_markdown' => str_repeat('x', 5001)])
            ->assertStatus(422)->assertJsonValidationErrors('content_markdown');
        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => str_repeat('x', 10001)])
            ->assertStatus(422)->assertJsonValidationErrors('content_html');
        $this->assertSame('# a', $summary->fresh()->content_markdown);
    }

    public function test_summary_at_the_cap_and_default_size_still_save(): void
    {
        $user = $this->user();
        $summary = $this->summary($user);

        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", ['content_markdown' => str_repeat('x', 200000)])->assertOk();
        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", ['content_markdown' => str_repeat('x', 200001)])->assertStatus(422);
    }

    public function test_assistant_prompt_says_whatsapp_is_not_available_yet(): void
    {
        $captured = null;
        $this->mock(AiService::class, function ($mock) use (&$captured) {
            $mock->shouldReceive('answerQuestion')->once()->andReturnUsing(function (string $context) use (&$captured) {
                $captured = $context;

                return 'ok';
            });
        });

        $this->actingAs($this->user())->postJson('/api/v1/assistant/chat', ['message' => 'Is WhatsApp ready?', 'locale' => 'en'])->assertOk();

        $this->assertNotNull($captured);
        $this->assertStringContainsString('coming soon', $captured);
        $this->assertStringContainsString('NOT available yet', $captured);
        $this->assertStringNotContainsString('delivered to the phone', $captured);
    }
}
