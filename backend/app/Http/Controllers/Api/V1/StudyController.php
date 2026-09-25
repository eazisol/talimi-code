<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Flashcard;
use App\Services\SpacedRepetitionService;
use App\Services\StudyActivityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudyController extends Controller
{
    public function __construct(
        private readonly SpacedRepetitionService $srs,
        private readonly StudyActivityService $activity,
    ) {
    }

    /** Cards due today across the student's decks. */
    public function due(Request $request): JsonResponse
    {
        $limit = min(100, max(1, (int) $request->query('limit', 20)));

        $cards = $this->scope($request)
            ->where(fn ($q) => $q->whereNull('flashcards.due_at')->orWhere('flashcards.due_at', '<=', now()))
            ->when($request->query('deck_id'), fn ($q, $deck) => $q->where('flashcards.deck_id', $deck))
            ->orderByRaw('flashcards.due_at is null desc')
            ->orderBy('flashcards.due_at')
            ->limit($limit)
            ->get(['flashcards.*']);

        return response()->json([
            'data' => $cards->map(fn ($c) => $this->card($c))->values(),
        ]);
    }

    /** Counts for the study dashboard. */
    public function stats(Request $request): JsonResponse
    {
        $base = $this->scope($request);

        return response()->json([
            'data' => [
                'total' => (clone $base)->count(),
                'due' => (clone $base)->where(fn ($q) => $q->whereNull('flashcards.due_at')->orWhere('flashcards.due_at', '<=', now()))->count(),
                'learning' => (clone $base)->where('flashcards.repetitions', '>', 0)->where('flashcards.repetitions', '<', 3)->count(),
                'mastered' => (clone $base)->where('flashcards.repetitions', '>=', 3)->count(),
                'reviewed_today' => (clone $base)->whereDate('flashcards.last_reviewed_at', today())->count(),
            ],
        ]);
    }

    /** Grade a card: 0 again, 3 hard, 4 good, 5 easy. */
    public function review(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['grade' => ['required', 'integer', 'min:0', 'max:5']]);

        $card = $this->scope($request)->where('flashcards.id', $id)->firstOrFail(['flashcards.*']);
        $card = $this->srs->review($card, $data['grade']);
        $this->activity->record($request->user(), StudyActivityService::CARD_REVIEW_SECONDS);

        return response()->json(['data' => $this->card($card)]);
    }

    private function scope(Request $request)
    {
        return Flashcard::query()
            ->join('flashcard_decks', 'flashcard_decks.id', '=', 'flashcards.deck_id')
            ->where('flashcard_decks.user_id', $request->user()->id)
            ->select('flashcards.*');
    }

    private function card(Flashcard $card): array
    {
        return [
            'id' => $card->id,
            'deck_id' => $card->deck_id,
            'front' => $card->front,
            'back' => $card->back,
            'repetitions' => (int) $card->repetitions,
            'interval_days' => (int) $card->interval_days,
            'ease_factor' => (float) $card->ease_factor,
            'due_at' => $card->due_at?->toIso8601String(),
            'last_reviewed_at' => $card->last_reviewed_at?->toIso8601String(),
        ];
    }
}
