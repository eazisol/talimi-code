<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StoreQuizRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => 'nullable|string|max:255',
            'language' => 'nullable|string|in:en,he,ar,fr,es',

            // A summary is owned through its lecture, so scope the existence
            // check to lectures belonging to the authenticated user.
            'summary_id' => [
                'nullable',
                'integer',
                Rule::exists('summaries', 'id')->where(function ($query) {
                    $query->whereIn('lecture_id', DB::table('lectures')
                        ->select('id')
                        ->where('user_id', $this->user()->id)
                        // Archived (soft-deleted) recordings no longer count as the user's content.
                        ->whereNull('archived_at'));
                }),
            ],

            'folder_id' => [
                'nullable',
                'integer',
                Rule::exists('folders', 'id')->where(fn ($query) => $query->where('user_id', $this->user()->id)),
            ],

            'question_count' => 'nullable|integer|min:3|max:20',

            // Optional escape hatch for importing a quiz verbatim instead of
            // generating one.
            'questions' => 'nullable|array|min:1',
            'questions.*.question' => 'required_with:questions|string',
            'questions.*.options' => 'required_with:questions|array|min:2|max:6',
            'questions.*.options.*' => 'required|string',
            'questions.*.correct_index' => 'required_with:questions|integer|min:0',
            'questions.*.explanation' => 'nullable|string',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if (blank($this->input('summary_id')) && blank($this->input('folder_id'))) {
                $validator->errors()->add('summary_id', 'A summary_id or folder_id is required.');
            }

            foreach ($this->input('questions', []) as $index => $question) {
                $options = $question['options'] ?? null;
                $correctIndex = $question['correct_index'] ?? null;

                // Form-encoded imports send "5" rather than 5, which the integer rule accepts.
                $isWholeNumber = is_int($correctIndex)
                    || (is_string($correctIndex) && preg_match('/^\d+$/', $correctIndex) === 1);

                if (is_array($options) && $isWholeNumber && (int) $correctIndex >= count($options)) {
                    $validator->errors()->add(
                        "questions.{$index}.correct_index",
                        'The correct_index must point at one of the supplied options.'
                    );
                }
            }
        });
    }
}
