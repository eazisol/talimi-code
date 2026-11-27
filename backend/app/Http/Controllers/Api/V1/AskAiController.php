<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AiNotConfiguredException;
use App\Exceptions\AiRequestFailedException;
use App\Http\Controllers\Controller;
use App\Support\AiErrorResponder;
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
     * Ask the AI about a summary.
     *
     * Supported actions:
     *   ask    (default) — plain Q&A with optional prior-turn threading
     *   rewrite          — improve a selected passage per an instruction; returns proposal
     *   graph            — suggest a chart from the study material; returns proposal or null
     *
     * Follow-up / threading:
     *   Pass thread_id = history_id of the first turn in a thread to include prior context.
     *   The backend loads up to 10 prior turns from that thread and passes them to the AI.
     */
    public function ask(Request $request, AiService $ai): JsonResponse
    {
        $validated = $request->validate([
            'summary_id'  => ['nullable', 'integer'],
            'question'    => ['required_unless:action,graph', 'nullable', 'string', 'max:2000'],
            'selection'   => ['nullable', 'string', 'max:8000'],
            'thread_id'   => ['nullable', 'integer'],
            'action'      => ['nullable', 'string', 'in:ask,rewrite,graph'],
            'instruction' => ['nullable', 'string', 'max:2000'],
        ]);

        $action = $validated['action'] ?? 'ask';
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

        if ($action !== 'graph' && blank($content) && blank($validated['selection'] ?? null)) {
            return response()->json([
                'message' => 'There is no study material to answer from yet.',
                'code' => 'EMPTY_SOURCE',
            ], 422);
        }

        if (! AiUsageGuard::allow($request->user())) {
            return AiUsageGuard::limitedResponse();
        }

        // --- Dispatch to the right AI path ---

        if ($action === 'rewrite') {
            return $this->handleRewrite($request, $ai, $summary, $validated);
        }

        if ($action === 'graph') {
            return $this->handleGraph($request, $ai, $summary, $content, $validated);
        }

        // Default: ask (plain Q&A, with optional thread context)
        return $this->handleAsk($request, $ai, $summary, $content, $validated);
    }

    // -------------------------------------------------------------------------
    // Action handlers
    // -------------------------------------------------------------------------

    private function handleAsk(Request $request, AiService $ai, ?Summary $summary, string $content, array $validated): JsonResponse
    {
        $question  = (string) ($validated['question'] ?? '');
        $selection = $validated['selection'] ?? null;
        $threadId  = $validated['thread_id'] ?? null;
        $lecture   = $summary?->lecture;

        // Build prior conversation context if the client is following up in a thread.
        $priorTurns = [];
        if ($threadId !== null && $summary !== null) {
            $priorTurns = $this->loadThreadContext($request->user()->id, (int) $threadId, $summary->id);
        }

        try {
            $answer = empty($priorTurns)
                ? $ai->answerQuestion($content, $question, $selection, $lecture)
                : $ai->answerQuestionWithContext($content, $question, $priorTurns, $selection, $lecture);
        } catch (AiRequestFailedException|AiNotConfiguredException|ConnectionException $e) {
            return AiErrorResponder::respond($e, 'assistant');
        }

        // Determine the actual thread root id.
        $savedThreadId = $threadId;
        if ($savedThreadId === null && ! empty($priorTurns)) {
            // Should not happen, but be safe.
            $savedThreadId = null;
        }

        $saved = $summary
            ? SummaryAiQuestion::create([
                'user_id'    => $request->user()->id,
                'summary_id' => $summary->id,
                'question'   => $question,
                'selection'  => $selection,
                'answer'     => $answer,
                'thread_id'  => $savedThreadId,
                'action'     => 'ask',
            ])
            : null;

        return response()->json([
            'answer'     => $answer,
            'summary_id' => $summary?->id,
            'history_id' => $saved?->id,
            'thread_id'  => $saved?->thread_id,
        ]);
    }

    private function handleRewrite(Request $request, AiService $ai, ?Summary $summary, array $validated): JsonResponse
    {
        $passage     = (string) ($validated['selection'] ?? '');
        $instruction = (string) ($validated['instruction'] ?? $validated['question'] ?? 'Improve this paragraph');
        $lecture     = $summary?->lecture;

        if (blank($passage)) {
            return response()->json(['message' => 'Please select a passage to rewrite.', 'code' => 'SELECTION_REQUIRED'], 422);
        }

        try {
            $proposal = $ai->rewritePassage($passage, $instruction, $lecture);
        } catch (AiRequestFailedException|AiNotConfiguredException|ConnectionException $e) {
            return AiErrorResponder::respond($e, 'assistant');
        }

        $saved = $summary
            ? SummaryAiQuestion::create([
                'user_id'    => $request->user()->id,
                'summary_id' => $summary->id,
                'question'   => $instruction,
                'selection'  => $passage,
                'answer'     => $proposal['proposed'],
                'action'     => 'rewrite',
                'proposal'   => $proposal,
            ])
            : null;

        return response()->json([
            'action'     => 'rewrite',
            'proposal'   => $proposal,
            'summary_id' => $summary?->id,
            'history_id' => $saved?->id,
        ]);
    }

    private function handleGraph(Request $request, AiService $ai, ?Summary $summary, string $content, array $validated): JsonResponse
    {
        $selection = $validated['selection'] ?? null;
        $lecture   = $summary?->lecture;

        try {
            $proposal = $ai->suggestGraph($content, $selection, $lecture);
        } catch (AiRequestFailedException|AiNotConfiguredException|ConnectionException $e) {
            return AiErrorResponder::respond($e, 'assistant');
        }

        $saved = null;
        if ($proposal !== null && $summary !== null) {
            $saved = SummaryAiQuestion::create([
                'user_id'    => $request->user()->id,
                'summary_id' => $summary->id,
                'question'   => 'Generate graph from this content',
                'selection'  => $selection,
                'answer'     => json_encode($proposal),
                'action'     => 'graph',
                'proposal'   => $proposal,
            ]);
        }

        return response()->json([
            'action'     => 'graph',
            'proposal'   => $proposal,   // null means no suitable data
            'summary_id' => $summary?->id,
            'history_id' => $saved?->id,
        ]);
    }

    // -------------------------------------------------------------------------
    // History endpoints (unchanged behaviour, plus thread_id in row output)
    // -------------------------------------------------------------------------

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

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function ownedSummary(Request $request, int $summaryId): Summary
    {
        return Summary::whereHas('lecture', fn ($q) => $q->where('user_id', $request->user()->id))
            ->findOrFail($summaryId);
    }

    /**
     * Load up to 10 prior turns from a conversation thread for context.
     *
     * @return array<int, array{role: string, text: string}>
     */
    private function loadThreadContext(int $userId, int $threadId, int $summaryId): array
    {
        $rows = SummaryAiQuestion::query()
            ->where('user_id', $userId)
            ->where('summary_id', $summaryId)
            ->where(function ($q) use ($threadId) {
                // The thread root itself or any child in the same thread.
                $q->where('id', $threadId)->orWhere('thread_id', $threadId);
            })
            ->oldest('id')
            ->limit(10)
            ->get();

        $turns = [];
        foreach ($rows as $row) {
            $turns[] = ['role' => 'user',      'text' => $row->question];
            $turns[] = ['role' => 'assistant',  'text' => $row->answer];
        }

        return $turns;
    }

    /** @return array<string, mixed> */
    private function row(SummaryAiQuestion $row): array
    {
        return [
            'id'         => $row->id,
            'question'   => $row->question,
            'selection'  => $row->selection,
            'answer'     => $row->answer,
            'action'     => $row->action ?? 'ask',
            'proposal'   => $row->proposal,
            'thread_id'  => $row->thread_id,
            'created_at' => $row->created_at?->toIso8601String(),
        ];
    }
}
