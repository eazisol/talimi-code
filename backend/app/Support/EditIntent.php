<?php

namespace App\Support;

/**
 * Decides whether a chat message is a REQUEST TO CHANGE the study material (so it must go through a real, saved edit action or an honest refusal)
 * rather than a question about it. A heuristic on purpose: the verb must open the message (after a polite lead-in), so a question that merely
 * contains the word "change" is still a question. English, Arabic and Hebrew.
 */
class EditIntent
{
    private const LEAD = '(?:please|pls|can you|could you|would you|will you|i want you to|i want to|i would like you to|من فضلك|لو سمحت|هل يمكنك|يمكنك|ممكن|אפשר|בבקשה|תוכל|תוכלי|אתה יכול|את יכולה)\s+';

    private const VERBS = 'make|change|rename|shorten|lengthen|edit|rewrite|rephrase|replace|delete|remove|add|insert|simplify|translate|fix|correct|update|set|'
        .'اجعل|غير|غيّر|عدل|عدّل|اختصر|احذف|أضف|اضف|ترجم|صحح|صحّح|بسط|بسّط|أعد|استبدل|'
        .'שנה|ערוך|קצר|מחק|הוסף|תרגם|תקן|פשט|שכתב|החלף|עדכן';

    private const TITLE = 'title|heading|name|عنوان|العنوان|اسم|כותרת|שם';

    /** @return 'title'|'body'|null */
    public static function detect(string $message): ?string
    {
        $m = mb_strtolower(trim($message));
        $m = preg_replace('/^[\s"\'«»“”]+/u', '', $m) ?? $m;
        for ($i = 0; $i < 2; $i++) {
            $m = preg_replace('/^'.self::LEAD.'/u', '', $m) ?? $m;
        }
        if (! preg_match('/^(?:'.self::VERBS.')(?=[\s\p{P}]|$)/u', $m)) {
            return null;
        }

        return preg_match('/(?<![\p{L}])[הולבמש]?(?:'.self::TITLE.')(?![\p{L}])/u', $m) ? 'title' : 'body';
    }

    /** A title the model proposed must be one short plain line. */
    public static function cleanTitle(string $proposed): ?string
    {
        $t = trim(preg_replace('/\s+/u', ' ', strip_tags($proposed)) ?? '');
        $t = trim($t, " \t\"'“”«»*#");
        if ($t === '' || mb_strlen($t) > 255) {
            return null;
        }

        return $t;
    }
}
