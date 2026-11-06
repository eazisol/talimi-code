<?php

namespace App\Http\Requests;

use App\Services\LectureIntake;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLectureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Kilobytes, matching the app-wide lecture cap (150MB by default).
        $maxKilobytes = (int) floor(((int) config('services.lectures.max_upload_size', 150 * 1024 * 1024)) / 1024);

        return [
            'audio' => "required|file|mimes:mp3,mp4,mpeg,mpga,m4a,wav,webm,aac,ogg|max:{$maxKilobytes}",
            // Only the uploader's own courses and books may be attached. Foreign and
            // non-existent ids fail identically (no existence leak).
            'course_id' => [
                'nullable',
                'integer',
                Rule::exists('courses', 'id')->where('user_id', $this->user()?->id),
            ],
            'course_name' => 'nullable|string|max:255',
            'lecture_no' => 'required|integer|min:1',
            'title' => 'nullable|string|max:255',
            'language' => LectureIntake::LANGUAGE_RULE,
            'duration_seconds' => 'nullable|integer|min:0',
            'use_course_context' => 'nullable|boolean',
            'book_id' => [
                'nullable',
                'integer',
                Rule::exists('books', 'id')->where('user_id', $this->user()?->id),
            ],
        ];
    }
}
