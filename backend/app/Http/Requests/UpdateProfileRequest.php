<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Empty strings from multipart profile forms must not fail exists/integer rules.
     * ConvertEmptyStringsToNull covers most cases; this also drops blank optional ids
     * when the field is present but unused (e.g. first-time edit with no college).
     */
    protected function prepareForValidation(): void
    {
        $optionalIds = ['college_id', 'major_id', 'study_year'];
        $merge = [];
        foreach ($optionalIds as $key) {
            if (! $this->exists($key)) {
                continue;
            }
            $value = $this->input($key);
            if ($value === '' || $value === null) {
                $merge[$key] = null;
            }
        }
        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    public function rules(): array
    {
        return [
            'name' => 'sometimes|string|max:255',
            'phone' => 'nullable|string|max:50',
            'country' => 'sometimes|nullable|string|max:255',
            'college_id' => 'nullable|exists:colleges,id',
            'major_id' => 'nullable|exists:majors,id',
            'study_year' => 'nullable|integer|min:1|max:10',
            'locale' => 'sometimes|in:en,he,ar',
            'avatar' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:2048',
            'bio' => 'nullable|string|max:1000',
            'show_email' => 'sometimes|boolean',
            'accept_message_requests' => 'sometimes|boolean',
            'notification_preferences' => 'sometimes|array',
            'notification_preferences.*' => 'boolean',
        ];
    }
}
