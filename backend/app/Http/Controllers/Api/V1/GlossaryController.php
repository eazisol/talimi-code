<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AiNotConfiguredException;
use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreGlossaryTermRequest;
use App\Http\Resources\GlossaryTermResource;
use App\Models\GlossaryTerm;
use App\Models\Summary;
use App\Services\AiService;
use App\Services\AiUsageGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use App\Support\ListCap;
use Illuminate\Http\Request;

class GlossaryController extends Controller
{
    /** Keeps a long summary inside a sane token budget. */
    private const MAX_SOURCE_CHARACTERS = 100000;

    private const DEFAULT_TERM_COUNT = 12;

    public function index(Request $request): JsonResponse
    {
        $query = GlossaryTerm::where('user_id', $request->user()->id)->with('summary');

        if ($request->filled('summary_id')) {
            $query->where('summary_id', $request->integer('summary_id'));
        }

        if ($request->filled('q')) {
            $search = trim((string) $request->input('q'));
            $query->where(function ($q) use ($search) {
                $q->where('term', 'like', "%{$search}%")
                    ->orWhere('definition', 'like', "%{$search}%");
            });
        }

        $terms = ListCap::apply($query->orderBy('term'), $request)->get();

        return response()->json(['data' => GlossaryTermResource::collection($terms)]);
    }

    public function store(StoreGlossaryTermRequest $request): JsonResponse
    {
        $summary = $this->ownedSummary($request, $request->input('summary_id'));

        $term = GlossaryTerm::create([
            'user_id' => $request->user()->id,
            'summary_id' => $summary?->id,
            'term' => trim((string) $request->input('term')),
            'definition' => trim((string) $request->input('definition')),
            'source' => GlossaryTerm::SOURCE_MANUAL,
        ]);

        return (new GlossaryTermResource($term))->response()->setStatusCode(201);
    }

    public function update(StoreGlossaryTermRequest $request, int $id): JsonResponse
    {
        $term = $this->scopedTerm($request, $id);

        $term->update(array_filter([
            'term' => $request->filled('term') ? trim((string) $request->input('term')) : null,
            'definition' => $request->filled('definition') ? trim((string) $request->input('definition')) : null,
        ], fn ($value) => $value !== null));

        return (new GlossaryTermResource($term->fresh()))->response();
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->scopedTerm($request, $id)->delete();

        return response()->json(null, 204);
    }

    /**
     * Extracts key terms from one of the user's summaries and stores any that
     * are not already in their glossary.
     */
    public function generate(Request $request, AiService $ai): JsonResponse
    {
        $validated = $request->validate([
            'summary_id' => ['required', 'integer'],
            'count' => ['nullable', 'integer', 'min:3', 'max:30'],
        ]);

        $summary = $this->ownedSummary($request, $validated['summary_id']);

        if (! $summary) {
            return response()->json(['message' => 'Summary not found.', 'code' => 'NOT_FOUND'], 404);
        }

        $content = mb_substr((string) $summary->content_markdown, 0, self::MAX_SOURCE_CHARACTERS);

        if (blank($content)) {
            return response()->json([
                'message' => 'There is no study material to build a glossary from yet.',
                'code' => 'EMPTY_SOURCE',
            ], 422);
        }

        if (! AiUsageGuard::allow($request->user())) {
            return AiUsageGuard::limitedResponse();
        }

        try {
            $generated = $ai->generateGlossary(
                $content,
                (int) ($validated['count'] ?? self::DEFAULT_TERM_COUNT),
                $summary->lecture,
            );
        } catch (AiNotConfiguredException) {
            return response()->json([
                'message' => AiNotConfiguredException::USER_MESSAGE,
                'code' => AiNotConfiguredException::CODE,
            ], 503);
        } catch (AiRateLimitedException $e) {
            return response()->json([
                'message' => 'The glossary generator is busy right now. Please try again in a moment.',
                'code' => 'AI_RATE_LIMITED',
            ], 429);
        } catch (AiRequestFailedException|ConnectionException $e) {
            return response()->json([
                'message' => 'The glossary could not be generated. Please try again.',
                'code' => 'AI_GENERATION_FAILED',
            ], 502);
        }

        $existing = GlossaryTerm::where('user_id', $request->user()->id)
            ->where('summary_id', $summary->id)
            ->pluck('term')
            ->map(fn ($term) => mb_strtolower($term))
            ->all();

        $created = [];

        foreach ($generated as $item) {
            if (in_array(mb_strtolower($item['term']), $existing, true)) {
                continue;
            }

            $existing[] = mb_strtolower($item['term']);
            $created[] = GlossaryTerm::create([
                'user_id' => $request->user()->id,
                'summary_id' => $summary->id,
                'term' => $item['term'],
                'definition' => $item['definition'],
                'source' => GlossaryTerm::SOURCE_AI,
            ]);
        }

        return response()->json([
            'data' => GlossaryTermResource::collection(collect($created)),
        ], 201);
    }

    private function scopedTerm(Request $request, int $id): GlossaryTerm
    {
        return GlossaryTerm::where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function ownedSummary(Request $request, mixed $summaryId): ?Summary
    {
        if (blank($summaryId)) {
            return null;
        }

        return Summary::with('lecture')
            ->whereHas('lecture', fn ($q) => $q->where('user_id', $request->user()->id))
            ->find((int) $summaryId);
    }
}
