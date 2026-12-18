<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lecture;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AudioDurationProbe;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LectureDurationCapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('private');
        $this->seed(PlanSeeder::class);
    }

    private function makeUser(string $email = 'student@example.com'): User
    {
        return User::create(['name' => 'Student', 'email' => $email, 'password' => 'password']);
    }

    private function subscribe(User $user, string $planCode): void
    {
        Subscription::create([
            'user_id' => $user->id,
            'plan_id' => Plan::where('code', $planCode)->firstOrFail()->id,
            'status' => 'active',
            'started_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
        ]);
    }

    /** PCM WAV: 8 kHz, mono, 16-bit, so duration = data bytes / 16000. */
    private function wavBytes(int $seconds): string
    {
        $data = str_repeat("\x00\x01", 8000 * $seconds);

        return 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('V', 16).pack('v', 1).pack('v', 1)
            .pack('V', 8000).pack('V', 16000).pack('v', 2).pack('v', 16).'data'.pack('V', strlen($data)).$data;
    }

    private function payload(User $user, array $overrides = []): array
    {
        $course = Course::firstOrCreate(['user_id' => $user->id, 'name' => 'Anatomy']);

        return array_merge([
            'audio' => UploadedFile::fake()->createWithContent('lecture.wav', $this->wavBytes(2)),
            'course_id' => $course->id,
            'lecture_no' => 1,
            'language' => 'auto',
        ], $overrides);
    }

    private function fakeProbe(?int $seconds): void
    {
        $this->mock(AudioDurationProbe::class, fn ($mock) => $mock->shouldReceive('seconds')->andReturn($seconds));
    }

    public function test_the_probe_reads_a_real_wav_and_the_length_is_stored(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->post('/api/v1/lectures', $this->payload($user), ['Accept' => 'application/json'])
            ->assertCreated();

        $this->assertSame(2, Lecture::first()->duration_seconds);
    }

    public function test_a_free_account_cannot_upload_a_lecture_over_two_hours(): void
    {
        $this->fakeProbe(121 * 60);
        $user = $this->makeUser();

        $this->actingAs($user)->post('/api/v1/lectures', $this->payload($user), ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'LECTURE_TOO_LONG')
            ->assertJsonPath('max_minutes', 120);

        $this->assertSame(0, Lecture::count());
    }

    public function test_a_free_account_can_upload_a_lecture_within_the_cap(): void
    {
        $this->fakeProbe(119 * 60);
        $user = $this->makeUser();

        $this->actingAs($user)->post('/api/v1/lectures', $this->payload($user), ['Accept' => 'application/json'])
            ->assertCreated();

        $this->assertSame(119 * 60, Lecture::first()->duration_seconds);
    }

    public function test_a_paid_plan_is_not_capped(): void
    {
        $this->fakeProbe(180 * 60);
        $user = $this->makeUser();
        $this->subscribe($user, 'student');

        $this->actingAs($user)->post('/api/v1/lectures', $this->payload($user), ['Accept' => 'application/json'])
            ->assertCreated();
    }

    public function test_the_client_reported_length_is_used_only_when_the_file_has_none(): void
    {
        $this->fakeProbe(null);
        $user = $this->makeUser();

        $this->actingAs($user)->post('/api/v1/lectures', $this->payload($user, ['duration_seconds' => 130 * 60]), ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'LECTURE_TOO_LONG');

        // A short client value cannot override what the file itself says.
        $this->fakeProbe(150 * 60);
        $this->actingAs($user)->post('/api/v1/lectures', $this->payload($user, ['duration_seconds' => 10]), ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_language_accepts_a_typed_name_and_normalizes_known_codes(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->post('/api/v1/lectures', $this->payload($user, ['language' => ' Turkish ']), ['Accept' => 'application/json'])
            ->assertCreated();
        $this->assertSame('Turkish', Lecture::latest('id')->first()->language);

        $this->actingAs($user)->post('/api/v1/lectures', $this->payload($user, ['language' => 'EN', 'audio' => UploadedFile::fake()->createWithContent('other.wav', $this->wavBytes(3))]), ['Accept' => 'application/json'])
            ->assertCreated();
        $this->assertSame('en', Lecture::latest('id')->first()->language);

        $this->actingAs($user)->post('/api/v1/lectures', $this->payload($user, ['language' => '<script>']), ['Accept' => 'application/json'])
            ->assertStatus(422);
    }
}
