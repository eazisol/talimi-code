<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreFlashcardDeckRequest;
use App\Http\Resources\FlashcardDeckResource;
use App\Http\Resources\FlashcardResource;
use Illuminate\Http\JsonResponse;
use App\Support\ListCap;
use Illuminate\Http\Request;

class FlashcardDeckController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = $request->user()->flashcardDecks();

        if ($request->has('course_id')) {
            $query->where('course_id', $request->course_id);
        }

        if ($request->has('lecture_id')) {
            $query->where('lecture_id', $request->lecture_id);
        }

        $decks = ListCap::apply($query->withCount('flashcards')->orderBy('created_at', 'desc'), $request)->get();

        return response()->json([
            'data' => FlashcardDeckResource::collection($decks),
        ]);
    }

    public function store(StoreFlashcardDeckRequest $request): JsonResponse
    {
        $deck = $request->user()->flashcardDecks()->create($request->validated());

        return response()->json([
            'message' => 'Deck created',
            'deck' => new FlashcardDeckResource($deck),
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $deck = $request->user()->flashcardDecks()
            ->with('flashcards')
            ->withCount('flashcards')
            ->findOrFail($id);
        $flashcards = $deck->flashcards;

        return response()->json([
            'deck' => new FlashcardDeckResource($deck),
            'flashcards' => FlashcardResource::collection($flashcards),
        ]);
    }

    public function update(StoreFlashcardDeckRequest $request, int $id): JsonResponse
    {
        $deck = $request->user()->flashcardDecks()->findOrFail($id);
        $deck->update($request->validated());

        return response()->json([
            'message' => 'Deck updated',
            'deck' => new FlashcardDeckResource($deck),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $deck = $request->user()->flashcardDecks()->findOrFail($id);
        $deck->delete();

        return response()->json([
            'message' => 'Deck deleted',
        ]);
    }
}
