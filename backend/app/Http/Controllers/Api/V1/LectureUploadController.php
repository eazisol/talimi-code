<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\FileService;
use App\Services\LectureIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Chunked lecture uploads.
 *
 * Large lectures cannot go through a single POST: PHP's post_max_size and most
 * proxies cut off well below 150MB, and a dropped connection would lose the whole
 * file. Students instead open an upload, push fixed-size parts (each part is
 * independently retryable), then ask us to assemble and queue the lecture.
 */
class LectureUploadController extends Controller
{
    private const MANIFEST = 'manifest.json';

    /** Below this, a large lecture would need an unreasonable number of requests. */
    private const MIN_CHUNK_SIZE = 1024;

    public function __construct(private readonly FileService $fileService)
    {
    }

    /** Opens an upload and tells the client how to slice the file. */
    public function store(Request $request, LectureIntake $intake): JsonResponse
    {
        $maxSize = $this->fileService->maxAudioFileSize();

        $data = $request->validate([
            'file_name' => 'required|string|max:255',
            'size' => "required|integer|min:1|max:{$maxSize}",
            'mime' => 'nullable|string|max:255',
        ]);

        // Fail before the student spends minutes uploading, not after.
        $intake->assertHasQuota($request->user());
        $intake->assertSizeIsTranscribable((int) $data['size']);

        $chunkSize = $this->chunkSize();
        $uploadId = (string) Str::uuid();

        $manifest = [
            'upload_id' => $uploadId,
            'user_id' => $request->user()->id,
            'file_name' => $this->safeFileName($data['file_name']),
            'size' => (int) $data['size'],
            'mime' => $data['mime'] ?? null,
            'chunk_size' => $chunkSize,
            'total_chunks' => (int) ceil($data['size'] / $chunkSize),
            'created_at' => now()->toIso8601String(),
        ];

        Storage::disk('private')->put(
            $this->directory($request->user()->id, $uploadId) . '/' . self::MANIFEST,
            json_encode($manifest, JSON_THROW_ON_ERROR)
        );

        return response()->json([
            'upload_id' => $uploadId,
            'chunk_size' => $chunkSize,
            'total_chunks' => $manifest['total_chunks'],
            'received_chunks' => [],
        ], 201);
    }

