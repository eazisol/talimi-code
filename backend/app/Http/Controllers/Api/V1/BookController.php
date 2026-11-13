<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBookRequest;
use App\Http\Requests\UpdateBookRequest;
use App\Http\Resources\BookResource;
use App\Http\Resources\SummaryResource;
use App\Models\Book;
use App\Models\Summary;
use App\Services\FileService;
use Illuminate\Http\JsonResponse;
use App\Support\ListCap;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BookController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $books = $request->user()
            ->books()
            ->with('course')
            ->withCount(['lectures as summaries_count' => fn ($query) => $query->whereHas('summary')])
            ->orderBy('created_at', 'desc');
        $books = ListCap::apply($books, $request)->get();

        return response()->json([
            'data' => BookResource::collection($books),
        ]);
    }

    public function store(StoreBookRequest $request, FileService $fileService): JsonResponse
    {
        $fileData = $fileService->storeBookFile($request->file('file'));

        $book = $request->user()->books()->create([
            'title' => $request->title,
            'author' => $request->author,
            'language' => Book::normalizeLanguage($request->input('language')),
            'pages' => $request->pages,
            'course_id' => $request->course_id,
            'file_path' => $fileData['path'],
            'file_size' => $fileData['size'],
            'mime' => $fileData['mime'],
        ]);

        return response()->json([
            'message' => 'Book created',
            'book' => new BookResource(
                $book->load('course')->loadCount([
                    'lectures as summaries_count' => fn ($query) => $query->whereHas('summary'),
                ])
            ),
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $book = $request->user()
            ->books()
            ->with('course')
            ->withCount(['lectures as summaries_count' => fn ($query) => $query->whereHas('summary')])
            ->findOrFail($id);

        return response()->json([
            'book' => new BookResource($book),
        ]);
    }

    /**
     * Edit a book's title, author, language or course. The file is not replaceable.
     */
    public function update(UpdateBookRequest $request, int $id): JsonResponse
    {
        $book = $request->user()->books()->findOrFail($id);

        $data = $request->safe()->only(['title', 'author', 'language', 'course_id']);
        if (array_key_exists('language', $data)) {
            $data['language'] = Book::normalizeLanguage($data['language']);
        }

        $book->update($data);

        return response()->json([
            'message' => 'Book updated',
            'book' => new BookResource(
                $book->load('course')->loadCount([
                    'lectures as summaries_count' => fn ($query) => $query->whereHas('summary'),
                ])
            ),
        ]);
    }

    public function download(Request $request, int $id): JsonResponse
    {
        $book = $request->user()->books()->findOrFail($id);

        if (! $book->file_path || ! Storage::disk('private')->exists($book->file_path)) {
            return response()->json([
                'message' => 'File not found',
                'code' => 'FILE_NOT_FOUND',
            ], 404);
        }

        $disk = Storage::disk('private');

        // Cloud disks (S3 etc.) can sign their own URL; local disks cannot.
        try {
            if (method_exists($disk, 'providesTemporaryUrls') ? $disk->providesTemporaryUrls() : false) {
                return response()->json([
                    'download_url' => $disk->temporaryUrl($book->file_path, now()->addMinutes(30)),
                ]);
            }
        } catch (\Throwable $e) {
            // fall through to the signed streaming route
        }

        return response()->json([
            'download_url' => URL::temporarySignedRoute('books.file', now()->addMinutes(30), ['id' => $book->id]),
        ]);
    }

    /**
     * Stream the stored book file. Accessed through a temporary signed URL.
     */
    public function file(int $id): StreamedResponse|JsonResponse
    {
        $book = Book::findOrFail($id);

        if (! $book->file_path || ! Storage::disk('private')->exists($book->file_path)) {
            return response()->json([
                'message' => 'File not found',
                'code' => 'FILE_NOT_FOUND',
            ], 404);
        }

        $extension = pathinfo($book->file_path, PATHINFO_EXTENSION) ?: 'pdf';
        $filename = Str::slug($book->title ?: 'book').'.'.$extension;

        return Storage::disk('private')->download($book->file_path, $filename, [
            'Content-Type' => $book->mime ?: 'application/pdf',
        ]);
    }

    public function summaries(Request $request, int $id): JsonResponse
    {
        $book = $request->user()->books()->findOrFail($id);

        $summaries = Summary::whereHas('lecture', function ($q) use ($request, $book) {
            $q->where('user_id', $request->user()->id)
                ->where('book_id', $book->id);
        })->with('lecture')->latest()->get();

        return response()->json([
            'data' => SummaryResource::collection($summaries),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $book = $request->user()->books()->findOrFail($id);

        // Delete file
        Storage::disk('private')->delete($book->file_path);

        $book->delete();

        return response()->json([
            'message' => 'Book deleted',
        ]);
    }
}
