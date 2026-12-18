<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntegrationError extends Model
{
    public $timestamps = false;

    protected $table = 'integration_errors';

    protected $fillable = ['integration_key', 'environment', 'operation', 'category', 'message', 'config_version', 'occurrences', 'reference', 'first_seen_at', 'last_seen_at'];

    protected $casts = ['first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
}
