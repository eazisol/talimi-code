<?php

namespace App\Console\Commands;

use App\Integrations\Services\IntegrationErrors;
use App\Models\IntegrationTestResult;
use App\Models\IntegrationVersion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retention for the integration store: retired credentials are not kept forever.
 *  - Superseded versions older than the retention period lose their encrypted secrets (the row, its masks
 *    and its audit trail stay, so history is preserved but the credential is gone).
 *  - Only the newest N superseded versions keep their secrets at all.
 *  - Old test results and aggregated errors are deleted by age.
 * The audit log is never pruned here.
 */
class IntegrationsPrune extends Command
{
    protected $signature = 'integrations:prune';

    protected $description = 'Erase retired credential versions, old test results and old errors according to the retention policy.';

    public function handle(IntegrationErrors $errors): int
    {
        $days = (int) config('integrations.retention.superseded_secret_days', 90);
        $keep = (int) config('integrations.retention.keep_superseded_versions', 5);

        $erased = 0;
        foreach (IntegrationVersion::where('status', 'superseded')->whereNotNull('secrets_encrypted')->orderByDesc('version')->get()->groupBy(fn ($v) => $v->integration_key.'|'.$v->environment) as $versions) {
            foreach ($versions->values() as $index => $version) {
                $old = $version->updated_at && $version->updated_at->lt(now()->subDays($days));
                if ($old || $index >= $keep) {
                    $version->update(['secrets_encrypted' => null, 'secret_masks' => null, 'secrets_erased_at' => now()]);
                    $erased++;
                }
            }
        }

        $tests = IntegrationTestResult::where('created_at', '<', now()->subDays((int) config('integrations.retention.test_result_days', 90)))->delete();
        $errs = $errors->prune();
        $this->info("Erased secrets of {$erased} retired version(s); removed {$tests} test result(s) and {$errs} error row(s).");

        return self::SUCCESS;
    }
}
