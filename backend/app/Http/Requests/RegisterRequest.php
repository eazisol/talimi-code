<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function messages(): array
    {
        return ['age_confirmed.accepted' => 'You must confirm that you are at least '.(int) config('platform.minimum_age', 18).' years old.'];
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8|confirmed',
            'phone' => 'nullable|string|max:50',
            'role' => 'nullable|in:student,mentor',
            'locale' => 'nullable|in:en,he,ar',
            // D-3: the minimum age is an administrator setting; the person confirms it explicitly (we do not store a date of birth).
            'age_confirmed' => 'accepted',
        ];
    }
}
