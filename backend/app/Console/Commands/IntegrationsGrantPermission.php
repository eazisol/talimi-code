<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * The only way to give an admin integrations.* rights (there is deliberately no UI or API for it).
 *
 *   php artisan integrations:grant-permission someone@example.com integrations.view integrations.test
 *   php artisan integrations:grant-permission someone@example.com --revoke integrations.test
 */
class IntegrationsGrantPermission extends Command
{
    protected $signature = 'integrations:grant-permission {email} {permissions* : integrations.* names, or integrations.*} {--revoke}';

    protected $description = 'Grant or revoke Integration Management permissions for an admin (server-side only).';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->where('role', 'admin')->first();
        if (! $user) {
            $this->error('No admin account with that email.');

            return self::FAILURE;
        }
        $allowed = array_merge((array) config('integrations.permissions'), ['integrations.*']);
        $requested = (array) $this->argument('permissions');
        if ($bad = array_diff($requested, $allowed)) {
            $this->error('Unknown permission(s): '.implode(', ', $bad));

            return self::FAILURE;
        }
        $current = (array) ($user->admin_permissions ?? []);
        $next = $this->option('revoke') ? array_values(array_diff($current, $requested)) : array_values(array_unique(array_merge($current, $requested)));
        $user->forceFill(['admin_permissions' => $next ?: null])->save();
        $this->info('Permissions now: '.($next ? implode(', ', $next) : '(none)'));

        return self::SUCCESS;
    }
}
