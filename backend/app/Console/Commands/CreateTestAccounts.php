<?php

namespace App\Console\Commands;

use App\Models\MentorAvailability;
use App\Models\MentorProfile;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Creates the three client testing accounts (student, provider, admin) on a STAGING installation.
 *
 * Safety rules:
 *  - Refuses to run unless --staging-host equals the host of APP_URL and that host is local or a staging
 *    host (it must contain "staging"). Production hosts are refused.
 *  - Never modifies an existing user: no password reset, no role change, no profile change.
 *  - The plan is computed first. Nothing is created while any of the three e-mails already belongs to a
 *    user with a different role (CONFLICT), or while some accounts exist and others do not unless
 *    --skip-existing is passed to create only the missing ones. --dry-run prints this plan and exactly
 *    what a real run would do, and creates nothing.
 *  - Each new account gets its own random password, printed once to the console. Nothing is written to a
 *    file or to the log, and no password is stored anywhere in the repository.
 *
 * Exit codes: 0 = done or nothing to do, 1 = refused or role conflict, 2 = existing accounts need an owner decision.
 */
class CreateTestAccounts extends Command
{
    protected $signature = 'talimi:create-test-accounts
        {--staging-host= : Host of APP_URL, repeated to confirm this is the staging server (e.g. api-staging.talimi.co)}
        {--only= : Comma-separated roles to handle: student,mentor,admin (default all three)}
        {--skip-existing : Create only the missing accounts and leave the existing ones untouched}
        {--dry-run : Show the plan and what a real run would do; creates nothing and prints no passwords}';

    protected $description = 'Create the student, provider and admin client testing accounts on staging (idempotent, never overwrites)';

    /** @var array<string, array{email: string, name: string}> */
    private const ACCOUNTS = [
        'student' => ['email' => 'student@talimi.co', 'name' => 'Client Test Student'],
        'mentor' => ['email' => 'mentor@talimi.co', 'name' => 'Client Test Provider'],
        'admin' => ['email' => 'admin@talimi.co', 'name' => 'Client Test Admin'],
    ];

    /** Production hosts that must never be used, even if they happen to contain "staging". */
    private const PRODUCTION_HOSTS = ['talimi.co', 'www.talimi.co', 'api.talimi.co', 'beta.talimi.co', 'app.talimi.co'];

    public function handle(): int
    {
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        if (! $this->hostIsAllowed($host)) {
            return self::FAILURE;
        }

        $roles = $this->selectedRoles();
        if ($roles === null) {
            return self::FAILURE;
        }

        // ---- plan: nothing is written until the whole plan has been looked at ---------------------
        $plan = [];
        foreach ($roles as $role) {
            $spec = self::ACCOUNTS[$role];
            $existing = User::where('email', $spec['email'])->first();
            $plan[$role] = [
                'spec' => $spec,
                'existing' => $existing,
                'state' => $existing === null ? 'create' : ($existing->role === $role ? 'exists' : 'conflict'),
            ];
        }

        $this->table(['E-mail', 'Wanted role', 'State'], array_map(
            fn (string $role, array $p) => [$p['spec']['email'], $role, $this->describe($p)],
            array_keys($plan),
            $plan,
        ));

        $conflicts = array_filter($plan, fn ($p) => $p['state'] === 'conflict');
        $existing = array_filter($plan, fn ($p) => $p['state'] === 'exists');
        $missing = array_filter($plan, fn ($p) => $p['state'] === 'create');
        $skip = (bool) $this->option('skip-existing');
        $dry = (bool) $this->option('dry-run');

        foreach ($conflicts as $p) {
            $this->error("CONFLICT: {$p['spec']['email']} already belongs to a user with role '{$p['existing']->role}' (id {$p['existing']->id}). It will not be changed.");
        }
        foreach ($existing as $role => $p) {
            $this->warn("EXISTS: {$p['spec']['email']} is already registered with role {$role} (id {$p['existing']->id}, status {$p['existing']->status}, created {$p['existing']->created_at}). It will not be changed and NO password will be issued for it."
                .($role === 'admin' ? ' It may come from the admin seeder (ADMIN_SEED_EMAIL); use that account\'s existing password, or choose another admin address.' : ''));
        }

        // ---- decision -----------------------------------------------------------------------------
        $verdict = match (true) {
            $conflicts !== [] => ['refused', 'No account will be created while a role conflict exists.', self::FAILURE],
            $missing === [] && $existing !== [] => ['nothing', 'Every requested account already exists; nothing to do.', self::SUCCESS],
            $existing !== [] && ! $skip => ['refused', 'Some accounts exist and others do not. Nothing will be created; run again with --skip-existing to create only the missing ones.', 2],
            default => ['go', 'Will create: '.implode(', ', array_map(fn ($p) => $p['spec']['email'], $missing)).'.', self::SUCCESS],
        };

        if ($dry) {
            $this->info('DRY RUN: a real run would do the following. '.$verdict[1].' No account was created.');

            return $verdict[2];
        }
        if ($verdict[0] !== 'go') {
            $verdict[0] === 'refused' ? $this->error($verdict[1]) : $this->info($verdict[1]);

            return $verdict[2];
        }

        // ---- create -------------------------------------------------------------------------------
        $created = [];
        foreach ($missing as $role => $p) {
            $password = $this->makePassword();
            DB::transaction(fn () => $this->create($role, $p['spec'], $password));
            $created[] = [$p['spec']['email'], $role, $password];
        }

        $this->newLine();
        $this->warn('TEMPORARY PASSWORDS: shown once and never stored. Copy them into a password manager or a one-time secret link now; do not send them by e-mail or chat, and do not paste them into the repository.');
        $this->table(['E-mail', 'Role', 'Temporary password'], $created);

        return $existing !== [] ? 2 : self::SUCCESS; // 2: some existing accounts were left for the owner to decide
    }

