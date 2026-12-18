<?php

namespace App\Console\Commands\Concerns;

/**
 * Shared "staging only" guard for commands that write test data: --staging-host must repeat the host of
 * APP_URL, and that host must be local or contain "staging". Production hosts are always refused.
 */
trait RequiresStagingHost
{
    /** Hosts that must never be used, even if a name happens to contain "staging". */
    private function productionHosts(): array
    {
        return ['talimi.co', 'www.talimi.co', 'api.talimi.co', 'beta.talimi.co', 'app.talimi.co'];
    }

    private function stagingHostIsConfirmed(): bool
    {
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $confirmed = strtolower(trim((string) $this->option('staging-host')));

        if ($confirmed === '') {
            $this->error('Refusing to run: pass --staging-host=<host of APP_URL> to confirm this is the staging server.');

            return false;
        }
        if ($host === '' || $confirmed !== $host) {
            $this->error("Refusing to run: --staging-host '{$confirmed}' does not match the host of APP_URL ('{$host}').");

            return false;
        }
        if (in_array($host, $this->productionHosts(), true)) {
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
}
