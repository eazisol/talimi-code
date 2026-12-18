<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\GoogleApiException;
use App\Http\Controllers\Controller;
use App\Services\FileService;
use App\Services\GoogleService;
use App\Models\Lecture;
use App\Services\LectureIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class GoogleDriveController extends Controller
{
    public function __construct(private readonly GoogleService $google)
    {
    }

    public function status(Request $request): JsonResponse
    {
        $user = $request->user();

        $connected = $this->google->hasDriveAccess($user);

        return response()->json([
            'connected' => $connected,
            // The Google account that granted access, never the Talimi login email.
            'email' => $connected ? $user->google_email : null,
            'import_enabled' => (bool) config('services.google.drive.import_enabled', false),
        ]);
    }

    /**
     * Browse the signed-in user's own Drive. `paged=1` returns the files together
     * with the next page token as `{data: {files, next_page_token}}`; without it the
     * response stays the plain `{data: [...]}` list the first version served.
     */
    public function files(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $this->google->hasDriveAccess($user)) {
            return response()->json([
                'message' => 'Google Drive is not connected',
                'code' => 'GOOGLE_DRIVE_NOT_CONNECTED',
            ], 409);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'folder_id' => ['nullable', 'string', 'max:120'],
            'page_token' => ['nullable', 'string', 'max:2048'],
            'paged' => ['nullable', 'boolean'],
        ]);

        try {
            $page = $this->google->listFilesPage(
                $user,
                $validated['search'] ?? null,
                $validated['folder_id'] ?? null,
                50,
                $validated['page_token'] ?? null,
            );
        } catch (GoogleApiException $e) {
            if ($e->shouldReport()) {
                report($e);
            }

            // A rejected request (bad folder id or page token) is the caller's input,
            // not a server fault; the upstream body is never echoed back.
            $status = $e->reason === GoogleApiException::FAILED ? 422 : $e->status();

            $response = response()->json([
                'message' => $e->reason === GoogleApiException::FAILED
                    ? 'Google Drive could not list that folder.'
                    : str_replace('Google Calendar', 'Google Drive', $e->getMessage()),
                'code' => $e->code('GOOGLE_DRIVE'),
            ], $status);

            return $e->retryAfter ? $response->header('Retry-After', (string) $e->retryAfter) : $response;
        }

        return response()->json($request->boolean('paged')
            ? ['data' => ['files' => $page['files'], 'next_page_token' => $page['next_page_token']]]
            : ['data' => $page['files'], 'next_page_token' => $page['next_page_token']]);
    }

    /**
     * Download a Drive file the user owns/can read and create a lecture through
     * LectureIntake (same pipeline as a direct upload). Off until DRIVE_IMPORT_ENABLED.
     */
    public function import(Request $request, LectureIntake $intake): JsonResponse
    {
        if (! config('services.google.drive.import_enabled')) {
            return response()->json([
                'message' => 'Google Drive import is not enabled yet. An administrator can turn it on later.',
                'code' => 'DRIVE_IMPORT_DISABLED',
            ], 503);
        }

        $user = $request->user();

        if (! $this->google->hasDriveAccess($user)) {
            return response()->json([
                'message' => 'Google Drive is not connected',
                'code' => 'GOOGLE_DRIVE_NOT_CONNECTED',
            ], 409);
        }

        $validated = $request->validate([
            'file_id' => ['required', 'string', 'max:256'],
            'title' => ['nullable', 'string', 'max:255'],
            'course_id' => [
                'nullable',
                'integer',
                Rule::exists('courses', 'id')->where('user_id', $user->id),
            ],
            'course_name' => ['nullable', 'string', 'max:255'],
            'lecture_no' => ['nullable', 'integer', 'min:1'],
            'language' => LectureIntake::LANGUAGE_RULE,
            'duration_seconds' => ['nullable', 'integer', 'min:0'],
            'use_course_context' => ['nullable', 'boolean'],
            'book_id' => [
                'nullable',
                'integer',
                Rule::exists('books', 'id')->where('user_id', $user->id),
            ],
        ]);

        // Two simultaneous requests for the same file must not both import it: one lock per (student, file) covers the "already
        // imported?" check and the creation, so the second request waits, then sees the lecture the first one made.
        $lock = \Illuminate\Support\Facades\Cache::lock('drive-import:'.$user->id.':'.sha1($validated['file_id']), 300);
        try {
            $lock->block((int) config('services.google.drive.import_lock_wait', 20));
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return response()->json([
                'message' => 'This Drive file is already being imported. Please wait a moment.',
                'code' => 'DRIVE_IMPORT_IN_PROGRESS',
            ], 409);
        }

        try {
            return $this->importLocked($user, $validated, $intake);
        } finally {
            $lock->release();
        }
    }

    private function importLocked(\App\Models\User $user, array $validated, LectureIntake $intake): JsonResponse
    {
        // The same Drive file is imported once: asking again returns the lecture that already exists (no second download,
        // no second allowance, no second processing job).
        $already = Lecture::where('user_id', $user->id)->where('drive_file_id', $validated['file_id'])->latest('id')->first();
        if ($already) {
            $payload = $intake->createdResponse($already);
            $payload['message'] = 'This Drive file was already imported.';
            $payload['code'] = 'DRIVE_ALREADY_IMPORTED';

            return response()->json($payload, 200);
        }

        try {
            $meta = $this->google->getDriveFileMeta($user, $validated['file_id']);
        } catch (GoogleApiException $e) {
            return $this->driveExceptionResponse($e, 'import metadata');
        }

        $mime = (string) ($meta['mimeType'] ?? '');
        $allowlist = config('services.google.drive.import_mime_allowlist', FileService::lectureAudioMimes());
        if (! in_array($mime, $allowlist, true)) {
            return response()->json([
                'message' => 'That Drive file type cannot be imported. Only lecture audio/video files are allowed.',
                'code' => 'DRIVE_FILE_TYPE_NOT_ALLOWED',
                'mime' => $mime !== '' ? $mime : null,
            ], 422);
        }

        // PDF and plain text / Markdown become document lectures (same pipeline as the document upload screen).
        $documentKind = $mime === 'application/pdf' ? 'pdf' : (in_array($mime, ['text/plain', 'text/markdown'], true) ? 'text' : null);
        if ($documentKind !== null) {
            return $this->importDocument($user, $validated, $meta, $documentKind, $intake);
        }

        $extension = strtolower(pathinfo($meta['name'], PATHINFO_EXTENSION));
        if ($extension === '' || ! in_array($extension, FileService::lectureAudioExtensions(), true)) {
            return response()->json([
                'message' => 'That Drive file needs a lecture-compatible extension ('.implode(', ', FileService::lectureAudioExtensions()).').',
                'code' => 'DRIVE_FILE_TYPE_NOT_ALLOWED',
                'mime' => $mime,
            ], 422);
        }

        $maxBytes = (int) config('services.google.drive.import_max_bytes', config('services.lectures.max_upload_size'));
        if ($meta['size'] !== null && $meta['size'] > $maxBytes) {
            return response()->json([
                'message' => 'That Drive file is larger than the import size limit.',
                'code' => 'DRIVE_FILE_TOO_LARGE',
                'max_bytes' => $maxBytes,
                'size' => $meta['size'],
            ], 422);
        }

        if ($meta['size'] !== null) {
            $intake->assertSizeIsTranscribable($meta['size']);
        }

        $temp = tempnam(sys_get_temp_dir(), 'talimi-drive-');
        if ($temp === false) {
            return response()->json([
                'message' => 'Could not prepare a temporary file for Drive import.',
                'code' => 'DRIVE_IMPORT_FAILED',
            ], 500);
        }

        // tempnam creates an empty file; give it the real extension so UploadedFile / FileService agree.
        $destination = $temp.'.'.$extension;
        @unlink($temp);

        try {
            try {
                $bytes = $this->google->downloadDriveFile($user, $validated['file_id'], $destination);
            } catch (GoogleApiException $e) {
                return $this->driveExceptionResponse($e, 'import download');
            }

            if ($bytes > $maxBytes) {
                return response()->json([
                    'message' => 'That Drive file is larger than the import size limit.',
                    'code' => 'DRIVE_FILE_TOO_LARGE',
                    'max_bytes' => $maxBytes,
                    'size' => $bytes,
                ], 422);
            }

            $intake->assertSizeIsTranscribable($bytes);

            $file = new UploadedFile(
                $destination,
                $meta['name'],
                $mime,
                null,
                true, // already on disk; skip PHP's is_uploaded_file check
            );

            $lecture = $intake->create($user, $file, [
                'course_id' => $validated['course_id'] ?? null,
                'course_name' => $validated['course_name'] ?? null,
                'book_id' => $validated['book_id'] ?? null,
                'title' => $validated['title'] ?? pathinfo($meta['name'], PATHINFO_FILENAME),
                'lecture_no' => $validated['lecture_no'] ?? 1,
                'language' => $validated['language'] ?? null,
                'use_course_context' => array_key_exists('use_course_context', $validated)
                    ? (bool) $validated['use_course_context']
                    : true,
                'duration_seconds' => $validated['duration_seconds'] ?? null,
                'drive_file_id' => $validated['file_id'],
            ]);
        } finally {
            @unlink($destination);
        }

        $payload = $intake->createdResponse($lecture);
        $payload['message'] = 'Lecture imported from Google Drive and queued for processing. AI processing runs when the queue worker and provider are configured.';

        return response()->json($payload, 201);
    
    }

    public function disconnect(Request $request): JsonResponse
    {
        $this->google->revoke($request->user());

        return response()->json(['message' => 'Google Drive disconnected']);
    }

    /** Maximum Drive document sizes, the same as the document upload screen (PDF 50 MB, text 2 MB). */
    private const MAX_PDF_BYTES = 50 * 1024 * 1024;

    private const MAX_TEXT_BYTES = 2 * 1024 * 1024;

    /**
     * Imports a Drive PDF or text/Markdown file as a document lecture. The bytes are checked after the download (a Drive
     * mime type is only a claim), stored privately under a fixed extension and processed like any uploaded document.
     */
    private function importDocument(\App\Models\User $user, array $validated, array $meta, string $kind, LectureIntake $intake): JsonResponse
    {
        $max = $kind === 'pdf' ? self::MAX_PDF_BYTES : self::MAX_TEXT_BYTES;
        $extension = strtolower(pathinfo($meta['name'], PATHINFO_EXTENSION));
        $allowedExtensions = $kind === 'pdf' ? ['pdf'] : ['txt', 'md', 'markdown'];

        if (! in_array($extension, $allowedExtensions, true)) {
            return response()->json([
                'message' => 'That Drive file needs a '.implode(', ', $allowedExtensions).' extension.',
                'code' => 'DRIVE_FILE_TYPE_NOT_ALLOWED',
            ], 422);
        }
        if ($meta['size'] !== null && $meta['size'] > $max) {
            return response()->json([
                'message' => 'That Drive file is larger than the import size limit.',
                'code' => 'DRIVE_FILE_TOO_LARGE',
                'max_bytes' => $max,
                'size' => $meta['size'],
            ], 422);
        }

        $intake->assertHasQuota($user);

        $temp = tempnam(sys_get_temp_dir(), 'talimi-drive-');
        if ($temp === false) {
            return response()->json(['message' => 'Could not prepare a temporary file for Drive import.', 'code' => 'DRIVE_IMPORT_FAILED'], 500);
        }
        $destination = $temp.'.'.$extension;
        @unlink($temp);

        try {
            try {
                $bytes = $this->google->downloadDriveFile($user, $validated['file_id'], $destination);
            } catch (GoogleApiException $e) {
                return $this->driveExceptionResponse($e, 'import download');
            }

            $detected = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($destination);
            $okType = $kind === 'pdf' ? $detected === 'application/pdf' : str_starts_with($detected, 'text/');
            if ($bytes > $max || ! $okType) {
                return response()->json([
                    'message' => $bytes > $max ? 'That Drive file is larger than the import size limit.' : 'That Drive file is not a '.($kind === 'pdf' ? 'PDF' : 'plain text').' file.',
                    'code' => $bytes > $max ? 'DRIVE_FILE_TOO_LARGE' : 'DRIVE_FILE_TYPE_NOT_ALLOWED',
                ], 422);
            }

            $dir = 'documents/'.$user->id.'/'.date('Y/m');
            $path = $dir.'/'.\Illuminate\Support\Str::uuid().'.'.($kind === 'pdf' ? 'pdf' : 'txt');
            $handle = fopen($destination, 'rb');
            try {
                \Illuminate\Support\Facades\Storage::disk('private')->writeStream($path, $handle);
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }

            $lecture = app(\App\Services\DocumentLectureFactory::class)->create($user, [
                'course_id' => $validated['course_id'] ?? null,
                'course_name' => $validated['course_name'] ?? null,
                'book_id' => $validated['book_id'] ?? null,
                'title' => $validated['title'] ?? pathinfo($meta['name'], PATHINFO_FILENAME),
                'language' => $validated['language'] ?? 'auto',
                'use_course_context' => array_key_exists('use_course_context', $validated) ? (bool) $validated['use_course_context'] : true,
                'drive_file_id' => $validated['file_id'],
            ], $path, $kind);
        } finally {
            @unlink($destination);
        }

        $payload = $intake->createdResponse($lecture);
        $payload['message'] = 'Document imported from Google Drive and queued for summarising.';

        return response()->json($payload, 201);
    }

    private function driveExceptionResponse(GoogleApiException $e, string $context): JsonResponse
    {
        if ($e->shouldReport()) {
            report($e);
        }

        $status = $e->reason === GoogleApiException::FAILED ? 422 : $e->status();

        $message = match ($e->reason) {
            GoogleApiException::NOT_CONNECTED => 'Google Drive is not connected',
            GoogleApiException::REAUTH_REQUIRED => str_replace('Google Calendar', 'Google Drive', $e->getMessage()),
            GoogleApiException::FAILED => 'Google Drive could not complete that '.$context.'.',
            default => str_replace('Google Calendar', 'Google Drive', $e->getMessage()),
        };

        $response = response()->json([
            'message' => $message,
            'code' => $e->code('GOOGLE_DRIVE'),
        ], $status);

        return $e->retryAfter ? $response->header('Retry-After', (string) $e->retryAfter) : $response;
    }
}
