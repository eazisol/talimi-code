<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreFlashcardDeckRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:255'],
            // Only the user's own course / (non-archived) lecture may be linked.
            // Foreign and non-existent ids fail identically.
            'course_id' => [
                'nullable',
                'integer',
                Rule::exists('courses', 'id')->where('user_id', $this->user()?->id),
            ],
            'lecture_id' => [
                'nullable',
                'integer',
                Rule::exists('lectures', 'id')
                    ->where('user_id', $this->user()?->id)
                    ->whereNull('archived_at'),
            ],
        ];
    }
}
