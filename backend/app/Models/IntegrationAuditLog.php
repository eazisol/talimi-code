<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Append-only. Updating or deleting a row through the model throws, and no controller exposes either
 * operation. Only the retention command (which deletes by age through the query builder) may prune it.
 */
class IntegrationAuditLog extends Model
{
    public $timestamps = false;

    protected $table = 'integration_audit_logs';

    protected $fillable = ['integration_key', 'environment', 'admin_id', 'admin_email', 'action', 'status', 'changed_fields', 'config_version', 'detail', 'ip', 'created_at'];

    protected $casts = ['changed_fields' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Integration audit records cannot be modified.'));
        static::deleting(fn () => throw new LogicException('Integration audit records cannot be deleted.'));
    }
}
