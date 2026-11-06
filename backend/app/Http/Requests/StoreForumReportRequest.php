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
            // thread|reply are forum content (numeric id). post|group are community
            // group pages, which have no backend model yet: they are reported by a
            // stable string reference in `target_ref` ("<group-id>[:<post-id>]").
            'target_type' => ['required', 'in:thread,reply,post,group'],
            'target_id' => ['required_if:target_type,thread,reply', 'nullable', 'integer', 'min:1'],
            'target_ref' => ['required_if:target_type,post,group', 'nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9_-]+(:[A-Za-z0-9_-]+)?$/'],
            'target_title' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'in:spam,harassment,hate,misinformation,inappropriate,other'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
