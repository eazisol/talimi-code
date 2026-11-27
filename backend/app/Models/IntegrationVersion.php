<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An immutable snapshot of an integration's settings. The encrypted secrets are HIDDEN from serialization
 * so that no response, log line or export built from this model can contain them, even by accident.
 */
class IntegrationVersion extends Model
{
    protected $table = 'integration_versions';

    protected $fillable = [
        'integration_key', 'environment', 'version', 'status', 'settings', 'secrets_encrypted', 'secret_masks', 'cleared_fields',
        'encryption_key_version', 'source', 'test_status', 'tested_at', 'created_by', 'activated_at', 'secrets_erased_at',
    ];

    protected $hidden = ['secrets_encrypted'];

    protected $casts = [
        'settings' => 'array', 'secret_masks' => 'array', 'cleared_fields' => 'array',
        'tested_at' => 'datetime', 'activated_at' => 'datetime', 'secrets_erased_at' => 'datetime',
    ];
}
