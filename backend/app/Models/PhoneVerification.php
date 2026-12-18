<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One one-time code sent to a student's phone on WhatsApp to prove they control that number. Only a hash of the code is stored. */
class PhoneVerification extends Model
{
    protected $fillable = ['user_id', 'phone_normalized', 'code_hash', 'attempts', 'expires_at', 'verified_at'];

    protected $hidden = ['code_hash'];

    protected $casts = ['expires_at' => 'datetime', 'verified_at' => 'datetime', 'attempts' => 'integer'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
