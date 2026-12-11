<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProviderLedgerEntry extends Model
{
    protected $fillable = ['provider_id', 'order_id', 'type', 'amount_minor', 'currency', 'status', 'available_at', 'entry_key', 'stripe_transfer_id'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'available_at' => 'datetime'];
    }
}
