<?php

namespace App\Integrations\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

/**
 * Who may manage integrations, and recent re-authentication.
 *
 *  - The platform owner (ADMIN_SEED_EMAIL) holds every integrations.* permission.
 *  - Any other admin needs an explicit grant stored in users.admin_permissions, which only the server CLI
 *    (integrations:grant-permission) can write. There is no API or UI to grant them, so an admin cannot
 *    give themselves access.
 *  - Students and mentors never hold any of them.
 *  - Sensitive actions additionally need the admin to have confirmed their password within the last
 *    integrations.reauth_ttl seconds (the app has no MFA yet; when it gains one, confirm() is the place to add it).
 */
class IntegrationAccess
{
    public function can(?User $user, string $permission): bool
    {
        if (! $user || $user->role !== 'admin' || ! in_array($permission, (array) config('integrations.permissions'), true)) {
            return false;
        }
        $owner = strtolower((string) config('integrations.owner_email'));
        if ($owner !== '' && strtolower((string) $user->email) === $owner) {
            return true;
        }
        $granted = (array) ($user->admin_permissions ?? []);

        return in_array($permission, $granted, true) || in_array('integrations.*', $granted, true);
    }

    /** @return array<int, string> */
    public function permissionsFor(?User $user): array
    {
        return array_values(array_filter((array) config('integrations.permissions'), fn ($p) => $this->can($user, $p)));
    }

    public function confirm(User $user, string $password, int|string|null $tokenId): bool
    {
        if (! Hash::check($password, (string) $user->password)) {
            return false;
        }
        Cache::put($this->key($user, $tokenId), now()->timestamp, (int) config('integrations.reauth_ttl', 600));

        return true;
    }

    public function isRecent(User $user, int|string|null $tokenId): bool
    {
        return Cache::has($this->key($user, $tokenId));
    }

    public function forget(User $user, int|string|null $tokenId): void
    {
        Cache::forget($this->key($user, $tokenId));
    }

    private function key(User $user, int|string|null $tokenId): string
    {
        return 'integrations:reauth:'.$user->id.':'.($tokenId ?? 'session');
    }
}
