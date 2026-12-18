<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row per (integration, environment). See the Integration Management docs. */
class IntegrationConfig extends Model
{
    protected $table = 'integration_configs';

    protected $fillable = ['integration_key', 'environment', 'enabled', 'active_version_id', 'pending_version_id', 'lock_version', 'source', 'schema_version', 'updated_by'];

    protected $casts = ['enabled' => 'boolean', 'lock_version' => 'integer'];
}
