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
use App\Support\EditIntent;
use Illuminate\Support\Facades\DB;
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
            'action'      => ['nullable', 'string', 'in:ask,rewrite,graph,edit'],
            'source'      => ['nullable', 'string', 'in:material,general'],
            'base_updated_at' => ['nullable', 'string', 'max:40'],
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

        // --- AI-4: a request to CHANGE the material is never answered as a chat reply that claims success ---
        if ($action === 'ask' || $action === 'edit') {
            $intent = $action === 'edit' ? 'title' : EditIntent::detect((string) ($validated['question'] ?? ''));
            if ($intent !== null && $summary === null) {
                return response()->json(['message' => 'Open a summary to change it.', 'code' => 'SUMMARY_REQUIRED'], 422);
            }
            if ($intent === 'title') {
                return $this->handleTitleEdit($request, $ai, $summary, (string) ($validated['question'] ?? 'Make the title shorter'), $validated['base_updated_at'] ?? null);
            }
            if ($intent === 'body' && blank($validated['selection'] ?? null)) {
                // Honest refusal: no AI call, nothing claimed. The student is told how to change text for real.
                return response()->json([
                    'edit' => ['applied' => false, 'target' => 'body', 'reason' => 'EDIT_NOT_SUPPORTED'],
                    'summary_id' => $summary?->id,
                ]);
            }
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
        // AI-6: the answer source. Default is the student's material only; the mode that produced each answer is stored and returned.
        $source = ($validated['source'] ?? 'material') === 'general' ? 'general' : 'material';
        $sourceRule = $source === 'material'
            ? "STRICT MODE: answer ONLY from the study material below. If the answer is not in it, reply with exactly ".self::NOT_IN_MATERIAL." and nothing else.\n\n"
            : "GENERAL MODE: answer from your general knowledge (the material below is only context). Do not say the answer comes from the material unless it really does.\n\n";
        $extra = ($source === 'material' && $summary !== null) ? $this->courseMaterial($summary, $request->user()->id) : '';
        if ($extra !== '') {
            $content = mb_substr($content."\n\n".$extra, 0, self::MAX_SOURCE_CHARACTERS); // one bound for everything sent
        }
        $asked = $sourceRule.$question; // the rule travels with the question; the stored question stays what the student typed

        // Build prior conversation context if the client is following up in a thread.
        $priorTurns = [];
        if ($threadId !== null && $summary !== null) {
            $priorTurns = $this->loadThreadContext($request->user()->id, (int) $threadId, $summary->id);
        }

        try {
            $answer = empty($priorTurns)
                ? $ai->answerQuestion($content, $asked, $selection, $lecture)
                : $ai->answerQuestionWithContext($content, $asked, $priorTurns, $selection, $lecture);
        } catch (AiRequestFailedException|AiNotConfiguredException|ConnectionException $e) {
            return AiErrorResponder::respond($e, 'assistant');
        }

        $notInMaterial = $source === 'material' && str_contains($answer, self::NOT_IN_MATERIAL);
        if ($notInMaterial) {
            $answer = ''; // the client shows a localized "not in your material" message and offers the general answer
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
                'proposal'   => ['source' => $source, 'not_in_material' => $notInMaterial],
            ])
            : null;

        return response()->json([
            'answer'     => $answer,
            'source'     => $source,
            'not_in_material' => $notInMaterial,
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
    // AI-4: real, persisted edits (typed actions). The model never "pretends" to have changed anything.
    // -------------------------------------------------------------------------

    private const NOT_IN_MATERIAL = 'NOT_IN_MATERIAL';

    /** Owner-only material of the same course (other summaries), bounded, for the "Based on my material" mode. */
    private function courseMaterial(Summary $summary, int $userId): string
    {
        $others = Summary::query()
            ->whereHas('lecture', fn ($q) => $q->where('user_id', $userId)->where('course_id', $summary->lecture->course_id))
            ->where('id', '!=', $summary->id)
            ->latest('id')->limit(5)->get(['title', 'content_markdown']);

        return $others->map(fn ($s) => "### Other material of the same course: {$s->title}\n".mb_substr((string) $s->content_markdown, 0, 8000))->implode("\n\n");
    }

    private function handleTitleEdit(Request $request, AiService $ai, Summary $summary, string $instruction, ?string $baseUpdatedAt): JsonResponse
    {
        $before = (string) $summary->title;
        try {
            $proposal = $ai->rewritePassage($before, 'Rewrite this summary TITLE as ONE short plain line. Request: '.$instruction, $summary->lecture);
        } catch (AiRequestFailedException|AiNotConfiguredException|ConnectionException $e) {
            return AiErrorResponder::respond($e, 'assistant');
        }
        $after = EditIntent::cleanTitle((string) ($proposal['proposed'] ?? ''));
        if ($after === null || $after === $before) {
            return response()->json(['edit' => ['applied' => false, 'target' => 'title', 'reason' => 'NO_CHANGE'], 'summary_id' => $summary->id]);
        }

        try {
            $row = DB::transaction(function () use ($summary, $before, $after, $baseUpdatedAt, $request, $instruction) {
                $fresh = Summary::whereKey($summary->id)->lockForUpdate()->firstOrFail();
                if ($fresh->title !== $before || ($baseUpdatedAt !== null && $fresh->updated_at?->toIso8601String() !== $baseUpdatedAt)) {
                    throw new \RuntimeException('STALE');
                }
                $fresh->title = $after;
                $fresh->save();

                return SummaryAiQuestion::create([
                    'user_id' => $request->user()->id, 'summary_id' => $fresh->id, 'question' => $instruction, 'answer' => $after,
                    'action' => 'edit', 'proposal' => ['target' => 'title', 'before' => $before, 'after' => $after, 'undone' => false],
                ])->setRelation('summary', $fresh);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['message' => 'The summary changed while the assistant worked on it. Nothing was changed; ask again.', 'code' => 'EDIT_CONFLICT'], 409);
        }

        return response()->json([
            'edit' => ['applied' => true, 'target' => 'title', 'before' => $before, 'after' => $after, 'history_id' => $row->id, 'updated_at' => $row->summary->updated_at?->toIso8601String()],
            'summary_id' => $summary->id, 'history_id' => $row->id,
        ]);
    }

    /** Undo an applied title edit; refuses when the title was changed again since (never overwrites newer work). */
    public function undoEdit(Request $request, int $summaryId, int $id): JsonResponse
    {
        $this->ownedSummary($request, $summaryId);
        $result = DB::transaction(function () use ($request, $summaryId, $id) {
            $row = SummaryAiQuestion::where('summary_id', $summaryId)->where('user_id', $request->user()->id)->where('action', 'edit')->lockForUpdate()->findOrFail($id);
            $p = $row->proposal ?? [];
            if (($p['undone'] ?? false) || ($p['target'] ?? '') !== 'title') {
                return ['code' => 'ALREADY_UNDONE'];
            }
            $summary = Summary::whereKey($summaryId)->lockForUpdate()->firstOrFail();
            if ($summary->title !== ($p['after'] ?? null)) {
                return ['code' => 'CHANGED_SINCE'];
            }
            $summary->title = (string) $p['before'];
            $summary->save();
            $row->update(['proposal' => array_merge($p, ['undone' => true]), 'answer' => (string) $p['before']]);

            return ['title' => $summary->title];
        });
        if (isset($result['code'])) {
            return response()->json(['message' => $result['code'] === 'CHANGED_SINCE' ? 'The title was changed again since, so it was not reverted.' : 'This change was already undone.', 'code' => $result['code']], 409);
        }

        return response()->json(['title' => $result['title']]);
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
