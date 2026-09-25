<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MoveSummaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'course_id' => 'nullable|exists:courses,id',
            'folder_id' => 'nullable|exists:folders,id',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if (!$this->course_id && !$this->folder_id) {
                $validator->errors()->add('course_id or folder_id', 'Either course_id or folder_id must be provided');
            }
        });
    }
}
