<?php

namespace App\Enums;

enum UserStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    /** The person deactivated their own account (#5). Data is kept; only an administrator can reactivate it. */
    case Deactivated = 'deactivated';
}
