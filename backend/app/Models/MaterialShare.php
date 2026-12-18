<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MaterialShare extends Model
{
    protected $fillable = ['owner_id', 'recipient_id', 'item_type', 'item_id', 'status'];
}
