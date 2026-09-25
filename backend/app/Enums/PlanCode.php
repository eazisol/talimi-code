<?php

namespace App\Enums;

enum PlanCode: string
{
    case Free = 'free';
    case Student = 'student';
    case Provider = 'provider';
}
