<?php

namespace Tests\Feature;

use App\Models\College;
use App\Models\Major;
use App\Models\StudentVerification;
use App\Models\SupportReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Batch 5 (E): account, avatar, password, onboarding, verification, reports. */
class B5AccountProfileTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email = 'acc@example.com', string $role = 'student'): User
    {
        return User::create(['name' => 'Acc', 'email' => $email, 'password' => 'password123', 'role' => $role]);
    }

    private const JSON = ['Accept' => 'application/json'];

    public function test_profile_can_be_saved_when_optional_fields_are_empty(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->putJson('/api/v1/profile', [
            'name' => 'X', 'phone' => null, 'country' => null, 'college_id' => null, 'major_id' => null, 'study_year' => null, 'locale' => 'en',
        ])->assertOk();
    }

    /** Multipart profile edit sends "" for unused selects; those must not 422 on exists/integer. */
    public function test_profile_multipart_accepts_blank_optional_ids(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->post('/api/v1/profile', [
            '_method' => 'PUT',
            'name' => 'Blank Ids',
            'college_id' => '',
            'major_id' => '',
            'study_year' => '',
            'bio' => 'Studying biology',
            'locale' => 'en',
        ], self::JSON)->assertOk()->assertJsonPath('user.name', 'Blank Ids')
            ->assertJsonPath('user.bio', 'Studying biology');

        $fresh = $user->fresh();
        $this->assertNull($fresh->college_id);
        $this->assertNull($fresh->major_id);
        $this->assertNull($fresh->study_year);
    }

    public function test_bio_is_saved_and_returned(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->putJson('/api/v1/profile', ['bio' => 'Second-year biology student'])
            ->assertOk()->assertJsonPath('user.bio', 'Second-year biology student');
        $this->assertSame('Second-year biology student', $user->fresh()->bio);

        $this->actingAs($user)->putJson('/api/v1/profile', ['bio' => str_repeat('x', 1001)])
            ->assertStatus(422)->assertJsonValidationErrors(['bio']);
    }

    public function test_avatar_upload_replaces_and_deletes_the_old_file_and_rejects_bad_types(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();

        $this->actingAs($user)->post('/api/v1/profile', [
            '_method' => 'PUT', 'avatar' => UploadedFile::fake()->image('a.png', 100, 100),
        ], self::JSON)->assertOk();
        $first = $user->fresh()->avatar_path;
        Storage::disk('private')->assertExists($first);

        $this->actingAs($user)->post('/api/v1/profile', [
            '_method' => 'PUT', 'avatar' => UploadedFile::fake()->image('b.jpg', 100, 100),
        ], self::JSON)->assertOk()->assertJsonPath('user.avatar_url', url('/api/v1/profile/avatar'));
        $second = $user->fresh()->avatar_path;
        $this->assertNotSame($first, $second);
        Storage::disk('private')->assertMissing($first);
        Storage::disk('private')->assertExists($second);

        foreach ([
            UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'),
            UploadedFile::fake()->image('big.png')->size(3000),
            UploadedFile::fake()->image('anim.gif'),
        ] as $bad) {
            $this->actingAs($user)->post('/api/v1/profile', ['_method' => 'PUT', 'avatar' => $bad], self::JSON)
                ->assertStatus(422)->assertJsonValidationErrors(['avatar']);
        }
        $this->assertSame($second, $user->fresh()->avatar_path);
    }

    public function test_avatar_is_private_to_its_owner_and_requires_auth(): void
    {
        Storage::fake('private');
        $owner = $this->makeUser();
        $other = $this->makeUser('other@example.com');
        Storage::disk('private')->put('avatars/o.png', 'bytes');
        $owner->update(['avatar_path' => 'avatars/o.png']);

        $this->getJson('/api/v1/profile/avatar')->assertUnauthorized();
        $this->actingAs($other)->get('/api/v1/profile/avatar')->assertNotFound();
        $this->actingAs($owner)->get('/api/v1/profile/avatar')->assertOk();
    }

    public function test_password_change_requires_current_password_and_revokes_only_other_tokens(): void
    {
        $user = $this->makeUser();
        $current = $user->createToken('current')->plainTextToken;
        $user->createToken('other-device');
        $this->assertSame(2, $user->tokens()->count());

        $h = ['Authorization' => 'Bearer '.$current];
        $this->putJson('/api/v1/profile/password', [
            'current_password' => 'wrong', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ], $h)->assertStatus(400)->assertJsonPath('code', 'INVALID_PASSWORD');
        $this->assertSame(2, $user->tokens()->count());

        $this->putJson('/api/v1/profile/password', [
            'current_password' => 'password123', 'password' => 'short', 'password_confirmation' => 'short',
        ], $h)->assertStatus(422)->assertJsonValidationErrors(['password']);
        $this->putJson('/api/v1/profile/password', [
            'current_password' => 'password123', 'password' => 'password123', 'password_confirmation' => 'password123',
        ], $h)->assertStatus(422)->assertJsonValidationErrors(['password']);
        $this->putJson('/api/v1/profile/password', [
            'current_password' => 'password123', 'password' => 'new-password-1', 'password_confirmation' => 'different',
        ], $h)->assertStatus(422);

        $this->putJson('/api/v1/profile/password', [
            'current_password' => 'password123', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ], $h)->assertOk();

        $this->assertSame(1, $user->tokens()->count());
        $this->assertSame('current', $user->tokens()->first()->name);
        $this->postJson('/api/v1/auth/login', ['email' => 'acc@example.com', 'password' => 'password123'])->assertStatus(401);
        $this->postJson('/api/v1/auth/login', ['email' => 'acc@example.com', 'password' => 'new-password-1'])->assertOk();
    }

    public function test_profile_endpoints_require_auth(): void
    {
        $this->putJson('/api/v1/profile/password', [])->assertUnauthorized();
        $this->putJson('/api/v1/profile', ['name' => 'x'])->assertUnauthorized();
    }

    public function test_logout_revokes_only_the_current_token(): void
    {
        $user = $this->makeUser();
        $a = $user->createToken('a')->plainTextToken;
        $user->createToken('b');

        $this->postJson('/api/v1/auth/logout', [], ['Authorization' => 'Bearer '.$a])->assertOk();
        $this->assertSame(1, $user->tokens()->count());
        $this->assertSame(1, $user->tokens()->where('name', 'b')->count());
    }

    public function test_locale_and_preferences_validation(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->putJson('/api/v1/profile', ['locale' => 'fr'])->assertStatus(422)->assertJsonValidationErrors(['locale']);
        $this->actingAs($user)->putJson('/api/v1/profile', ['locale' => 'ar'])->assertOk()->assertJsonPath('user.locale', 'ar');
        $this->actingAs($user)->putJson('/api/v1/profile', ['notification_preferences' => ['product_updates' => true]])
            ->assertOk()
            ->assertJsonPath('user.notification_preferences.product_updates', true)
            ->assertJsonPath('user.notification_preferences.email_sessions', true);
    }

    public function test_onboarding_validates_and_saves_and_requires_auth(): void
    {
        $this->postJson('/api/v1/auth/onboarding', [])->assertUnauthorized();
        $college = College::create(['name' => 'Eng', 'country' => 'IL']);
        $major = Major::create(['name' => 'CS']);
        $user = $this->makeUser();

        $this->actingAs($user)->postJson('/api/v1/auth/onboarding', ['locale' => 'en'])
            ->assertStatus(422)->assertJsonValidationErrors(['country']);
        $this->actingAs($user)->postJson('/api/v1/auth/onboarding', ['country' => 'IL', 'locale' => 'xx'])
            ->assertStatus(422)->assertJsonValidationErrors(['locale']);
        $this->actingAs($user)->postJson('/api/v1/auth/onboarding', ['country' => 'IL', 'locale' => 'he', 'college_id' => 9999])
            ->assertStatus(422)->assertJsonValidationErrors(['college_id']);
        $this->actingAs($user)->postJson('/api/v1/auth/onboarding', ['country' => 'IL', 'locale' => 'he', 'study_year' => 11])
            ->assertStatus(422)->assertJsonValidationErrors(['study_year']);

        // Recommended default (client-authorised 2026-12-10): country, institution, major and academic year are all required for students.
        $this->actingAs($user)->postJson('/api/v1/auth/onboarding', ['country' => 'IL', 'locale' => 'he'])
            ->assertStatus(422)->assertJsonValidationErrors(['college_id', 'major_id', 'study_year']);
        // ...and an administrator may make them optional (Admin > Onboarding forms).
        \Illuminate\Support\Facades\DB::table('onboarding_fields')->where('audience', 'student')->whereIn('key', ['institution', 'major', 'year'])->update(['required' => false]);
        $this->actingAs($user)->postJson('/api/v1/auth/onboarding', ['country' => 'IL', 'locale' => 'he'])->assertOk();
        $this->actingAs($user)->postJson('/api/v1/auth/onboarding', [
            'country' => 'IL', 'locale' => 'ar', 'college_id' => $college->id, 'major_id' => $major->id, 'study_year' => 2,
        ])->assertOk()->assertJsonPath('user.college_id', $college->id)->assertJsonPath('user.locale', 'ar');
    }

    public function test_student_verification_upload_status_and_boundaries(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        $other = $this->makeUser('o@example.com');

        $this->getJson('/api/v1/student/verification')->assertUnauthorized();
        $this->postJson('/api/v1/student/verification', [])->assertUnauthorized();
        $this->actingAs($user)->getJson('/api/v1/student/verification')->assertOk()->assertJsonPath('data', null);

        $this->actingAs($user)->postJson('/api/v1/student/verification', [])->assertStatus(422)->assertJsonValidationErrors(['proof']);
        $this->actingAs($user)->post('/api/v1/student/verification', ['proof' => UploadedFile::fake()->create('x.exe', 5, 'application/octet-stream')], self::JSON)
            ->assertStatus(422)->assertJsonValidationErrors(['proof']);
        $this->actingAs($user)->post('/api/v1/student/verification', ['proof' => UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf')], self::JSON)
            ->assertStatus(422)->assertJsonValidationErrors(['proof']);

        $this->actingAs($user)->post('/api/v1/student/verification', ['proof' => UploadedFile::fake()->create('id.pdf', 50, 'application/pdf')], self::JSON)
            ->assertCreated()->assertJsonPath('data.status', 'pending');
        $first = StudentVerification::where('user_id', $user->id)->firstOrFail();
        $this->actingAs($user)->post('/api/v1/student/verification', ['proof' => UploadedFile::fake()->image('id.png')], self::JSON)->assertCreated();
        $this->assertSame(1, StudentVerification::where('user_id', $user->id)->count());
        Storage::disk('local')->assertMissing($first->proof_path);

        $this->actingAs($user)->getJson('/api/v1/student/verification')->assertOk()->assertJsonMissingPath('data.proof_path');
        $this->actingAs($other)->getJson('/api/v1/student/verification')->assertOk()->assertJsonPath('data', null);
        $this->actingAs($user)->getJson('/api/v1/admin/student-verifications')->assertForbidden();
    }

    public function test_an_approved_student_cannot_overwrite_their_approved_proof(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        StudentVerification::create(['user_id' => $user->id, 'proof_path' => 'p/x.pdf', 'proof_mime' => 'application/pdf', 'status' => 'approved']);

        $this->actingAs($user)->post('/api/v1/student/verification', ['proof' => UploadedFile::fake()->create('id.pdf', 50, 'application/pdf')], self::JSON)
            ->assertStatus(409)->assertJsonPath('code', 'ALREADY_VERIFIED');
        $this->assertTrue($user->fresh()->isVerifiedStudent());
    }

    public function test_a_rejected_student_can_resubmit(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        StudentVerification::create(['user_id' => $user->id, 'proof_path' => 'p/x.pdf', 'proof_mime' => 'application/pdf', 'status' => 'rejected', 'rejection_reason' => 'blurry']);

        $this->actingAs($user)->post('/api/v1/student/verification', ['proof' => UploadedFile::fake()->create('id.pdf', 50, 'application/pdf')], self::JSON)
            ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.rejection_reason', null);
    }

    public function test_support_report_validation_privacy_and_auth(): void
    {
        Storage::fake('private');
        $this->postJson('/api/v1/support/reports', ['description' => 'a long enough description'])->assertUnauthorized();

        $user = $this->makeUser();
        $this->actingAs($user)->post('/api/v1/support/reports', [
            'description' => 'Valid description here', 'screenshot' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
        ], self::JSON)->assertStatus(422)->assertJsonValidationErrors(['screenshot']);
        $this->actingAs($user)->post('/api/v1/support/reports', [
            'description' => 'Valid description here', 'screenshot' => UploadedFile::fake()->image('big.png')->size(4200),
        ], self::JSON)->assertStatus(422)->assertJsonValidationErrors(['screenshot']);
        $this->actingAs($user)->postJson('/api/v1/support/reports', ['description' => str_repeat('a', 4001)])->assertStatus(422);

        $this->actingAs($user)->post('/api/v1/support/reports', [
            'description' => 'Valid description here', 'page' => '/books', 'screenshot' => UploadedFile::fake()->image('ok.png'),
        ], self::JSON)->assertCreated();
        $report = SupportReport::firstOrFail();
        $this->assertSame($user->id, $report->user_id);

        $other = $this->makeUser('o2@example.com');
        $this->actingAs($other)->get("/api/v1/admin/support-reports/{$report->id}/screenshot")->assertForbidden();
        $this->actingAs($user)->get("/api/v1/admin/support-reports/{$report->id}/screenshot")->assertForbidden();
    }
}
