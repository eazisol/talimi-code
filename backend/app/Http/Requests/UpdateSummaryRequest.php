<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSummaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Hard safety cap (not a business rule). HTML carries markup overhead, so it gets 2x.
        $max = max(1000, (int) config('services.summary.max_content_chars', 200000));

        return [
            'title' => 'sometimes|string|max:255',
            'content_markdown' => ['sometimes', 'string', 'max:'.$max],
            'content_html' => ['sometimes', 'string', 'max:'.($max * 2)],
        ];
    }

    public function messages(): array
    {
        return [
            'content_markdown.max' => 'The summary is too long to save (maximum :max characters).',
            'content_html.max' => 'The summary is too long to save (maximum :max characters).',
        ];
    }
}
