<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RequiresStagingHost;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Releases an e-mail address by moving ONE existing staging test account to a unique archived address,
 * and can give the address back (rollback). The account itself and every related record stay exactly as they
 * are: the account is never deleted, suspended, renamed or given another role, and its password is untouched.
 * Only `users.email` changes.
 *
 * Safety rules:
 *  - Staging only (same guard as talimi:create-test-accounts).
 *  - It reports by default. Nothing changes without --apply, and --apply needs BOTH --confirm-disposable and
 *    the owner's exact approval phrase, which the report prints for the specific account and host.
 *  - The account must match --user-id, --expect-email and --expect-role exactly. Accounts with role admin are never moved.
 *  - It refuses accounts that show real use: any order, any completed session, any review.
 *    Everything else it finds (sessions, chats, posts, files, tokens) is listed for the owner to judge.
 *  - The archived address encodes the original one, so the rollback needs nothing but the account id:
 *      archived-user-<id>-<hex of the original address>@archive.invalid
 *    (".invalid" can never receive mail).
 */
class ReleaseAccountEmail extends Command
{
    use RequiresStagingHost;

    protected $signature = 'talimi:release-account-email
        {--staging-host= : Host of APP_URL, repeated to confirm this is the staging server}
        {--user-id= : Id of the existing account whose e-mail is to be released}
        {--expect-email= : The e-mail that account must have right now}
        {--expect-role= : The role that account must have right now (student or mentor)}
        {--confirm-disposable : I have read the report and this is a disposable staging test account}
        {--approval= : The exact owner approval phrase printed by the report}
        {--apply : Perform the change (without it the command only reports)}
        {--restore : Roll back: give an archived account its original e-mail back}
        {--restore-email= : With --restore: the original e-mail to give back}';

    protected $description = 'Move one staging test account to a unique archived e-mail (reversible), or restore it';

    private const ARCHIVE_DOMAIN = 'archive.invalid';

    public function handle(): int
    {
        if (! $this->stagingHostIsConfirmed()) {
            return self::FAILURE;
        }

        $id = (string) $this->option('user-id');
        if (! ctype_digit($id) || (int) $id < 1) {
            $this->error('Pass --user-id=<number>.');

            return self::FAILURE;
        }
        $user = User::find((int) $id);
        if (! $user) {
            $this->error("No user with id {$id}.");

            return self::FAILURE;
        }

        return $this->option('restore') ? $this->restore($user) : $this->release($user);
    }

    // ------------------------------------------------------------------------------------- release

