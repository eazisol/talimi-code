<?php

namespace App\Console\Commands;

use App\Models\Plan;
use Illuminate\Console\Command;

/**
 * Targeted data fix (LB-01): the Free plan's marketing highlights still read "3 recordings / month" on databases seeded
 * before the weekly allowance. Touches ONLY the `highlights` of the `free` plan, and ONLY the two outdated lines; prices,
 * features (quota enforcement) and every other plan stay untouched. Idempotent. Use --dry-run first.
 */
class SyncFreePlanHighlights extends Command
{
    protected $signature = 'plans:sync-free-highlights {--dry-run : Show the change without saving}';

    protected $description = 'Replace the outdated monthly Free-plan highlight lines with the weekly allowance wording';

    public function handle(): int
    {
        $plan = Plan::where('code', 'free')->first();
        if (! $plan) {
            $this->warn('No free plan found; nothing to do.');

            return self::SUCCESS;
        }

        $map = [
            '3 recordings / month' => '3 lectures / week',
            '3 lectures / month' => '3 lectures / week',
            'Up to 60 minutes per recording' => 'Up to 120 minutes per lecture',
            'Up to 60 minutes per lecture' => 'Up to 120 minutes per lecture',
        ];
        $old = $plan->highlights ?? [];
        $new = array_values(array_map(fn ($h) => $map[$h] ?? $h, $old));

        if ($new === $old) {
            $this->info('Free plan highlights already current.');

            return self::SUCCESS;
        }
        $this->line('Before: '.json_encode($old));
        $this->line('After:  '.json_encode($new));
        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing saved.');

            return self::SUCCESS;
        }
        $plan->update(['highlights' => $new]);
        $this->info('Free plan highlights updated.');

        return self::SUCCESS;
    }
}
