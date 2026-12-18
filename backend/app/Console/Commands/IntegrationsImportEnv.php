<?php

namespace App\Console\Commands;

use App\Integrations\Registry\IntegrationRegistry;
use App\Integrations\Security\SecretCipher;
use App\Integrations\Services\IntegrationManager;
use Illuminate\Console\Command;

/**
 * One-time (and repeatable) takeover of the settings the server environment already provides.
 *
 *   php artisan integrations:import-env                      dry run of every integration (default)
 *   php artisan integrations:import-env --provider=gemini    dry run of one
 *   php artisan integrations:import-env --apply              really import (asks for confirmation)
 *
 * Output lists field NAMES and counts only: never a value. Secrets are encrypted before they are stored.
 * Integrations that are already database-managed are left alone, placeholders and empty values are ignored,
 * and nothing is removed from .env.
 */
class IntegrationsImportEnv extends Command
{
    protected $signature = 'integrations:import-env {--provider= : Only this integration key} {--apply : Perform the import (default is a dry run)} {--force : Skip the confirmation question}';

    protected $description = 'Import the effective server configuration of registered integrations into the encrypted integration store (dry run by default).';

    public function handle(IntegrationRegistry $registry, IntegrationManager $manager, SecretCipher $cipher): int
    {
        $only = $this->option('provider');
        $keys = array_keys($registry->all());
        if ($only) {
            if (! in_array($only, $keys, true)) {
                $this->error('Unknown integration. Known: '.implode(', ', $keys));

                return self::FAILURE;
            }
            $keys = [$only];
        }

        $apply = (bool) $this->option('apply');
        $rows = [];
        $plans = [];
        foreach ($keys as $key) {
            $plan = $manager->planImport($key);
            if (($registry->get($key)->meta()['status'] ?? '') === 'disabled') {
                continue;
            }
            $plans[$key] = $plan;
            $rows[] = [$key, $plan['already_managed'] ? 'already managed (skipped)' : 'will import', count($plan['will_import']), count($plan['ignored_empty']), count($plan['ignored_placeholder'])];
        }
        $this->table(['Integration', 'State', 'Fields to import', 'Empty (ignored)', 'Placeholder (ignored)'], $rows);
        $this->line('Field names: '.json_encode(array_map(fn ($p) => $p['will_import'], $plans)));

        if (! $apply) {
            $this->info('Dry run: nothing was stored. Re-run with --apply to import.');

            return self::SUCCESS;
        }
        if (! $cipher->isAvailable()) {
            $this->error('INTEGRATIONS_ENCRYPTION_KEYS / INTEGRATIONS_ENCRYPTION_CURRENT are not configured. Run `php artisan integrations:keys generate` and set them in the server environment first.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm('Import these settings into the encrypted store? The .env file is not changed.')) {
            $this->warn('Cancelled.');

            return self::FAILURE;
        }

        $imported = 0;
        foreach ($plans as $key => $plan) {
            if ($plan['already_managed']) {
                continue;
            }
            $manager->ensureManaged($key, null, 'imported');
            $imported++;
            $this->line("  imported {$key}");
        }
        $this->info("Imported {$imported} integration(s). Existing .env values were left in place.");

        return self::SUCCESS;
    }
}