    /** Accepts one part. Re-sending a part that already landed is a no-op, so retries are safe. */
    public function storeChunk(Request $request, string $uploadId): JsonResponse
    {
        $manifest = $this->manifest($request, $uploadId);

        $request->validate([
            'index' => 'required|integer|min:0',
            'chunk' => 'required|file',
        ]);

        $index = (int) $request->input('index');

        if ($index >= $manifest['total_chunks']) {
            return response()->json([
                'message' => 'Chunk index is outside this upload.',
                'code' => 'INVALID_CHUNK',
            ], 422);
        }

        // Every part but the last is exactly chunk_size; the last carries the remainder.
        // Anything else is a corrupted or tampered slice, and accepting it would let a
        // client exceed the size it declared (and was checked against) when opening.
        $expected = $index === $manifest['total_chunks'] - 1
            ? $manifest['size'] - ($manifest['chunk_size'] * $index)
            : $manifest['chunk_size'];

        if ((int) $request->file('chunk')->getSize() !== (int) $expected) {
            return response()->json([
                'message' => 'This part is not the expected size. Please re-send it.',
                'code' => 'INVALID_CHUNK',
                'expected_bytes' => (int) $expected,
            ], 422);
        }

        $directory = $this->directory($manifest['user_id'], $uploadId);
        $handle = fopen($request->file('chunk')->getRealPath(), 'rb');

        if ($handle === false) {
            return response()->json([
                'message' => 'Could not read the uploaded chunk.',
                'code' => 'INVALID_CHUNK',
            ], 422);
        }

        try {
            Storage::disk('private')->writeStream("{$directory}/{$index}.part", $handle);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        $received = $this->receivedChunks($directory);

        return response()->json([
            'upload_id' => $uploadId,
            'received' => count($received),
            'total_chunks' => $manifest['total_chunks'],
            'complete' => count($received) === $manifest['total_chunks'],
        ]);
    }

    /** Assembles the parts and hands the finished audio to the normal lecture intake. */
    public function complete(Request $request, string $uploadId, LectureIntake $intake): JsonResponse
    {
        $manifest = $this->manifest($request, $uploadId);
        $directory = $this->directory($manifest['user_id'], $uploadId);

        $request->validate([
            // Only the uploader's own courses and books; foreign and missing ids
            // fail identically.
            'course_id' => [
                'nullable',
                'integer',
                Rule::exists('courses', 'id')->where('user_id', $request->user()->id),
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
                Rule::exists('books', 'id')->where('user_id', $request->user()->id),
            ],
        ]);

        $received = $this->receivedChunks($directory);
        $missing = array_values(array_diff(range(0, $manifest['total_chunks'] - 1), $received));

        if ($missing !== []) {
            return response()->json([
                'message' => 'Some parts of this upload never arrived.',
                'code' => 'INCOMPLETE_UPLOAD',
                'missing_chunks' => $missing,
            ], 409);
        }

        // A double-click or a client retry must not assemble the same upload twice
        // (two lectures, one charged upload each). The loser is told to wait.
        $lock = Cache::lock("lecture-upload-complete:{$uploadId}", 600);

        if (! $lock->get()) {
            return response()->json([
                'message' => 'This upload is already being finalized.',
                'code' => 'UPLOAD_IN_PROGRESS',
            ], 409);
        }

        try {
            return $this->finalize($request, $manifest, $directory, $intake);
        } finally {
            $lock->release();
        }
    }

    private function finalize(Request $request, array $manifest, string $directory, LectureIntake $intake): JsonResponse
    {
        // The first request may have finished between our manifest read and the lock.
        abort_unless(Storage::disk('private')->exists($directory . '/' . self::MANIFEST), 404, 'Upload not found.');

        $assembled = $this->assemble($directory, $manifest);

        try {
            if ((int) filesize($assembled) !== (int) $manifest['size']) {
                return response()->json([
                    'message' => 'The assembled upload does not match the size it was opened with. Please upload it again.',
                    'code' => 'INCOMPLETE_UPLOAD',
                ], 422);
            }

            $file = new UploadedFile(
                $assembled,
                $manifest['file_name'],
                $manifest['mime'] ?: null,
                null,
                true, // already on disk; skip PHP's uploaded-file check
            );

            $lecture = $intake->create($request->user(), $file, [
                'course_id' => $request->input('course_id'),
                'course_name' => $request->input('course_name'),
                'book_id' => $request->input('book_id'),
                'title' => $request->input('title'),
                'lecture_no' => $request->input('lecture_no'),
                'language' => $request->input('language'),
                'use_course_context' => $request->boolean('use_course_context', true),
                'duration_seconds' => $request->input('duration_seconds'),
            ]);
        } finally {
            @unlink($assembled);
            Storage::disk('private')->deleteDirectory($directory);
        }

        return response()->json($intake->createdResponse($lecture), 201);
    }

    /** Lets a client resume: reports which parts we already hold. */
    public function show(Request $request, string $uploadId): JsonResponse
    {
        $manifest = $this->manifest($request, $uploadId);
        $received = $this->receivedChunks($this->directory($manifest['user_id'], $uploadId));

        return response()->json([
            'upload_id' => $uploadId,
            'chunk_size' => $manifest['chunk_size'],
            'total_chunks' => $manifest['total_chunks'],
            'received_chunks' => $received,
        ]);
    }

    public function destroy(Request $request, string $uploadId): JsonResponse
    {
        $manifest = $this->manifest($request, $uploadId);
        Storage::disk('private')->deleteDirectory($this->directory($manifest['user_id'], $uploadId));

        return response()->json(['message' => 'Upload discarded']);
    }

    /** Concatenates the parts into one temp file, streaming so memory stays flat. */
    private function assemble(string $directory, array $manifest): string
    {
        $target = tempnam(sys_get_temp_dir(), 'talimi-lecture-');
        $out = fopen($target, 'wb');

        if ($out === false) {
            @unlink($target);
            abort(500, 'Could not assemble the upload.');
        }

        try {
            for ($index = 0; $index < $manifest['total_chunks']; $index++) {
                $in = Storage::disk('private')->readStream("{$directory}/{$index}.part");

                if ($in === false || $in === null) {
                    abort(409, 'A part of this upload could not be read.');
                }

                stream_copy_to_stream($in, $out);
                fclose($in);
            }
        } catch (\Throwable $error) {
            fclose($out);
            @unlink($target);
            throw $error;
        }

        fclose($out);

        // Keep the extension so the audio validator and storage path stay correct.
        $extension = strtolower(pathinfo($manifest['file_name'], PATHINFO_EXTENSION));
        if ($extension !== '') {
            $renamed = $target . '.' . $extension;
            if (@rename($target, $renamed)) {
                return $renamed;
            }
        }

        return $target;
    }

    /** @return int[] indexes of the parts already stored, sorted */
    private function receivedChunks(string $directory): array
    {
        $indexes = [];

        foreach (Storage::disk('private')->files($directory) as $path) {
            $name = basename($path);
            if (str_ends_with($name, '.part')) {
                $indexes[] = (int) substr($name, 0, -5);
            }
        }

        sort($indexes);

        return $indexes;
    }

    /** Loads the manifest, 404-ing when it is missing or belongs to another student. */
    private function manifest(Request $request, string $uploadId): array
    {
        abort_unless(Str::isUuid($uploadId), 404, 'Upload not found.');

        $userId = $request->user()->id;
        $path = $this->directory($userId, $uploadId) . '/' . self::MANIFEST;

        abort_unless(Storage::disk('private')->exists($path), 404, 'Upload not found.');

        $manifest = json_decode((string) Storage::disk('private')->get($path), true);

        abort_unless(is_array($manifest) && (int) ($manifest['user_id'] ?? 0) === (int) $userId, 404, 'Upload not found.');

        return $manifest;
    }

    private function directory(int|string $userId, string $uploadId): string
    {
        return "chunked-uploads/{$userId}/{$uploadId}";
    }

    /**
     * Part size the client should slice to.
     *
     * The configured value is capped by what this PHP install will actually accept:
     * a stock php.ini allows only a 2M upload inside an 8M post, so a 5MB part would be
     * rejected outright. Deriving it here means no server tuning is required, while a
     * tuned server still gets the full configured size.
     */
    private function chunkSize(): int
    {
        $configured = (int) config('services.lectures.upload_chunk_size', 5 * 1024 * 1024);
        $limit = $this->postBodyLimit();

        if ($limit > 0) {
            // Leave room for the multipart envelope, the index field and the boundary.
            $configured = min($configured, (int) ($limit * 0.8));
        }

        return max(self::MIN_CHUNK_SIZE, $configured);
    }

    /** Smallest body limit PHP enforces on an upload, or 0 when both are unlimited. */
    private function postBodyLimit(): int
    {
        $limits = array_filter([
            $this->iniBytes('upload_max_filesize'),
            $this->iniBytes('post_max_size'),
        ], fn (int $bytes) => $bytes > 0);

        return $limits === [] ? 0 : min($limits);
    }

    /** Parses a php.ini shorthand size ("2M", "8192K", "1G"). 0 means unlimited. */
    private function iniBytes(string $directive): int
    {
        $value = trim((string) ini_get($directive));

        if ($value === '' || $value === '-1' || $value === '0') {
            return 0;
        }

        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /** Strips any path from the client-supplied name; only the extension really matters to us. */
    private function safeFileName(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));

        return $base === '' ? 'lecture.webm' : Str::limit($base, 200, '');
    }
}