    private function release(User $user): int
    {
        $host = $this->host();
        $expectEmail = strtolower(trim((string) $this->option('expect-email')));
        $expectRole = trim((string) $this->option('expect-role'));
        if ($expectEmail === '' || $expectRole === '') {
            $this->error('Pass --expect-email=<current e-mail> and --expect-role=<current role> so the exact account is confirmed.');

            return self::FAILURE;
        }

        $problems = [];
        if (strtolower($user->email) !== $expectEmail) {
            $problems[] = "Account {$user->id} has a different e-mail from --expect-email.";
        }
        if ($user->role !== $expectRole) {
            $problems[] = "Account {$user->id} has role '{$user->role}', not '{$expectRole}'.";
        }
        if ($user->role === 'admin') {
            $problems[] = 'Accounts with role admin are never moved by this command.';
        }

        $facts = $this->inspect($user);
        if ($facts === null) {
            return self::FAILURE; // the safety inspection could not be completed: never carry on without it
        }
        $this->report($user, $facts);
        foreach ($this->hardRefusals($facts) as $reason) {
            $problems[] = $reason;
        }

        $archived = $this->archivedEmail($user->id, $user->email);
        if (User::where('email', $archived)->exists()) {
            $problems[] = 'The archive address is already in use.';
        }
        $phrase = "I APPROVE RELEASING {$user->email} FROM USER {$user->id} ON {$host}";
        $rollback = $this->rollbackCommand($user->id, $user->email);

        if ($problems !== []) {
            foreach ($problems as $p) {
                $this->error('REFUSED: '.$p);
            }
            $this->error('Nothing was changed. This account is not confirmed to be a disposable staging test account.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->line("Plan: change ONLY the e-mail of user {$user->id}");
        $this->line("   from: {$user->email}");
        $this->line("   to:   {$archived}");
        $this->line('The account, its role, password, status, profile and every related record stay as they are. Nothing is deleted.');

        if (! $this->option('apply')) {
            $this->newLine();
            $this->info('REPORT ONLY: nothing was changed. If the owner approves, run:');
            $this->line($this->applyCommand($user, $expectRole, $phrase));
            $this->line('Rollback later with:');
            $this->line($rollback);

            return self::SUCCESS;
        }

        if (! $this->option('confirm-disposable') || (string) $this->option('approval') !== $phrase) {
            $this->error('REFUSED: --apply needs --confirm-disposable and --approval="'.$phrase.'" (the exact phrase). Nothing was changed.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($user, $expectEmail, $archived) {
            $fresh = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless(strtolower($fresh->email) === $expectEmail && $fresh->role !== 'admin', 409, 'The account changed while the command ran.');
            abort_if(User::where('email', $archived)->exists(), 409, 'The archive address is already in use.');
            $fresh->forceFill(['email' => $archived])->save();
        });
        Log::info('talimi:release-account-email moved an account e-mail to its archive address', ['user_id' => $user->id, 'host' => $host]);

        $this->info("DONE: user {$user->id} now has the e-mail {$archived}. {$user->email} is free.");
        $this->line('Rollback (only after the new account that took the address has been archived or removed by the owner):');
        $this->line($rollback);

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------------------------ restore

    private function restore(User $user): int
    {
        $host = $this->host();
        $original = strtolower(trim((string) $this->option('restore-email')));
        if ($original === '') {
            $this->error('Pass --restore-email=<the original e-mail> with --restore.');

            return self::FAILURE;
        }

        $problems = [];
        $decoded = $this->decodeArchivedEmail($user->email, $user->id);
        if ($decoded === null) {
            $problems[] = "Account {$user->id} does not have an archive address, so there is nothing to restore.";
        } elseif ($decoded !== $original) {
            $problems[] = "The archive address of account {$user->id} belongs to a different original e-mail than --restore-email.";
        }
        $taken = User::where('email', $original)->first();
        if ($taken) {
            $problems[] = "{$original} is in use by user {$taken->id} (role {$taken->role}). The owner must archive or remove that account first; nothing is changed automatically.";
        }

        $phrase = "I APPROVE RESTORING {$original} TO USER {$user->id} ON {$host}";
        $this->line("Account {$user->id} ({$user->role}), current e-mail {$user->email}");
        if ($problems !== []) {
            foreach ($problems as $p) {
                $this->error('REFUSED: '.$p);
            }
            $this->error('Nothing was changed.');

            return self::FAILURE;
        }
        $this->line("Plan: change ONLY the e-mail of user {$user->id} back to {$original}.");

        if (! $this->option('apply')) {
            $this->info('REPORT ONLY: nothing was changed. To restore, run the same command with:');
            $this->line('  --apply --approval="'.$phrase.'"');

            return self::SUCCESS;
        }
        if ((string) $this->option('approval') !== $phrase) {
            $this->error('REFUSED: --apply needs --approval="'.$phrase.'" (the exact phrase). Nothing was changed.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($user, $original) {
            $fresh = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if(User::where('email', $original)->where('id', '!=', $user->id)->exists(), 409, 'The address was taken while the command ran.');
            $fresh->forceFill(['email' => $original])->save();
        });
        Log::info('talimi:release-account-email restored an account e-mail', ['user_id' => $user->id, 'host' => $host]);
        $this->info("DONE: user {$user->id} has the e-mail {$original} again.");

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------------------------- helpers

    private function host(): string
    {
        return strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
    }

    private function archivedEmail(int $id, string $email): string
    {
        return 'archived-user-'.$id.'-'.bin2hex(strtolower($email)).'@'.self::ARCHIVE_DOMAIN;
    }

    private function decodeArchivedEmail(string $email, int $id): ?string
    {
        if (! preg_match('/^archived-user-'.$id.'-([0-9a-f]+)@'.preg_quote(self::ARCHIVE_DOMAIN, '/').'$/', $email, $m)) {
            return null;
        }
        $decoded = @hex2bin($m[1]);

        return $decoded === false ? null : $decoded;
    }

    private function commandBase(): string
    {
        return 'php artisan talimi:release-account-email --staging-host='.$this->host();
    }

    private function applyCommand(User $user, string $role, string $phrase): string
    {
        return $this->commandBase()." --user-id={$user->id} --expect-email={$user->email} --expect-role={$role} --confirm-disposable --apply --approval=\"{$phrase}\"";
    }

    private function rollbackCommand(int $id, string $original): string
    {
        return $this->commandBase()." --user-id={$id} --restore --restore-email={$original} --apply --approval=\"I APPROVE RESTORING {$original} TO USER {$id} ON {$this->host()}\"";
    }

    /**
     * Every table and column the inspection reads. They are checked against the real schema first and a
     * mismatch stops the command: a safety check is never skipped or counted as zero (SQLite quietly treats
     * an unknown quoted column as text, MySQL raises an error, so the schema is verified explicitly).
     *
     * @var array<string, array<int, string>>
     */
    public const REQUIRED_COLUMNS = [
        'orders' => ['user_id', 'status'],
        'mentor_sessions' => ['id', 'mentor_id', 'student_id', 'status', 'mentor_profile_id'],
        'session_reviews' => ['mentor_session_id', 'mentor_profile_id', 'student_id'],
        'mentor_profiles' => ['id', 'user_id'],
        'mentor_availability' => ['mentor_profile_id'],
        'conversations' => ['student_id', 'mentor_id'],
        'conversation_messages' => ['sender_id'],
        'forum_threads' => ['user_id'],
        'forum_replies' => ['user_id'],
        'calendar_events' => ['user_id'],
        'lectures' => ['user_id'],
        'courses' => ['user_id'],
        'books' => ['user_id'],
        'notifications' => ['user_id'],
        'student_verifications' => ['user_id'],
        'support_reports' => ['user_id'],
        'personal_access_tokens' => ['tokenable_type', 'tokenable_id'],
        'users' => ['google_id', 'role'],
    ];

    /** @return array<string, int>|null counts of related records, or null (with an error printed) when they cannot be read safely */
    private function inspect(User $user): ?array
    {
        $missing = [];
        foreach (self::REQUIRED_COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                $missing[] = "{$table} (table missing)";

                continue;
            }
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    $missing[] = "{$table}.{$column}";
                }
            }
        }
        if ($missing !== []) {
            $this->error('REFUSED: the safety inspection cannot be done because this database does not have: '.implode(', ', $missing).'. Nothing was changed. Do not treat the account as disposable.');

            return null;
        }

        try {
            return $this->facts($user);
        } catch (\Throwable $e) {
            $this->error('REFUSED: the safety inspection failed ('.class_basename($e).': '.$e->getMessage().'). Nothing was changed. Do not treat the account as disposable.');

            return null;
        }
    }

    /** @return array<string, int> */
    private function facts(User $user): array
    {
        $id = $user->id;
        // Every column used in a query below goes through $c, which re-checks it against the real schema and
        // throws when it is missing, so no query can ever read (or silently miscount) a column that is not there.
        $c = function (string $table, string $column): string {
            if (! Schema::hasColumn($table, $column)) {
                throw new \RuntimeException("{$table}.{$column} does not exist");
            }

            return $column;
        };
        $count = fn (string $table, \Closure $where): int => (int) $where(DB::table($table))->count();
        $either = fn ($q, string $table, string $a, string $b) => $q->where(fn ($w) => $w->where($c($table, $a), $id)->orWhere($c($table, $b), $id));

        // Reviews hang off a session and a provider profile, not off a user id: count them through the
        // account's own reviews (student side), its provider profile and, indirectly, its sessions.
        $profileIds = DB::table('mentor_profiles')->where($c('mentor_profiles', 'user_id'), $id)->pluck($c('mentor_profiles', 'id'));
        $sessionIds = $either(DB::table('mentor_sessions'), 'mentor_sessions', 'mentor_id', 'student_id')->pluck($c('mentor_sessions', 'id'));

        return [
            'orders' => $count('orders', fn ($q) => $q->where($c('orders', 'user_id'), $id)),
            'paid orders' => $count('orders', fn ($q) => $q->where($c('orders', 'user_id'), $id)->where($c('orders', 'status'), 'paid')),
            'sessions as provider' => $count('mentor_sessions', fn ($q) => $q->where($c('mentor_sessions', 'mentor_id'), $id)),
            'sessions as student' => $count('mentor_sessions', fn ($q) => $q->where($c('mentor_sessions', 'student_id'), $id)),
            'completed sessions' => $count('mentor_sessions', fn ($q) => $either($q->where($c('mentor_sessions', 'status'), 'completed'), 'mentor_sessions', 'mentor_id', 'student_id')),
            'reviews' => $count('session_reviews', fn ($q) => $q->where(fn ($w) => $w
                ->where($c('session_reviews', 'student_id'), $id)
                ->orWhereIn($c('session_reviews', 'mentor_profile_id'), $profileIds)
                ->orWhereIn($c('session_reviews', 'mentor_session_id'), $sessionIds))),
            'availability rules' => $count('mentor_availability', fn ($q) => $q->whereIn($c('mentor_availability', 'mentor_profile_id'), $profileIds)),
            'conversations' => $count('conversations', fn ($q) => $either($q, 'conversations', 'mentor_id', 'student_id')),
            'chat messages sent' => $count('conversation_messages', fn ($q) => $q->where($c('conversation_messages', 'sender_id'), $id)),
            'forum threads' => $count('forum_threads', fn ($q) => $q->where($c('forum_threads', 'user_id'), $id)),
            'forum replies' => $count('forum_replies', fn ($q) => $q->where($c('forum_replies', 'user_id'), $id)),
            'calendar events' => $count('calendar_events', fn ($q) => $q->where($c('calendar_events', 'user_id'), $id)),
            'lectures' => $count('lectures', fn ($q) => $q->where($c('lectures', 'user_id'), $id)),
            'courses' => $count('courses', fn ($q) => $q->where($c('courses', 'user_id'), $id)),
            'books' => $count('books', fn ($q) => $q->where($c('books', 'user_id'), $id)),
            'notifications' => $count('notifications', fn ($q) => $q->where($c('notifications', 'user_id'), $id)),
            'student verifications' => $count('student_verifications', fn ($q) => $q->where($c('student_verifications', 'user_id'), $id)),
            'issue reports' => $count('support_reports', fn ($q) => $q->where($c('support_reports', 'user_id'), $id)),
            'login tokens' => $count('personal_access_tokens', fn ($q) => $q->where($c('personal_access_tokens', 'tokenable_type'), User::class)->where($c('personal_access_tokens', 'tokenable_id'), $id)),
            'google account linked' => (int) ($user->google_id !== null && $user->google_id !== ''),
        ];
    }

    /** @param array<string, int> $facts @return array<int, string> */
    private function hardRefusals(array $facts): array
    {
        $reasons = [];
        foreach (['orders' => 'orders', 'completed sessions' => 'completed sessions', 'reviews' => 'reviews'] as $key => $label) {
            if (($facts[$key] ?? 0) > 0) {
                $reasons[] = "The account has {$facts[$key]} {$label}: it shows real use.";
            }
        }

        return $reasons;
    }

    /** @param array<string, int> $facts */
    private function report(User $user, array $facts): void
    {
        $this->line('Account to inspect (read only):');
        $this->table(['Field', 'Value'], [
            ['id', $user->id],
            ['name', $user->name],
            ['e-mail', $user->email],
            ['role', $user->role],
            ['status', $user->status],
            ['created', (string) $user->created_at],
            ['e-mail verified', $user->email_verified_at ? 'yes' : 'no'],
            ['provider profile', $user->mentorProfile ? "slug {$user->mentorProfile->slug}, {$user->mentorProfile->verification_status}, listed ".($user->mentorProfile->is_listed ? 'yes' : 'no') : 'none'],
        ]);
        $this->line('Related data (counts only; none of it will be touched):');
        $this->table(['Record', 'Count'], array_map(fn ($k, $v) => [$k, $v], array_keys($facts), $facts));
        $this->line('Automatic refusal if the account has any order, completed session or review. These counts are evidence for the owner, not proof that the account is a disposable test account: the owner decides after reading them.');
    }
}
