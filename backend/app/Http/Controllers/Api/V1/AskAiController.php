<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AiNotConfiguredException;
use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use App\Http\Controllers\Controller;
use App\Models\Summary;
use App\Models\SummaryAiQuestion;
use App\Services\AiService;
use App\Services\AiUsageGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AskAiController extends Controller
{
    private const MAX_SOURCE_CHARACTERS = 100000;

    /**
     * Answers a question about one of the user's summaries, optionally scoped
     * to a highlighted passage.
     */
    public function ask(Request $request, AiService $ai): JsonResponse
    {
        $validated = $request->validate([
            'summary_id' => ['nullable', 'integer'],
            'question' => ['required', 'string', 'max:2000'],
            'selection' => ['nullable', 'string', 'max:8000'],
        ]);

        $summary = null;

        if (! blank($validated['summary_id'] ?? null)) {
            $summary = Summary::with('lecture')
                ->whereHas('lecture', fn ($q) => $q->where('user_id', $request->user()->id))
                ->find((int) $validated['summary_id']);

            if (! $summary) {
                return response()->json(['message' => 'Summary not found.', 'code' => 'NOT_FOUND'], 404);
            }
        }

        if ($summary === null && config('services.ai_limits.ask_requires_summary')) {
            return response()->json([
                'message' => 'Open a summary to ask questions about it.',
                'code' => 'SUMMARY_REQUIRED',
            ], 422);
        }

        $content = mb_substr((string) ($summary?->content_markdown ?? ''), 0, self::MAX_SOURCE_CHARACTERS);

        if (blank($content) && blank($validated['selection'] ?? null)) {
            return response()->json([
                'message' => 'There is no study material to answer from yet.',
                'code' => 'EMPTY_SOURCE',
            ], 422);
        }

        if (! AiUsageGuard::allow($request->user())) {
            return AiUsageGuard::limitedResponse();
        }

        try {
            $answer = $ai->answerQuestion(
                $content,
                $validated['question'],
                $validated['selection'] ?? null,
                $summary?->lecture,
            );
        } catch (AiNotConfiguredException) {
            return response()->json([
                'message' => AiNotConfiguredException::USER_MESSAGE,
                'code' => AiNotConfiguredException::CODE,
            ], 503);
        } catch (AiRateLimitedException $e) {
            return response()->json([
                'message' => 'The assistant is busy right now. Please try again in a moment.',
                'code' => 'AI_RATE_LIMITED',
            ], 429);
        } catch (AiRequestFailedException|ConnectionException $e) {
            return response()->json([
                'message' => 'The assistant could not answer. Please try again.',
                'code' => 'AI_GENERATION_FAILED',
            ], 502);
        }

        // Keep the exchange so it can be re-read from the summary's AI history.
        $saved = $summary
            ? SummaryAiQuestion::create([
                'user_id' => $request->user()->id,
                'summary_id' => $summary->id,
                'question' => $validated['question'],
                'selection' => $validated['selection'] ?? null,
                'answer' => $answer,
            ])
            : null;

        return response()->json([
            'answer' => $answer,
            'summary_id' => $summary?->id,
            'history_id' => $saved?->id,
        ]);
    }

    /** Past questions on one summary, newest first. */
    public function history(Request $request, int $summaryId): JsonResponse
    {
        $this->ownedSummary($request, $summaryId);

        $rows = SummaryAiQuestion::query()
            ->where('summary_id', $summaryId)
            ->where('user_id', $request->user()->id)
            ->latest('id')
            ->limit(100)
            ->get()
            ->map(fn (SummaryAiQuestion $row) => $this->row($row));

        return response()->json(['data' => $rows]);
    }

    public function forget(Request $request, int $summaryId, int $id): JsonResponse
    {
        $this->ownedSummary($request, $summaryId);

        SummaryAiQuestion::query()
            ->where('summary_id', $summaryId)
            ->where('user_id', $request->user()->id)
            ->findOrFail($id)
            ->delete();

        return response()->json(['message' => 'Removed from AI history']);
    }

    private function ownedSummary(Request $request, int $summaryId): Summary
    {
        return Summary::whereHas('lecture', fn ($q) => $q->where('user_id', $request->user()->id))
            ->findOrFail($summaryId);
    }

    /** @return array<string, mixed> */
    private function row(SummaryAiQuestion $row): array
    {
        return [
            'id' => $row->id,
            'question' => $row->question,
            'selection' => $row->selection,
            'answer' => $row->answer,
            'created_at' => $row->created_at?->toIso8601String(),
        ];
    }
}
