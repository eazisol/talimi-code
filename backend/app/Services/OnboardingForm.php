<?php

namespace App\Services;

use App\Models\OnboardingField;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Server-side rules of the administrator-managed onboarding forms. Core fields map to real account columns (and keep their existing
 * validation); custom fields are validated here by type, option list and the required flag, and stored as answers. Changing the form
 * never deletes an existing user's data: answers of a disabled or deleted field stay stored but are no longer shown or required.
 */
class OnboardingForm
{
    public static function ready(): bool
    {
        try {
            return Schema::hasTable('onboarding_fields');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Core field settings keyed by field key (required / enabled), defaults when the table is missing. */
    public static function core(string $audience = 'student'): array
    {
        $defaults = ['country' => ['required' => true, 'enabled' => true], 'institution' => ['required' => true, 'enabled' => true], 'major' => ['required' => true, 'enabled' => true], 'year' => ['required' => true, 'enabled' => true]];
        if (! self::ready()) {
            return $defaults;
        }
        $out = $defaults;
        foreach (OnboardingField::where('audience', $audience)->where('core', true)->get() as $f) {
            $out[$f->key] = ['required' => $f->locked ? true : $f->required, 'enabled' => $f->locked ? true : $f->enabled];
        }

        return $out;
    }

    /** @return array<string, mixed> validation rules for the core columns of the student onboarding request */
    public static function coreRules(string $role = 'student'): array
    {
        if ($role !== 'student') {
            // Providers answer their own profile form (Settings); here only the country is needed.
            return ['country' => ['required', 'string', 'max:255'], 'college_id' => ['nullable', \Illuminate\Validation\Rule::exists('colleges', 'id')->where('is_active', true)], 'major_id' => ['nullable', 'exists:majors,id'], 'study_year' => ['nullable', 'integer', 'min:1', 'max:10']];
        }
        $c = self::core('student');
        return [
            'country' => array_merge($c['country']['required'] ? ['required'] : ['nullable'], ['string', 'max:255']),
            'college_id' => array_merge($c['institution']['enabled'] && $c['institution']['required'] ? ['required'] : ['nullable'], [\Illuminate\Validation\Rule::exists('colleges', 'id')->where('is_active', true)]),
            'major_id' => array_merge($c['major']['enabled'] && $c['major']['required'] ? ['required'] : ['nullable'], ['exists:majors,id']),
            'study_year' => array_merge($c['year']['enabled'] && $c['year']['required'] ? ['required'] : ['nullable'], ['integer', 'min:1', 'max:10']),
        ];
    }

    /** Enabled custom fields of an audience. */
    public function customFields(string $audience)
    {
        return self::ready() ? OnboardingField::for($audience)->where('core', false)->where('enabled', true)->get() : collect();
    }

    /**
     * Validates and stores answers for the enabled custom fields. $requireAll makes required fields mandatory (final submit).
     *
     * @param  array<string, mixed>  $answers  key => value
     */
    public function saveAnswers(User $user, string $audience, array $answers, bool $requireAll = true): void
    {
        $errors = [];
        $clean = [];
        foreach ($this->customFields($audience) as $f) {
            $present = array_key_exists($f->key, $answers) && $answers[$f->key] !== null && $answers[$f->key] !== '' && $answers[$f->key] !== [];
            if (! $present) {
                if ($requireAll && $f->required && $f->type !== 'checkbox') {
                    $errors["custom.{$f->key}"] = 'This field is required.';
                }

                continue;
            }
            $v = $answers[$f->key];
            $values = array_column((array) $f->options, 'value');
            $ok = match ($f->type) {
                'text' => is_string($v) && mb_strlen($v) <= 255,
                'textarea' => is_string($v) && mb_strlen($v) <= 2000,
                'number' => is_numeric($v),
                'date' => is_string($v) && (bool) strtotime($v) && preg_match('/^\d{4}-\d{2}-\d{2}/', $v) === 1,
                'select', 'radio' => is_string($v) && in_array($v, $values, true),
                'multiselect' => is_array($v) && array_diff($v, $values) === [],
                'checkbox' => is_bool($v),
                default => false,
            };
            if (! $ok) {
                $errors["custom.{$f->key}"] = 'This answer is not valid.';

                continue;
            }
            if ($f->type === 'checkbox' && $f->required && $v !== true && $requireAll) {
                $errors["custom.{$f->key}"] = 'This must be accepted.';

                continue;
            }
            $clean[$f->id] = $v;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        DB::transaction(function () use ($user, $clean) {
            foreach ($clean as $fieldId => $value) {
                DB::table('onboarding_answers')->updateOrInsert(['user_id' => $user->id, 'field_id' => $fieldId], ['value' => json_encode($value, JSON_UNESCAPED_UNICODE), 'updated_at' => now(), 'created_at' => now()]);
            }
        });
    }

    /** @return array<string, mixed> key => stored answer for the user (enabled custom fields only) */
    public function answers(User $user, string $audience): array
    {
        $out = [];
        foreach ($this->customFields($audience) as $f) {
            $row = DB::table('onboarding_answers')->where('user_id', $user->id)->where('field_id', $f->id)->first();
            $out[$f->key] = $row ? json_decode((string) $row->value, true) : null;
        }

        return $out;
    }

    /** Required enabled custom fields the user has not answered yet. */
    public function missing(User $user, string $audience): array
    {
        $answers = $this->answers($user, $audience);

        return $this->customFields($audience)->filter(fn ($f) => $f->required && $f->type !== 'checkbox' && ($answers[$f->key] === null || $answers[$f->key] === [] || $answers[$f->key] === ''))->pluck('key')->values()->all();
    }
}
