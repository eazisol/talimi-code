<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreFolderRequest;
use App\Http\Resources\FolderResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FolderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $folders = $request->user()
            ->folders()
            ->withCount('items')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => FolderResource::collection($folders),
        ]);
    }

    public function store(StoreFolderRequest $request): JsonResponse
    {
        $folder = $request->user()->folders()->create($request->validated());

        return response()->json([
            'message' => 'Folder created',
            'folder' => new FolderResource($folder),
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $folder = $request->user()->folders()
            ->with(['items' => fn ($q) => $q->latest()])
            ->withCount('items')
            ->findOrFail($id);

        return response()->json([
            'folder' => new FolderResource($folder),
        ]);
    }

    public function update(StoreFolderRequest $request, int $id): JsonResponse
    {
        $folder = $request->user()->folders()->findOrFail($id);
        $folder->update($request->validated());

        return response()->json([
            'message' => 'Folder updated',
            'folder' => new FolderResource($folder),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $folder = $request->user()->folders()->findOrFail($id);
        $folder->delete();

        return response()->json([
            'message' => 'Folder deleted',
        ]);
    }
}
