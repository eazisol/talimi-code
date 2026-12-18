<?php

namespace App\Integrations\Services;

use App\Integrations\Security\Redactor;
use App\Models\IntegrationAuditLog;
use App\Models\User;

/** Writes append-only audit rows. Only field NAMES are recorded, never values. */
class IntegrationAudit
{
    /**
     * @param  array<int, string>  $fields
     */
    public function log(?string $integration, string $action, ?User $admin, array $fields = [], ?int $version = null, string $status = 'success', ?string $detail = null): IntegrationAuditLog
    {
        return IntegrationAuditLog::create([
            'integration_key' => $integration,
            'environment' => config('integrations.environment'),
            'admin_id' => $admin?->id,
            'admin_email' => $admin?->email,
            'action' => $action,
            'status' => $status,
            'changed_fields' => array_values(array_unique($fields)),
            'config_version' => $version,
            'detail' => $detail !== null ? Redactor::clean($detail, [], 480) : null,
            'ip' => request()?->ip(),
            'created_at' => now(),
        ]);
    }
}
