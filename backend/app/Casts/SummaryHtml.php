<?php

namespace App\Casts;

use App\Support\SummaryHtmlGuard;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Stevebauman\Purify\Facades\Purify;

/**
 * Summary rich text: HTMLPurifier's `summary` profile on every write, then SummaryHtmlGuard so an
 * image or link can only point somewhere Talimi allows. Reads return the stored value unchanged.
 */
class SummaryHtml implements CastsAttributes
{
    public function get($model, string $key, $value, array $attributes)
    {
        return $value;
    }

    public function set($model, string $key, $value, array $attributes)
    {
        if (is_null($value)) {
            return null;
        }

        return SummaryHtmlGuard::restrict(Purify::config('summary')->clean($value));
    }
}
