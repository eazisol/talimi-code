<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InfrastructureExpense extends Model
{
    protected $fillable = ['label', 'category', 'amount_minor', 'currency', 'incurred_on', 'source', 'note', 'created_by'];

    protected function casts(): array
    {
        return ['incurred_on' => 'date', 'amount_minor' => 'integer'];
    }
}
