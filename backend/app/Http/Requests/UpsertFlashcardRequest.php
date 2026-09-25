<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpsertFlashcardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Updates may send only one side of the card.
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'front' => [$required, 'string', 'max:2000'],
            'back' => [$required, 'string', 'max:2000'],
        ];
    }
}
