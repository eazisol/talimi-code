<?php

namespace App\Http\Requests;

use App\Models\Book;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('language')) {
            $this->merge(['language' => Book::cleanLanguageInput($this->input('language'))]);
        }
    }

    public function rules(): array
    {
        return [
            'title' => 'required|string|max:255',
            'author' => 'nullable|string|max:255',
            'language' => Book::languageRules(),
            'pages' => 'nullable|integer|min:1',
            // Only courses owned by the authenticated user may be attached.
            // Non-existent and foreign courses fail identically (no existence leak).
            'course_id' => [
                'nullable',
                'integer',
                Rule::exists('courses', 'id')->where('user_id', $this->user()?->id),
            ],
            'file' => 'required|file|mimes:pdf,epub|max:102400',
        ];
    }
}
