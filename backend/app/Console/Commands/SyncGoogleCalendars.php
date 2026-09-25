<?php

namespace App\Console\Commands;

use App\Jobs\SyncGoogleCalendarJob;
use App\Models\User;
use App\Services\GoogleService;
use Illuminate\Console\Command;

class SyncGoogleCalendars extends Command
{
    protected $signature = 'calendar:sync {--user= : Sync a single user id}';

    protected $description = 'Re-sync connected Google Calendars (one month behind to one month ahead)';

    public function handle(GoogleService $google): int
    {
        $query = User::query()
            ->whereNotNull('google_refresh_token')
            ->when($this->option('user'), fn ($q, $id) => $q->whereKey($id));

        $queued = 0;

        $query->chunkById(100, function ($users) use (&$queued, $google) {
            foreach ($users as $user) {
                if (! $google->hasCalendarAccess($user)) {
                    continue;
                }

                SyncGoogleCalendarJob::dispatch($user);
                $queued++;
            }
        });

        $this->info("Queued {$queued} calendar sync job(s).");

        return self::SUCCESS;
    }
}
