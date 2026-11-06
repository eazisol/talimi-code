<?php

namespace App\Http\Requests;

use App\Models\Book;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Edit a book's details. Only metadata is editable: the file cannot be
 * replaced here, and fields left out of the request are kept as they are.
 */
class UpdateBookRequest extends FormRequest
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
            'title' => 'sometimes|required|string|max:255',
            'author' => 'sometimes|nullable|string|max:255',
            'language' => ['sometimes', ...Book::languageRules()],
            // Same owner-scoped rule as StoreBookRequest (AUD-P1-004): foreign and
            // non-existent courses fail identically.
            'course_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('courses', 'id')->where('user_id', $this->user()?->id),
            ],
        ];
    }
}
