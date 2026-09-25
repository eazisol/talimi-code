<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpsertFlashcardRequest;
use App\Http\Resources\FlashcardResource;
use App\Models\Flashcard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FlashcardController extends Controller
{
    public function store(UpsertFlashcardRequest $request, int $deckId): JsonResponse
    {
        $deck = $request->user()->flashcardDecks()->findOrFail($deckId);
        $flashcard = $deck->flashcards()->create($request->validated());

        return (new FlashcardResource($flashcard))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpsertFlashcardRequest $request, int $id): JsonResponse
    {
        $flashcard = $this->scopedFlashcard($request, $id);

        $flashcard->update($request->validated());

        return (new FlashcardResource($flashcard->fresh()))->response();
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $flashcard = $this->scopedFlashcard($request, $id);

        $flashcard->delete();

        return response()->json(null, 204);
    }

    private function scopedFlashcard(Request $request, int $id): Flashcard
    {
        return Flashcard::whereHas('deck', function ($q) use ($request) {
            $q->where('user_id', $request->user()->id);
        })->findOrFail($id);
    }
}
