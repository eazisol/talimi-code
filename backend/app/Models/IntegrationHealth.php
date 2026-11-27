<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntegrationHealth extends Model
{
    protected $table = 'integration_health';

    protected $fillable = [
        'integration_key', 'environment', 'status', 'config_version', 'last_tested_at', 'last_success_at', 'last_failure_at',
        'latency_ms', 'consecutive_failures', 'last_error_category', 'last_error_message', 'checks',
    ];

    protected $casts = ['checks' => 'array', 'last_tested_at' => 'datetime', 'last_success_at' => 'datetime', 'last_failure_at' => 'datetime'];
}
