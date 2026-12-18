<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntegrationTestResult extends Model
{
    public $timestamps = false;

    protected $table = 'integration_test_results';

    protected $fillable = ['integration_key', 'environment', 'version_id', 'config_version', 'status', 'latency_ms', 'checks', 'trigger', 'requested_by', 'created_at'];

    protected $casts = ['checks' => 'array', 'created_at' => 'datetime'];
}
