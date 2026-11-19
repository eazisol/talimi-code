<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\MentorAvailability;
use App\Models\MentorProfile;
use App\Models\User;
use Database\Seeders\MentorSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MentorMarketplaceB4Test extends TestCase
{
    use RefreshDatabase;

    private const AR = 'العربية';

    private function user(string $email, string $role = 'mentor', bool $plan = false): User
    {
        $user = User::create(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password', 'role' => $role]);
        if ($plan) {
            $user->forceFill(['provider_plan_active' => true, 'provider_plan_activated_at' => now()])->save();
        }

        return $user->fresh();
    }

    private function profile(User $user, string $status = 'approved', array $extra = []): MentorProfile
    {
        return MentorProfile::create(array_merge([
            'user_id' => $user->id,
            'slug' => 'm-'.$user->id,
            'profession' => 'Tutor',
            'field' => 'Physics',
            'languages' => ['English', self::AR],
            'verification_status' => $status,
            'is_listed' => $status === 'approved',
        ], $extra));
    }

    public function test_demo_seeder_makes_demo_mentor_visible_locally_only(): void
    {
        (new MentorSeeder)->run();
        $this->getJson('/api/v1/mentors')->assertOk()->assertJsonPath('total', 1);

        User::query()->delete();
        $this->app['env'] = 'production';
        (new MentorSeeder)->run();
        $this->assertFalse((bool) User::where('email', 'mentor@talimi.app')->first()->provider_plan_active);
        $this->getJson('/api/v1/mentors')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_only_approved_listed_plan_active_mentors_are_listed(): void
    {
        $this->profile($this->user('ok@example.com', 'mentor', true));
        $noPlan = $this->user('noplan@example.com');
        $this->profile($noPlan);
        $this->profile($this->user('pend@example.com', 'mentor', true), 'pending');
        $this->profile($this->user('rej@example.com', 'mentor', true), 'rejected');
        $this->profile($this->user('unl@example.com', 'mentor', true), 'approved', ['is_listed' => false]);

        $this->assertSame(1, $this->getJson('/api/v1/mentors')->assertOk()->json('total'));
        $this->getJson('/api/v1/mentors/m-'.$noPlan->id)->assertNotFound();
    }

    public function test_language_availability_query_filters_and_pagination(): void
    {
        $a = $this->profile($this->user('a@example.com', 'mentor', true), 'approved', ['languages' => ['English'], 'field' => 'Biology']);
        $b = $this->profile($this->user('b@example.com', 'mentor', true), 'approved', ['languages' => [self::AR], 'field' => 'Physics']);
        MentorAvailability::create(['mentor_profile_id' => $b->id, 'weekday' => 1, 'start_time' => '09:00', 'end_time' => '12:00', 'slot_minutes' => 30]);

        $this->assertSame(1, $this->getJson('/api/v1/mentors?language=English')->json('total'));
        $this->assertSame($a->slug, $this->getJson('/api/v1/mentors?language=English')->json('data.0.id'));
        $this->assertSame($b->slug, $this->getJson('/api/v1/mentors?'.http_build_query(['language' => self::AR]))->json('data.0.id'));
        $this->assertSame($b->slug, $this->getJson('/api/v1/mentors?available=1')->json('data.0.id'));
        $this->assertSame(1, $this->getJson('/api/v1/mentors?field=Biology')->json('total'));
        $this->assertSame(1, $this->getJson('/api/v1/mentors?q=Biolo')->json('total'));
        $this->assertSame(2, $this->getJson('/api/v1/mentors')->json('total'));

        $page = $this->getJson('/api/v1/mentors?per_page=1&page=2')->assertOk();
        $this->assertSame(2, $page->json('last_page'));
        $this->assertCount(1, $page->json('data'));

        $langs = $this->getJson('/api/v1/mentors/filters')->json('data.languages');
        $this->assertEqualsCanonicalizing(['English', self::AR], $langs);
    }

    public function test_public_payload_hides_private_review_fields_and_avatar(): void
    {
        $m = $this->user('p@example.com', 'mentor', true);
        $m->forceFill(['avatar_path' => 'avatars/x.png'])->save();
        $this->profile($m, 'approved', ['rejection_reason' => 'old', 'certificate_path' => 'certificates/x.pdf']);

        $public = $this->getJson('/api/v1/mentors/m-'.$m->id)->assertOk()->json('data');
        $this->assertArrayNotHasKey('rejection_reason', $public);
        $this->assertArrayNotHasKey('email', $public);
        $this->assertArrayNotHasKey('has_certificate', $public);
        $this->assertNull($public['avatar_url']);

        $own = $this->actingAs($m)->getJson('/api/v1/mentor/profile')->assertOk()->json('data');
        $this->assertTrue($own['has_certificate']);
        $this->assertNotNull($own['avatar_url']);
    }

    public function test_role_boundaries_and_unauthenticated(): void
    {
        $student = $this->user('s@example.com', 'student');
        $mentor = $this->user('mm@example.com');
        $profile = $this->profile($mentor, 'pending');

        $this->getJson('/api/v1/mentor/profile')->assertUnauthorized();
        $this->getJson('/api/v1/admin/mentors')->assertUnauthorized();
        $this->actingAs($student)->getJson('/api/v1/mentor/profile')->assertForbidden();
        $this->actingAs($student)->putJson('/api/v1/mentor/profile', ['bio' => 'x'])->assertForbidden();
        $this->actingAs($mentor)->getJson('/api/v1/admin/mentors')->assertForbidden();
        $this->actingAs($mentor)->postJson("/api/v1/admin/mentors/{$profile->id}/approve")->assertForbidden();
        $this->actingAs($mentor)->getJson("/api/v1/admin/mentors/{$profile->id}/certificate")->assertForbidden();
        $this->actingAs($student)->postJson("/api/v1/admin/mentors/{$profile->id}/reject", ['reason' => 'x'])->assertForbidden();
    }

    public function test_student_cannot_upload_a_certificate(): void
    {
        Storage::fake('local');
        $student = $this->user('s2@example.com', 'student');
        $file = UploadedFile::fake()->create('c.pdf', 10, 'application/pdf');
        $this->actingAs($student)->post('/api/v1/mentor/profile/certificate', ['certificate' => $file], ['Accept' => 'application/json'])->assertForbidden();
        $this->assertSame(0, MentorProfile::count());
    }

    public function test_mentor_edits_only_their_own_profile_and_certificate(): void
    {
        Storage::fake('local');
        $a = $this->user('ma@example.com');
        $b = $this->user('mb@example.com');
        $pb = $this->profile($b, 'pending', ['bio' => 'B bio']);

        $this->actingAs($a)->putJson('/api/v1/mentor/profile', ['bio' => 'A bio', 'profile_id' => $pb->id, 'user_id' => $b->id])->assertOk();
        $this->assertSame('B bio', $pb->fresh()->bio);
        $this->assertSame('A bio', MentorProfile::where('user_id', $a->id)->value('bio'));

        $file = UploadedFile::fake()->create('c.pdf', 50, 'application/pdf');
        $this->actingAs($a)->post('/api/v1/mentor/profile/certificate', ['certificate' => $file], ['Accept' => 'application/json'])->assertCreated();
        $this->assertNull($pb->fresh()->certificate_path);
        $path = MentorProfile::where('user_id', $a->id)->value('certificate_path');
        $this->assertStringStartsWith("certificates/{$a->id}/", $path);
        Storage::disk('local')->assertExists($path);

        $pa = MentorProfile::where('user_id', $a->id)->first();
        $this->actingAs($b)->getJson("/api/v1/admin/mentors/{$pa->id}/certificate")->assertForbidden();
    }

    public function test_certificate_validation_rejects_bad_type_and_size(): void
    {
        Storage::fake('local');
        $m = $this->user('mv@example.com');
        $h = ['Accept' => 'application/json'];
        $this->actingAs($m)->post('/api/v1/mentor/profile/certificate', ['certificate' => UploadedFile::fake()->create('x.exe', 10, 'application/x-msdownload')], $h)->assertStatus(422);
        $this->actingAs($m)->post('/api/v1/mentor/profile/certificate', ['certificate' => UploadedFile::fake()->create('x.php', 10, 'text/x-php')], $h)->assertStatus(422);
        $this->actingAs($m)->post('/api/v1/mentor/profile/certificate', ['certificate' => UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf')], $h)->assertStatus(422);
        $this->actingAs($m)->post('/api/v1/mentor/profile/certificate', [], $h)->assertStatus(422);
        $this->actingAs($m)->post('/api/v1/mentor/profile/certificate', ['certificate' => UploadedFile::fake()->image('ok.png')], $h)->assertCreated();
    }

    public function test_review_flow_reject_resubmit_approve_with_notifications(): void
    {
        $admin = $this->user('adm@example.com', 'admin');
        $m = $this->user('flow@example.com');
        $p = $this->profile($m, 'pending', ['certificate_path' => 'certificates/'.$m->id.'/cert.pdf']);

        $this->actingAs($admin)->postJson("/api/v1/admin/mentors/{$p->id}/reject", [])->assertStatus(422);
        $this->actingAs($admin)->postJson("/api/v1/admin/mentors/{$p->id}/reject", ['reason' => 'Blurry scan'])->assertOk()
            ->assertJsonPath('data.verification_status', 'rejected');
        $this->assertDatabaseHas('notifications', ['user_id' => $m->id, 'type' => 'mentor.rejected']);

        $this->actingAs($m)->getJson('/api/v1/mentor/profile')->assertJsonPath('data.rejection_reason', 'Blurry scan');
        $this->getJson('/api/v1/mentors/'.$p->slug)->assertNotFound();

        // Editing the profile after a rejection resubmits it.
        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['bio' => 'Fixed'])->assertOk()
            ->assertJsonPath('data.verification_status', 'pending')
            ->assertJsonPath('data.rejection_reason', null);
        $this->actingAs($admin)->getJson('/api/v1/admin/mentors?status=pending')->assertJsonPath('counts.pending', 1);

        $this->actingAs($admin)->postJson("/api/v1/admin/mentors/{$p->id}/approve")->assertOk()
            ->assertJsonPath('data.verification_status', 'approved');
        $this->assertDatabaseHas('notifications', ['user_id' => $m->id, 'type' => 'mentor.approved']);
        $this->assertGreaterThanOrEqual(2, AppNotification::where('user_id', $m->id)->count());

        // Approved but plan inactive: still hidden. Plan on: visible.
        $this->getJson('/api/v1/mentors')->assertJsonPath('total', 0);
        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$m->id}", ['provider_plan_active' => true])->assertOk();
        $this->getJson('/api/v1/mentors')->assertJsonPath('total', 1);

        // Profile edits are reflected in the public profile.
        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['bio' => 'Brand new bio', 'languages' => ['Hebrew']])->assertOk();
        $this->getJson('/api/v1/mentors/'.$p->slug)->assertJsonPath('data.bio', 'Brand new bio')->assertJsonPath('data.languages.0', 'Hebrew');
    }

    public function test_provider_gating_is_not_bypassed_by_admin_approval_alone(): void
    {
        $admin = $this->user('adm2@example.com', 'admin');
        $m = $this->user('gate@example.com');
        $p = $this->profile($m, 'pending', ['certificate_path' => 'certificates/'.$m->id.'/cert.pdf']);
        $this->actingAs($admin)->postJson("/api/v1/admin/mentors/{$p->id}/approve")->assertOk();
        $this->actingAs($m)->getJson('/api/v1/mentor/availability')->assertForbidden()->assertJsonPath('code', 'PROVIDER_PLAN_INACTIVE');
    }

    public function test_is_listed_cannot_be_forced_before_approval(): void
    {
        $m = $this->user('force@example.com');
        $this->profile($m, 'pending');
        $this->actingAs($m)->putJson('/api/v1/mentor/profile', ['is_listed' => true])->assertStatus(422);
    }
}
