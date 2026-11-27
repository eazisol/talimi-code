<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessLectureJob;
use App\Enums\LectureStatus;
use App\Http\Resources\LectureResource;
use App\Models\Course;
use App\Models\Lecture;
use App\Services\LectureIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * CM-B5: Upload a PDF book, PDF lecture doc, or written notes and generate
 * an AI summary from it without requiring an audio recording.
 *
 * The controller creates a Lecture row with source_type ≠ 'audio' and
 * dispatches ProcessLectureJob, which then skips transcription and reads the
 * document text directly (or via Gemini's native PDF understanding).
 *
 * Supported source types:
 *   pdf    — application/pdf up to 50 MB
 *   text   — plain text / markdown file (.txt, .md) up to 2 MB
 *   manual — raw text body submitted in the request (no file upload)
 */
class DocumentUploadController extends Controller
{
    /** Maximum PDF size in bytes (50 MB). */
    private const MAX_PDF_BYTES = 50 * 1024 * 1024;

    /** Maximum plain-text file size in bytes (2 MB). */
    private const MAX_TEXT_BYTES = 2 * 1024 * 1024;

    /** Maximum raw manual-text body length in characters. */
    private const MAX_MANUAL_CHARS = 150_000;

    public function store(Request $request, LectureIntake $intake): JsonResponse
    {
        $data = $request->validate([
            'source_type' => ['required', Rule::in(['pdf', 'text', 'manual'])],
            // PDF / text file (required when source_type is pdf or text)
            'file' => [
                Rule::requiredIf(fn () => in_array($request->input('source_type'), ['pdf', 'text'])),
                'file',
            ],
            // Raw text body (required when source_type is manual)
            'body' => [
                Rule::requiredIf(fn () => $request->input('source_type') === 'manual'),
                'string',
                'max:'.self::MAX_MANUAL_CHARS,
            ],
            // Metadata shared with the audio upload path
            'title'    => 'nullable|string|max:255',
            'language' => LectureIntake::LANGUAGE_RULE,
            'course_id' => [
                'nullable',
                'integer',
                Rule::exists('courses', 'id')->where('user_id', $request->user()->id),
            ],
            'course_name' => 'nullable|string|max:255',
            'book_id' => [
                'nullable',
                'integer',
                Rule::exists('books', 'id')->where('user_id', $request->user()->id),
            ],
            'use_course_context' => 'nullable|boolean',
        ]);

        $sourceType = $data['source_type'];
        $user = $request->user();

        // Quota: use the same lecture limit as the audio pipeline.
        $intake->assertHasQuota($user);

        // Idempotency lock: prevent double-submit for the same title+user.
        $lockKey = 'doc-upload:'.$user->id.':'.md5($data['title'] ?? '');
        $lock = Cache::lock($lockKey, 60);
        if (! $lock->get()) {
            return response()->json([
                'message' => 'A document with this title is already being submitted. Please wait.',
                'code' => 'UPLOAD_IN_PROGRESS',
            ], 409);
        }

        try {
            $documentPath = $this->storeDocument($request, $sourceType, $user->id);
            $lecture = $this->createLecture($request, $data, $documentPath, $sourceType, $intake);
        } finally {
            $lock->release();
        }

        Log::info('Document lecture created', [
            'lecture_id' => $lecture->id,
            'source_type' => $sourceType,
            'user_id' => $user->id,
        ]);

        return response()->json($intake->createdResponse($lecture), 201);
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $lecture = Lecture::where('user_id', $request->user()->id)
            ->whereIn('source_type', ['pdf', 'text', 'manual'])
            ->findOrFail($id);

        return response()->json(['lecture' => new LectureResource($lecture)]);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Store the uploaded file (or manual body as a text file) and return the
     * private-disk path.
     */
    private function storeDocument(Request $request, string $sourceType, int $userId): string
    {
        $dir = "documents/{$userId}/".date('Y/m');

        if ($sourceType === 'manual') {
            // Store the pasted text as a UTF-8 file so the job can read it uniformly.
            $filename = Str::uuid().'.txt';
            $path = "{$dir}/{$filename}";
            Storage::disk('private')->put($path, (string) $request->input('body', ''));

            return $path;
        }

        $file = $request->file('file');

        if ($sourceType === 'pdf') {
            if ($file->getMimeType() !== 'application/pdf') {
                abort(422, 'The file must be a PDF.');
            }
            if ($file->getSize() > self::MAX_PDF_BYTES) {
                abort(422, 'PDF files may not exceed 50 MB.');
            }
        } elseif ($sourceType === 'text') {
            if ($file->getSize() > self::MAX_TEXT_BYTES) {
                abort(422, 'Text files may not exceed 2 MB.');
            }
            // The type is read from the bytes, not the name: plain text or markdown only.
            $mime = (string) $file->getMimeType();
            $clientExt = strtolower((string) $file->getClientOriginalExtension());
            if (! str_starts_with($mime, 'text/') || ! in_array($clientExt, ['txt', 'md', 'markdown'], true)) {
                abort(422, 'The file must be a plain text (.txt) or Markdown (.md) file.');
            }
        }

        // A fixed extension, never the client's: the file is private and only ever read by the job.
        $extension = $sourceType === 'pdf' ? 'pdf' : 'txt';
        $filename  = Str::uuid().'.'.$extension;
        $handle    = fopen($file->getRealPath(), 'rb');

        if ($handle === false) {
            abort(500, 'Could not read the uploaded file.');
        }

        try {
            Storage::disk('private')->writeStream("{$dir}/{$filename}", $handle);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        return "{$dir}/{$filename}";
    }

    /**
     * Create the Lecture row and dispatch the processing job.
     */
    private function createLecture(Request $request, array $data, string $documentPath, string $sourceType, LectureIntake $intake): Lecture
    {
        return app(\App\Services\DocumentLectureFactory::class)->create($request->user(), $data, $documentPath, $sourceType);
    }
}
