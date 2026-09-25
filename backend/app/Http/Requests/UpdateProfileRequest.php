<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'sometimes|string|max:255',
            'phone' => 'nullable|string|max:50',
            'country' => 'sometimes|string|max:255',
            'college_id' => 'nullable|exists:colleges,id',
            'major_id' => 'nullable|exists:majors,id',
            'study_year' => 'nullable|integer|min:1|max:10',
            'locale' => 'sometimes|in:en,he,ar',
            'avatar' => 'nullable|image|max:2048',
            'notification_preferences' => 'sometimes|array',
            'notification_preferences.*' => 'boolean',
        ];
    }
}
