<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreBookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => 'required|string|max:255',
            'author' => 'nullable|string|max:255',
            'pages' => 'nullable|integer|min:1',
            'course_id' => 'nullable|exists:courses,id',
            'file' => 'required|file|mimes:pdf,epub|max:102400',
        ];
    }
}
