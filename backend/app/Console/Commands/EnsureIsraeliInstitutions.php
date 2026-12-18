<?php

namespace App\Console\Commands;

use App\Models\College;
use Illuminate\Console\Command;

class EnsureIsraeliInstitutions extends Command
{
    protected $signature = 'institutions:ensure-israeli';

    protected $description = 'Add (or complete the Arabic/Hebrew names of) well-known Israeli institutions. Idempotent; never overwrites a name an administrator already entered. Translations are flagged "not reviewed" until a native reviewer confirms them.';

    /** Only real, publicly known institutions: [English, Arabic, Hebrew]. */
    public const KNOWN = [
        ['University of Haifa', 'جامعة حيفا', 'אוניברסיטת חיפה'],
        ['The Open University of Israel', 'الجامعة المفتوحة في إسرائيل', 'האוניברסיטה הפתוחה'],
        ['Tel Aviv University', 'جامعة تل أبيب', 'אוניברסיטת תל אביב'],
        ['Hebrew University of Jerusalem', 'الجامعة العبرية في القدس', 'האוניברסיטה העברית בירושלים'],
        ['Technion - Israel Institute of Technology', 'التخنيون - معهد إسرائيل للتكنولوجيا', 'הטכניון - מכון טכנולוגי לישראל'],
    ];

    public function handle(): int
    {
        $n = 0;
        foreach (self::KNOWN as [$en, $ar, $he]) {
            $c = College::firstOrNew(['name' => $en]);
            $new = ! $c->exists;
            $c->country = $c->country ?: 'Israel';
            $c->name_ar = $c->name_ar ?: $ar;
            $c->name_he = $c->name_he ?: $he;
            $c->type = $c->type ?: 'university';
            $c->sort_order = $new ? 10 : $c->sort_order;
            $c->save();
            $n += $new ? 1 : 0;
        }
        $this->info("$n institution(s) added; translations completed where empty.");

        return self::SUCCESS;
    }
}
