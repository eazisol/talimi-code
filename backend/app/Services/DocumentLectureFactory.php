<?php

namespace App\Services;

use App\Enums\LectureStatus;
use App\Jobs\ProcessLectureJob;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Creates the Lecture row for a document source (PDF, text file or pasted notes) and queues its processing. Shared by the
 * document upload screen and the Google Drive import so both go through exactly the same pipeline.
 */
class DocumentLectureFactory
{
    /**
     * @param  array{course_id?:mixed,course_name?:?string,book_id?:mixed,title?:?string,language?:?string,use_course_context?:mixed,drive_file_id?:?string}  $data
     */
    public function create(User $user, array $data, string $documentPath, string $sourceType): Lecture
    {
        // Resolve or create the course (mirrors the audio upload path).
        if (! empty($data['course_id'])) {
            $courseId = (int) $data['course_id'];
        } elseif (! empty($data['course_name'])) {
            $courseId = Course::firstOrCreate(
                ['user_id' => $user->id, 'name' => trim($data['course_name'])],
                ['color' => 'bg-primary'],
            )->id;
        } else {
            // All lectures require a course_id due to the DB foreign key: fall back to a catch-all "General" course.
            $courseId = Course::firstOrCreate(
                ['user_id' => $user->id, 'name' => 'General'],
                ['color' => 'bg-secondary'],
            )->id;
        }

        $lectureNo = Lecture::where('user_id', $user->id)->where('course_id', $courseId)->max('lecture_no') + 1;

        $title = filled($data['title'] ?? null)
            ? $data['title']
            : (basename($documentPath, '.'.pathinfo($documentPath, PATHINFO_EXTENSION)) ?: 'Document');

        /** @var Lecture $lecture */
        $lecture = Lecture::create([
            'user_id' => $user->id,
            'course_id' => $courseId,
            'book_id' => $data['book_id'] ?? null,
            'title' => Str::limit($title, 240),
            'lecture_no' => $lectureNo,
            'language' => $data['language'] ?? 'auto',
            'use_course_context' => $data['use_course_context'] ?? true,
            'source_type' => $sourceType,
            'document_path' => $documentPath,
            'drive_file_id' => $data['drive_file_id'] ?? null,
            // audio_* stay null for non-audio sources (nullable since CM-B5)
            'status' => LectureStatus::Queued,
            'progress' => Lecture::STAGE_PROGRESS['queued'],
            'progress_stage' => 'queued',
        ]);

        ProcessLectureJob::dispatch($lecture);

        return $lecture;
    }
}
