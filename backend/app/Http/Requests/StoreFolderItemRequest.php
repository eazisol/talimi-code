<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StoreFolderItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // A summary is owned through its lecture, so scope the existence
            // check to lectures belonging to the authenticated user.
            'summary_id' => [
                'nullable',
                Rule::exists('summaries', 'id')->where(function ($query) {
                    $query->whereIn('lecture_id', DB::table('lectures')
                        ->select('id')
                        ->where('user_id', $this->user()->id)
                        // Archived (soft-deleted) recordings no longer count as the user's content.
                        ->whereNull('archived_at'));
                }),
            ],
            'text' => 'required|string',
            'source' => 'nullable|string|max:255',
        ];
    }
}
