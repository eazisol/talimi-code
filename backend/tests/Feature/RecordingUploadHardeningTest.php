<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AudioDurationProbe;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Batch 4 (recordings): chunked-upload integrity, duplicate/out-of-order parts,
 * double-complete, resume/abort, cross-user access, and the two flag-gated
 * free-plan rules (unknown duration, monthly minutes) that are client decisions.
 */
class RecordingUploadHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('private');
        config()->set('services.lectures.upload_chunk_size', 1024);
        $this->seed(PlanSeeder::class);
    }

    private function user(string $email = 'a@example.com'): User
    {
        return User::create(['name' => 'S', 'email' => $email, 'password' => 'password']);
    }

    private function wav(int $seconds): string
    {
        $data = str_repeat("\x00\x01", 8000 * $seconds);

        return 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('V', 16).pack('v', 1).pack('v', 1)
            .pack('V', 8000).pack('V', 16000).pack('v', 2).pack('v', 16).'data'.pack('V', strlen($data)).$data;
    }

    private function open(User $user, string $audio): array
    {
        return $this->actingAs($user)->postJson('/api/v1/lectures/uploads', [
            'file_name' => 'l.wav', 'size' => strlen($audio), 'mime' => 'audio/wav',
        ])->assertCreated()->json();
    }

    private function sendPart(User $user, string $id, int $index, string $bytes)
    {
        return $this->actingAs($user)->post("/api/v1/lectures/uploads/{$id}/chunks", [
            'index' => $index,
            'chunk' => UploadedFile::fake()->createWithContent("p{$index}", $bytes),
        ], ['Accept' => 'application/json']);
    }

    private function sendAll(User $user, array $session, string $audio, ?array $order = null): void
    {
        $order ??= range(0, $session['total_chunks'] - 1);
        foreach ($order as $i) {
            $this->sendPart($user, $session['upload_id'], $i, substr($audio, $i * 1024, 1024))->assertOk();
        }
    }

    private function complete(User $user, string $id, array $extra = [])
    {
        $course = Course::firstOrCreate(['user_id' => $user->id, 'name' => 'C']);

        return $this->actingAs($user)->postJson("/api/v1/lectures/uploads/{$id}/complete", array_merge([
            'course_id' => $course->id, 'lecture_no' => 1,
        ], $extra));
    }

    private function subscribe(User $user, string $code): void
    {
        Subscription::create([
            'user_id' => $user->id, 'plan_id' => Plan::where('code', $code)->firstOrFail()->id,
            'status' => 'active', 'started_at' => now()->subDay(), 'ends_at' => now()->addMonth(),
        ]);
    }

    // --- integrity -------------------------------------------------------------

    public function test_a_part_of_the_wrong_size_is_rejected(): void
    {
        $user = $this->user();
        $audio = $this->wav(1); // 16044 bytes -> 16 parts
        $session = $this->open($user, $audio);

        $this->sendPart($user, $session['upload_id'], 0, str_repeat('x', 900))
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_CHUNK');
        // A non-final part larger than the agreed size cannot smuggle extra bytes in.
        $this->sendPart($user, $session['upload_id'], 0, str_repeat('x', 2048))
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_CHUNK');
        // The final part must be the exact remainder.
        $last = $session['total_chunks'] - 1;
        $this->sendPart($user, $session['upload_id'], $last, str_repeat('x', 1024))
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_CHUNK');
        // An index beyond the plan is refused too.
        $this->sendPart($user, $session['upload_id'], $session['total_chunks'], 'x')->assertStatus(422);
    }

    public function test_duplicate_and_out_of_order_parts_assemble_correctly(): void
    {
        $user = $this->user();
        $audio = $this->wav(1);
        $session = $this->open($user, $audio);
        $n = $session['total_chunks'];

        $order = array_reverse(range(0, $n - 1));
        $this->sendAll($user, $session, $audio, $order);
        // Re-sending parts that already landed is harmless and does not inflate the count.
        $this->sendPart($user, $session['upload_id'], 3, substr($audio, 3 * 1024, 1024))
            ->assertOk()->assertJsonPath('received', $n);

        $this->complete($user, $session['upload_id'])->assertCreated();

        $lecture = Lecture::firstOrFail();
        $this->assertSame(strlen($audio), (int) $lecture->audio_size);
        $this->assertSame($audio, Storage::disk('private')->get($lecture->audio_path));
    }

    public function test_resume_reports_received_parts_and_missing_ones_block_completion(): void
    {
        $user = $this->user();
        $audio = $this->wav(1);
        $session = $this->open($user, $audio);

        $this->sendAll($user, $session, $audio, [0, 1, 5]);

        $this->actingAs($user)->getJson("/api/v1/lectures/uploads/{$session['upload_id']}")
            ->assertOk()->assertJsonPath('received_chunks', [0, 1, 5]);

        $this->complete($user, $session['upload_id'])
            ->assertStatus(409)->assertJsonPath('code', 'INCOMPLETE_UPLOAD')
            ->assertJsonPath('missing_chunks.0', 2);

        $this->assertSame(0, Lecture::count());
    }

    public function test_completing_twice_creates_one_lecture(): void
    {
        $user = $this->user();
        $audio = $this->wav(1);
        $session = $this->open($user, $audio);
        $this->sendAll($user, $session, $audio);

        $this->complete($user, $session['upload_id'])->assertCreated();
        $this->complete($user, $session['upload_id'])->assertNotFound();

        $this->assertSame(1, Lecture::count());
    }

    public function test_a_concurrent_complete_is_refused_while_the_first_is_running(): void
    {
        $user = $this->user();
        $audio = $this->wav(1);
        $session = $this->open($user, $audio);
        $this->sendAll($user, $session, $audio);

        $lock = Cache::lock("lecture-upload-complete:{$session['upload_id']}", 60);
        $this->assertTrue($lock->get());

        $this->complete($user, $session['upload_id'])
            ->assertStatus(409)->assertJsonPath('code', 'UPLOAD_IN_PROGRESS');
        $this->assertSame(0, Lecture::count());

        $lock->release();
        $this->complete($user, $session['upload_id'])->assertCreated();
        $this->assertSame(1, Lecture::count());
    }

    public function test_aborting_discards_the_staged_parts(): void
    {
        $user = $this->user();
        $audio = $this->wav(1);
        $session = $this->open($user, $audio);
        $this->sendAll($user, $session, $audio, [0, 1]);

        $this->actingAs($user)->deleteJson("/api/v1/lectures/uploads/{$session['upload_id']}")->assertOk();

        $this->assertEmpty(Storage::disk('private')->allFiles("chunked-uploads/{$user->id}"));
        $this->actingAs($user)->getJson("/api/v1/lectures/uploads/{$session['upload_id']}")->assertNotFound();
    }

    public function test_invalid_audio_is_rejected_at_completion_and_staging_is_cleaned(): void
    {
        $user = $this->user();
        $junk = str_repeat('A', 3000);
        $session = $this->actingAs($user)->postJson('/api/v1/lectures/uploads', [
            'file_name' => 'notes.txt', 'size' => strlen($junk),
        ])->assertCreated()->json();
        $this->sendAll($user, $session, $junk);

        $this->complete($user, $session['upload_id'])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_FILE');

        $this->assertSame(0, Lecture::count());
        $this->assertEmpty(Storage::disk('private')->allFiles("chunked-uploads/{$user->id}"));
    }

    // --- authorization ---------------------------------------------------------

    public function test_every_upload_route_requires_authentication(): void
    {
        $id = '11111111-1111-4111-8111-111111111111';
        $this->postJson('/api/v1/lectures/uploads', ['file_name' => 'a.wav', 'size' => 10])->assertUnauthorized();
        $this->postJson("/api/v1/lectures/uploads/{$id}/chunks", [])->assertUnauthorized();
        $this->postJson("/api/v1/lectures/uploads/{$id}/complete", [])->assertUnauthorized();
        $this->getJson("/api/v1/lectures/uploads/{$id}")->assertUnauthorized();
        $this->deleteJson("/api/v1/lectures/uploads/{$id}")->assertUnauthorized();
        $this->getJson('/api/v1/lectures')->assertUnauthorized();
        $this->getJson('/api/v1/lectures/1')->assertUnauthorized();
        $this->deleteJson('/api/v1/lectures/1')->assertUnauthorized();
        $this->postJson('/api/v1/lectures/1/retry')->assertUnauthorized();
    }

    public function test_another_student_cannot_complete_or_abort_an_upload(): void
    {
        $owner = $this->user();
        $intruder = $this->user('b@example.com');
        $audio = $this->wav(1);
        $session = $this->open($owner, $audio);
        $this->sendAll($owner, $session, $audio);

        $this->complete($intruder, $session['upload_id'])->assertNotFound();
        $this->actingAs($intruder)->deleteJson("/api/v1/lectures/uploads/{$session['upload_id']}")->assertNotFound();

        // The owner's staged upload is untouched and still completes.
        $this->complete($owner, $session['upload_id'])->assertCreated();
        $this->assertSame($owner->id, Lecture::firstOrFail()->user_id);
    }

    public function test_lecture_routes_are_owner_scoped(): void
    {
        $owner = $this->user();
        $other = $this->user('b@example.com');
        $course = Course::create(['user_id' => $owner->id, 'name' => 'C']);
        $lecture = Lecture::create([
            'user_id' => $owner->id, 'course_id' => $course->id, 'title' => 'L', 'lecture_no' => 1,
            'audio_path' => 'lectures/x.wav', 'audio_mime' => 'audio/wav', 'audio_size' => 1,
            'status' => LectureStatus::Failed, 'failure_reason' => 'boom',
        ]);

        $this->actingAs($other)->getJson("/api/v1/lectures/{$lecture->id}")->assertNotFound();
        $this->actingAs($other)->deleteJson("/api/v1/lectures/{$lecture->id}")->assertNotFound();
        $this->actingAs($other)->postJson("/api/v1/lectures/{$lecture->id}/retry")->assertNotFound();
        $this->actingAs($other)->getJson('/api/v1/lectures')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($other)->getJson("/api/v1/lectures?course_id={$course->id}")->assertOk()->assertJsonCount(0, 'data');

        $this->assertNull($lecture->fresh()->deleted_at);
        $this->actingAs($owner)->getJson('/api/v1/lectures')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($owner)->postJson("/api/v1/lectures/{$lecture->id}/retry")->assertOk()
            ->assertJsonPath('status', 'queued');
    }

    // --- flag-gated free-plan rules (CLIENT DECISIONS, default off) -------------

    private function fakeProbe(?int $seconds): void
    {
        $this->mock(AudioDurationProbe::class, fn ($m) => $m->shouldReceive('seconds')->andReturn($seconds));
    }

    private function simple(User $user, array $extra = [])
    {
        $course = Course::firstOrCreate(['user_id' => $user->id, 'name' => 'C']);

        return $this->actingAs($user)->post('/api/v1/lectures', array_merge([
            'audio' => UploadedFile::fake()->createWithContent('l.wav', $this->wav(1)),
            'course_id' => $course->id, 'lecture_no' => 1,
        ], $extra), ['Accept' => 'application/json']);
    }

    public function test_unknown_duration_is_allowed_by_default_and_refused_when_flagged(): void
    {
        $this->fakeProbe(null);
        $user = $this->user();

        $this->simple($user)->assertCreated();

        config()->set('services.lectures.reject_unknown_duration', true);
        $this->simple($user)->assertStatus(422)->assertJsonPath('code', 'LECTURE_DURATION_UNKNOWN');
        // A client-reported length is still honoured (browser-recorded WebM case).
        $this->simple($user, ['duration_seconds' => 60])->assertCreated();

        // Uncapped plans are never affected.
        $paid = $this->user('p@example.com');
        $this->subscribe($paid, 'student');
        $this->simple($paid)->assertCreated();
    }

    public function test_monthly_minutes_are_not_enforced_unless_enabled(): void
    {
        $this->fakeProbe(100 * 60);
        $user = $this->user();
        config()->set('services.lectures.monthly_minutes_free', 120);
        // Free plan allows 3 uploads/month; two 100-minute lectures pass with the flag off.
        $this->simple($user)->assertCreated();
        $this->simple($user)->assertCreated();
    }

    public function test_monthly_minutes_ledger_when_enabled(): void
    {
        config()->set('services.lectures.monthly_minutes_enabled', true);
        config()->set('services.lectures.monthly_minutes_free', 120);
        $user = $this->user();
        $other = $this->user('o@example.com');

        $this->fakeProbe(100 * 60);
        $this->simple($user)->assertCreated();
        // 100 + 30 > 120
        $this->fakeProbe(30 * 60);
        $this->simple($user)->assertStatus(422)->assertJsonPath('code', 'MONTHLY_MINUTES_EXCEEDED')
            ->assertJsonPath('used_minutes', 100);
        // 100 + 20 = 120 is allowed.
        $this->fakeProbe(20 * 60);
        $this->simple($user)->assertCreated();

        // Archiving does not hand minutes back.
        Lecture::where('user_id', $user->id)->get()->each->delete();
        $this->fakeProbe(5 * 60);
        $this->simple($user)->assertStatus(422)->assertJsonPath('code', 'MONTHLY_MINUTES_EXCEEDED');

        // Other users and paid plans are independent.
        $this->simple($other)->assertCreated();
        $paid = $this->user('p@example.com');
        $this->subscribe($paid, 'student');
        $this->fakeProbe(500 * 60);
        $this->simple($paid)->assertCreated();
    }
}
