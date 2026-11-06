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
        if ($this->isMethod('post')) {
            return [
                'front' => ['required', 'string', 'max:2000'],
                'back' => ['required', 'string', 'max:2000'],
            ];
        }

        // Updates may send only one side of the card, but must send at least
        // one, and a side that is sent may not be blank.
        return [
            'front' => ['required_without:back', 'string', 'max:2000'],
            'back' => ['required_without:front', 'string', 'max:2000'],
        ];
    }
}
