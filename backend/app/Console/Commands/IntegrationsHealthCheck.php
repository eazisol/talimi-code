<?php

namespace App\Console\Commands;

use App\Integrations\DTOs\HealthStatus;
use App\Integrations\Registry\IntegrationRegistry;
use App\Integrations\Services\IntegrationHealthService;
use App\Integrations\Services\IntegrationManager;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Optional scheduled/manual health check. NOT scheduled by default (the staging Scheduler stays disabled
 * until approved). Cost-safe: it only runs the providers' own non-billing connection tests, skips
 * integrations that are disabled/unconfigured/unsupported, and never sends an email.
 *
 *   php artisan integrations:health            all
 *   php artisan integrations:health gemini     one
 */
class IntegrationsHealthCheck extends Command
{
    protected $signature = 'integrations:health {provider? : integration key}';

    protected $description = 'Run the non-billing connection test of registered integrations and record their health.';

    public function handle(IntegrationRegistry $registry, IntegrationManager $manager, IntegrationHealthService $health): int
    {
        $system = User::where('role', 'admin')->orderBy('id')->first();
        if (! $system) {
            $this->warn('No admin account exists; nothing to attribute the checks to.');

            return self::FAILURE;
        }
        $keys = $this->argument('provider') ? [$this->argument('provider')] : array_keys($registry->all());
        foreach ($keys as $key) {
            $summary = $health->summary($key);
            if (! ($registry->get($key)->meta()['supports_test'] ?? false) || in_array($summary['status'], [HealthStatus::DISABLED, HealthStatus::NOT_CONFIGURED, HealthStatus::UNSUPPORTED], true)) {
                $this->line("skip  {$key} ({$summary['status']})");
                continue;
            }
            $result = $manager->test($key, 'active', $system);
            $this->line(str_pad($key, 22).$result['status']);
        }

        return self::SUCCESS;
    }
}
