<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreForumReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'target_type' => ['required', 'in:thread,reply'],
            'target_id' => ['required', 'integer'],
            'target_title' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'in:spam,harassment,hate,misinformation,inappropriate,other'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
