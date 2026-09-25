<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreGlossaryTermRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'term' => [$required, 'string', 'max:180'],
            'definition' => [$required, 'string', 'max:2000'],
            'summary_id' => ['nullable', 'integer'],
        ];
    }
}
