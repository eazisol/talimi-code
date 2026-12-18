<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OnboardingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Core fields (country, institution, major, academic year) follow the administrator's form settings; essential ones stay required.
        return \App\Services\OnboardingForm::coreRules((string) $this->user()?->role) + [
            'locale' => 'required|in:en,he,ar',
            'custom' => 'sometimes|array',
        ];
    }

    /** Only the real account columns are written; custom answers are validated and stored separately. */
    public function validated($key = null, $default = null)
    {
        $data = parent::validated($key, $default);

        return $key === null ? \Illuminate\Support\Arr::except($data, ['custom']) : $data;
    }
}
