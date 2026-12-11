<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProviderPayoutAccount extends Model
{
    protected $fillable = ['user_id', 'stripe_mode', 'stripe_account_id', 'country', 'details_submitted', 'charges_enabled', 'payouts_enabled', 'status'];

    protected function casts(): array
    {
        return ['details_submitted' => 'boolean', 'charges_enabled' => 'boolean', 'payouts_enabled' => 'boolean'];
    }
}
