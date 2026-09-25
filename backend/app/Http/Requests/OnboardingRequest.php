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
        return [
            'country' => 'required|string|max:255',
            'college_id' => 'nullable|exists:colleges,id',
            'major_id' => 'nullable|exists:majors,id',
            'study_year' => 'nullable|integer|min:1|max:10',
            'locale' => 'required|in:en,he,ar',
        ];
    }
}
