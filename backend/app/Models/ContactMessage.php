<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContactMessage extends Model
{
    public const STATUSES = ['new', 'handled'];

    protected $fillable = ['name', 'email', 'subject', 'message', 'locale', 'status', 'email_status'];
}
