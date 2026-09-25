<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreFolderItemRequest;
use App\Http\Resources\FolderItemResource;
use App\Models\FolderItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FolderItemController extends Controller
{
    public function index(Request $request, int $folderId): JsonResponse
    {
        $folder = $request->user()->folders()->findOrFail($folderId);

        $items = $folder->items()->latest()->get();

        return response()->json([
            'data' => FolderItemResource::collection($items),
        ]);
    }

    public function store(StoreFolderItemRequest $request, int $folderId): JsonResponse
    {
        $folder = $request->user()->folders()->findOrFail($folderId);

        $item = $folder->items()->create($request->validated());

        return response()->json([
            'item' => new FolderItemResource($item),
        ], 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $item = FolderItem::whereHas('folder', function ($q) use ($request) {
            $q->where('user_id', $request->user()->id);
        })->findOrFail($id);

        $item->delete();

        return response()->json([
            'message' => 'Item deleted',
        ]);
    }
}
