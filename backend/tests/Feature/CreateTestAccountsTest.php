<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\User;
use App\Services\ProviderAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** talimi:create-test-accounts: staging-only, idempotent, never overwrites, passwords shown once. */
class CreateTestAccountsTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'api-staging.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://'.self::HOST]);
    }

    /** @return array{0: int, 1: string} */
    private function run_(array $options = []): array
    {
        $code = Artisan::call('talimi:create-test-accounts', $options);

        return [$code, Artisan::output()];
    }

    /** @return array<string, string> role => password, read from the console output */
    private function passwords(string $output): array
    {
        preg_match_all('/\|\s*(\S+@talimi\.co)\s*\|\s*(\w+)\s*\|\s*(\S{20})\s*\|/', $output, $m, PREG_SET_ORDER);

        return collect($m)->mapWithKeys(fn ($row) => [$row[2] => $row[3]])->all();
    }

    public function test_it_refuses_without_confirmation_or_on_a_production_or_unknown_host(): void
    {
        [$code, $out] = $this->run_();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('--staging-host', $out);

        [$code] = $this->run_(['--staging-host' => 'other.example.test']);
        $this->assertSame(1, $code); // does not match APP_URL

        foreach (['https://api.talimi.co', 'https://beta.talimi.co', 'https://talimi.co'] as $production) {
            config(['app.url' => $production]);
            [$code, $out] = $this->run_(['--staging-host' => parse_url($production, PHP_URL_HOST)]);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('production host', $out);
        }

        config(['app.url' => 'https://api.example.com']);
        [$code, $out] = $this->run_(['--staging-host' => 'api.example.com']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString("not a staging host", $out);

        $this->assertSame(0, User::count());
    }

    public function test_a_dry_run_creates_nothing_and_prints_no_password(): void
    {
        [$code, $out] = $this->run_(['--staging-host' => self::HOST, '--dry-run' => true]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('would be created', $out);
        $this->assertStringNotContainsString('TEMPORARY PASSWORDS', $out);
        $this->assertSame(0, User::count());
    }

    public function test_it_creates_the_three_accounts_with_working_roles_and_logins(): void
    {
        [$code, $out] = $this->run_(['--staging-host' => self::HOST]);
        $this->assertSame(0, $code);

        $passwords = $this->passwords($out);
        $this->assertEqualsCanonicalizing(['student', 'mentor', 'admin'], array_keys($passwords));
        $this->assertCount(3, array_unique($passwords)); // a separate password for each account

        foreach ($passwords as $password) {
            $this->assertSame(20, strlen($password));
            $this->assertMatchesRegularExpression('/[a-z]/', $password);
            $this->assertMatchesRegularExpression('/[A-Z]/', $password);
            $this->assertMatchesRegularExpression('/[0-9]/', $password);
            $this->assertMatchesRegularExpression('/[-_.!]/', $password);
        }

        $student = User::where('email', 'student@talimi.co')->firstOrFail();
        $mentor = User::where('email', 'mentor@talimi.co')->firstOrFail();
        $admin = User::where('email', 'admin@talimi.co')->firstOrFail();
        $this->assertSame(['student', 'mentor', 'admin'], [$student->role, $mentor->role, $admin->role]);
        foreach ([$student, $mentor, $admin] as $u) {
            $this->assertSame('active', $u->status);
            $this->assertNotNull($u->email_verified_at);
            $this->assertNotSame($passwords[$u->role], $u->password);           // stored hashed
            $this->assertTrue(Hash::check($passwords[$u->role], $u->password));
        }

        // provider: approved, listed, plan on, can take bookings
        $profile = MentorProfile::where('user_id', $mentor->id)->firstOrFail();
        $this->assertSame('approved', $profile->verification_status);
        $this->assertTrue($profile->isPubliclyVisible());
        $this->assertTrue(app(ProviderAccess::class)->status($mentor->fresh())['active']);
        $this->assertSame(5, $profile->availability()->count());
        $this->getJson('/api/v1/mentors')->assertOk()->assertSee($profile->slug);

        // every account logs in and gets the right role back
        foreach (['student', 'mentor', 'admin'] as $role) {
            $this->postJson('/api/v1/auth/login', ['email' => "{$role}@talimi.co", 'password' => $passwords[$role]])
                ->assertOk()->assertJsonPath('user.role', $role);
        }
        $this->postJson('/api/v1/auth/login', ['email' => 'student@talimi.co', 'password' => $passwords['mentor']])
            ->assertUnauthorized(); // passwords are not interchangeable

        // role permissions
        $this->actingAs($admin)->getJson('/api/v1/admin/stats')->assertOk();
        $this->actingAs($student)->getJson('/api/v1/admin/stats')->assertForbidden();
        $this->actingAs($mentor)->getJson('/api/v1/admin/stats')->assertForbidden();
        $this->actingAs($student)->getJson('/api/v1/dashboard')->assertOk();
        $this->actingAs($mentor)->getJson('/api/v1/mentor/profile')->assertOk();
        $this->actingAs($student)->getJson('/api/v1/mentor/earnings/summary')->assertForbidden();
    }

    public function test_running_it_again_changes_nothing_and_prints_no_passwords(): void
    {
        $this->run_(['--staging-host' => self::HOST]);
        $before = User::orderBy('id')->get(['id', 'email', 'password', 'role', 'updated_at'])->toArray();
        $profiles = MentorProfile::count();

        [$code, $out] = $this->run_(['--staging-host' => self::HOST]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('left untouched', $out);
        $this->assertStringNotContainsString('TEMPORARY PASSWORDS', $out);
        $this->assertSame($before, User::orderBy('id')->get(['id', 'email', 'password', 'role', 'updated_at'])->toArray());
        $this->assertSame($profiles, MentorProfile::count());
    }

    public function test_a_role_conflict_stops_everything_and_nothing_is_overwritten(): void
    {
        $existing = User::create(['name' => 'Someone', 'email' => 'admin@talimi.co', 'password' => 'Original-Passw0rd!', 'role' => 'student']);
        $hash = $existing->fresh()->password;

        foreach ([[], ['--skip-existing' => true]] as $extra) {
            [$code, $out] = $this->run_(['--staging-host' => self::HOST] + $extra);

            $this->assertSame(1, $code);
            $this->assertStringContainsString("CONFLICT: admin@talimi.co already belongs to a user with role 'student'", $out);
            $this->assertStringContainsString('No account will be created while a role conflict exists', $out);
            $this->assertSame(1, User::count());                 // not even the student or the provider
            $this->assertSame([], $this->passwords($out));
        }
        $fresh = $existing->fresh();
        $this->assertSame('student', $fresh->role);
        $this->assertSame('Someone', $fresh->name);
        $this->assertSame($hash, $fresh->password);
    }

    public function test_dry_run_reports_every_existing_account_before_anything_is_created(): void
    {
        // the situation expected on staging: the admin seeder already made admin@talimi.co
        $admin = User::create(['name' => 'Seeded Admin', 'email' => 'admin@talimi.co', 'password' => 'Seeded-Passw0rd!', 'role' => 'admin']);

        [$code, $out] = $this->run_(['--staging-host' => self::HOST, '--dry-run' => true]);

        $this->assertSame(2, $code);                                       // needs an owner decision
        $this->assertStringContainsString('EXISTS: admin@talimi.co is already registered with role admin', $out);
        $this->assertStringContainsString("id {$admin->id}", $out);
        $this->assertStringContainsString('NO password will be issued', $out);
        $this->assertStringContainsString('admin seeder', $out);
        $this->assertStringContainsString('run again with --skip-existing', $out);
        $this->assertStringContainsString('No account was created', $out);
        $this->assertSame(1, User::count());

        // a role conflict is reported as such by the dry run too, with exit code 1
        $admin->forceFill(['role' => 'student'])->save();
        [$code, $out] = $this->run_(['--staging-host' => self::HOST, '--dry-run' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('CONFLICT', $out);
        $this->assertSame(1, User::count());
    }

    public function test_with_an_existing_admin_nothing_is_created_unless_skip_existing_is_given(): void
    {
        $admin = User::create(['name' => 'Seeded Admin', 'email' => 'admin@talimi.co', 'password' => 'Seeded-Passw0rd!', 'role' => 'admin']);
        $hash = $admin->fresh()->password;

        [$code, $out] = $this->run_(['--staging-host' => self::HOST]);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('Nothing will be created', $out);
        $this->assertSame(1, User::count());
        $this->assertSame([], $this->passwords($out));

        [$code, $out] = $this->run_(['--staging-host' => self::HOST, '--skip-existing' => true]);
        $this->assertSame(2, $code);                                       // the existing admin is still left for the owner
        $this->assertEqualsCanonicalizing(['student', 'mentor'], array_keys($this->passwords($out)));
        $this->assertSame(3, User::count());
        $fresh = $admin->fresh();
        $this->assertSame($hash, $fresh->password);                         // no automatic reset
        $this->assertSame('Seeded Admin', $fresh->name);
        $this->assertSame('admin', $fresh->role);
    }

    public function test_only_limits_the_roles_and_rejects_unknown_ones(): void
    {
        [$code] = $this->run_(['--staging-host' => self::HOST, '--only' => 'student']);
        $this->assertSame(0, $code);
        $this->assertSame(['student@talimi.co'], User::pluck('email')->all());

        [$code, $out] = $this->run_(['--staging-host' => self::HOST, '--only' => 'owner']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Unknown role', $out);
    }
}
