<?php

namespace App\Support;

/** The language an AI-generated study item must be written in (L-9): the summary's language by default, or the one the student picked. */
class AiLanguage
{
    public const NAMES = ['en' => 'English', 'he' => 'Hebrew', 'ar' => 'Arabic', 'fr' => 'French', 'es' => 'Spanish'];

    /** @return string rule text, or '' when the code is unknown (the model then follows the material's language) */
    public static function rule(?string $code): string
    {
        $name = self::NAMES[strtolower((string) $code)] ?? null;

        return $name === null ? '' : "Write every question, every answer option and every explanation in {$name}, whatever the language of the material.";
    }
}