    /** @return array<int, string>|null */
    private function selectedRoles(): ?array
    {
        $only = collect(explode(',', (string) $this->option('only')))
            ->map(fn ($r) => trim($r))->filter()->values();
        if ($only->isEmpty()) {
            return array_keys(self::ACCOUNTS);
        }
        $unknown = $only->diff(array_keys(self::ACCOUNTS));
        if ($unknown->isNotEmpty()) {
            $this->error('Unknown role(s): '.$unknown->implode(', ').'. Use student, mentor, admin.');

            return null;
        }

        return $only->all();
    }

    /** @param array{existing: ?User, state: string} $p */
    private function describe(array $p): string
    {
        return match ($p['state']) {
            'create' => 'does not exist: would be created',
            'exists' => 'EXISTS with the same role: left untouched, no password issued',
            default => "CONFLICT: exists with role '{$p['existing']->role}': left untouched",
        };
    }

    private function hostIsAllowed(string $host): bool
    {
        $confirmed = strtolower(trim((string) $this->option('staging-host')));

        if ($confirmed === '') {
            $this->error('Refusing to run: pass --staging-host=<host of APP_URL> to confirm this is the staging server.');

            return false;
        }
        if ($host === '' || $confirmed !== $host) {
            $this->error("Refusing to run: --staging-host '{$confirmed}' does not match the host of APP_URL ('{$host}').");

            return false;
        }
        if (in_array($host, self::PRODUCTION_HOSTS, true)) {
            $this->error("Refusing to run: '{$host}' is a production host.");

            return false;
        }
        $isLocal = in_array($host, ['localhost', '127.0.0.1'], true);
        if (! $isLocal && ! str_contains($host, 'staging')) {
            $this->error("Refusing to run: '{$host}' is not a staging host (its name must contain 'staging').");

            return false;
        }

        return true;
    }

    /** @param array{email: string, name: string} $spec */
    private function create(string $role, array $spec, string $password): void
    {
        $user = User::create([
            'name' => $spec['name'],
            'email' => $spec['email'],
            'password' => $password,   // hashed by the model cast
            'role' => $role,
            'locale' => 'en',
            'country' => 'Israel',
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        if ($role !== 'mentor') {
            return;
        }

        // Provider: plan switched on, profile approved and listed, a weekly schedule and prices to book against.
        $user->forceFill(['provider_plan_active' => true, 'provider_plan_activated_at' => now()])->save();
        $profile = MentorProfile::create([
            'user_id' => $user->id,
            'slug' => MentorProfile::uniqueSlug($user->name),
            'profession' => 'Test provider',
            'field' => 'General',
            'bio' => 'Staging test provider account for client testing.',
            'languages' => ['en'],
            'tags' => ['staging-test'],
            'timezone' => 'Asia/Jerusalem',
            'chat_price_cents' => 500,
            'zoom_price_cents' => 1000,
            'verification_status' => 'approved',
            'verified_at' => now(),
            'is_listed' => true,
        ]);
        foreach ([0, 1, 2, 3, 4] as $weekday) { // Sunday to Thursday
            MentorAvailability::create([
                'mentor_profile_id' => $profile->id,
                'weekday' => $weekday,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'slot_minutes' => 60,
            ]);
        }
    }

    /** 20 characters from an unambiguous alphabet, with at least one lower, upper, digit and symbol. */
    private function makePassword(): string
    {
        $sets = [
            'abcdefghijkmnpqrstuvwxyz',
            'ABCDEFGHJKLMNPQRSTUVWXYZ',
            '23456789',
            '-_.!',
        ];
        $all = implode('', $sets);
        $chars = array_map(fn (string $set) => $set[random_int(0, strlen($set) - 1)], $sets);
        while (count($chars) < 20) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        for ($i = count($chars) - 1; $i > 0; $i--) { // Fisher-Yates with a CSPRNG
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }
}
