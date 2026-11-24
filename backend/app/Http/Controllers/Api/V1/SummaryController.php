<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\MoveSummaryRequest;
use App\Http\Requests\UpdateSummaryRequest;
use App\Http\Resources\PublicSummaryResource;
use App\Http\Resources\SummaryResource;
use App\Models\FolderItem;
use App\Models\Summary;
use App\Models\SummaryShare;
use App\Services\PdfService;
use Illuminate\Http\JsonResponse;
use App\Support\ListCap;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SummaryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = $request->user()
            ->lectures()
            ->whereHas('summary')
            ->with(['summary.lecture.course', 'summary.lecture.flashcardDeck']);

        if ($request->has('course_id')) {
            $query->where('course_id', $request->course_id);
        }

        if ($request->has('folder_id')) {
            $query->whereHas('summary.folderItems', function ($q) use ($request) {
                $q->where('folder_id', $request->folder_id);
            });
        }

        $lectures = ListCap::apply($query, $request)->get();

        return response()->json([
            'data' => SummaryResource::collection($lectures->pluck('summary')),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $summary = Summary::whereHas('lecture', function ($q) use ($request) {
            $q->where('user_id', $request->user()->id);
        })->findOrFail($id);

        return response()->json([
            'summary' => new SummaryResource($summary->load([
                'lecture.course',
                'lecture.flashcardDeck',
                'folderItems.folder',
            ])),
        ]);
    }

    public function update(UpdateSummaryRequest $request, int $id): JsonResponse
    {
        $summary = Summary::whereHas('lecture', function ($q) use ($request) {
            $q->where('user_id', $request->user()->id);
        })->findOrFail($id);

        $summary->update($request->validated());

        return response()->json([
            'message' => 'Summary updated',
            'summary' => new SummaryResource($summary),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $summary = Summary::whereHas('lecture', function ($q) use ($request) {
            $q->where('user_id', $request->user()->id);
        })->findOrFail($id);

        // Delete folder items
        FolderItem::where('summary_id', $summary->id)->delete();

        $summary->delete();

        return response()->json([
            'message' => 'Summary deleted',
        ]);
    }

    public function move(MoveSummaryRequest $request, int $id): JsonResponse
    {
        $summary = Summary::whereHas('lecture', function ($q) use ($request) {
            $q->where('user_id', $request->user()->id);
        })->findOrFail($id);

        // course_id re-files the summary's lecture under another course (the
        // summary has no course column); folder_id files it into a folder.
        // Both ids are already owner-validated by MoveSummaryRequest.
        DB::transaction(function () use ($request, $summary) {
            if ($request->filled('course_id')) {
                $summary->lecture()->update(['course_id' => (int) $request->course_id]);
            }

            if ($request->filled('folder_id')) {
                FolderItem::updateOrCreate(
                    ['summary_id' => $summary->id],
                    [
                        'folder_id' => (int) $request->folder_id,
                        'text' => $summary->title,
                        'source' => 'course',
                    ]
                );
            }
        });

        return response()->json([
            'message' => 'Summary moved',
        ]);
    }

    public function share(Request $request, int $id): JsonResponse
    {
        $summary = Summary::whereHas('lecture', function ($q) use ($request) {
            $q->where('user_id', $request->user()->id);
        })->findOrFail($id);

        $shareToken = $this->uniqueShareToken();
        $summary->shares()->create(['token' => $shareToken]);

        // The link people copy points at the frontend share page; the API URL
        // stays valid for older links and is returned as api_url.
        $shareUrl = rtrim((string) config('app.frontend_url'), '/').'/share/'.$shareToken;
        $apiUrl = url("/api/v1/public/summaries/{$summary->id}?token={$shareToken}");

        return response()->json([
            'share_token' => $shareToken,
            'share_url' => $shareUrl,
            'api_url' => $apiUrl,
        ]);
    }

    public function revokeShare(Request $request, int $id): JsonResponse
    {
        $summary = Summary::whereHas('lecture', function ($q) use ($request) {
            $q->where('user_id', $request->user()->id);
        })->findOrFail($id);

        $revoked = $summary->shares()->delete();

        return response()->json(['revoked' => $revoked]);
    }

    public function publicShowByToken(Request $request, string $token): JsonResponse
    {
        $share = SummaryShare::where('token', $token)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            // A share dies with its recording: an archived (soft-deleted) lecture 404s like an unknown token.
            ->whereHas('summary.lecture')
            ->with('summary')
            ->firstOrFail();

        return response()->json(
            (new PublicSummaryResource($share->summary))->resolve($request)
        );
    }

    public function publicShow(Request $request, int $id): JsonResponse
    {
        $token = $request->query('token');

        if (! is_string($token) || $token === '') {
            abort(404);
        }

        $share = SummaryShare::where('summary_id', $id)
            ->where('token', $token)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->whereHas('summary.lecture')
            ->with('summary')
            ->firstOrFail();

        return response()->json(
            (new PublicSummaryResource($share->summary))->resolve($request)
        );
    }

    public function pdf(Request $request, int $id, PdfService $pdfService): JsonResponse|StreamedResponse
    {
        $summary = Summary::whereHas('lecture', function ($q) use ($request) {
            $q->where('user_id', $request->user()->id);
        })->findOrFail($id);

        $pdfPath = $pdfService->generateSummaryPdf($summary);

        // The web app downloads with Accept: application/pdf and saves the body as a file, so it
        // must receive the PDF itself (the private-disk URL below is not browser-reachable).
        if (str_contains((string) $request->header('Accept'), 'application/pdf')) {
            return Storage::disk('private')->download($pdfPath, (Str::slug((string) $summary->title) ?: 'summary').'.pdf', ['Content-Type' => 'application/pdf']);
        }

        $url = $pdfService->getDownloadUrl($pdfPath);

        return response()->json([
            'pdf_url' => $url,
        ]);
    }

    private function uniqueShareToken(): string
    {
        do {
            $token = Str::random(64);
        } while (SummaryShare::where('token', $token)->exists());

        return $token;
    }
}
