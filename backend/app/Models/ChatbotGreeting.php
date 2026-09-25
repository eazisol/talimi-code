<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The greeting header the assistant shows for a given role. */
class ChatbotGreeting extends Model
{
    protected $fillable = ['role', 'title', 'body'];

    protected function casts(): array
    {
        return [
            'title' => 'array',
            'body' => 'array',
        ];
    }
}
