<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\GoogleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GoogleDriveController extends Controller
{
    public function __construct(private readonly GoogleService $google)
    {
    }

    public function status(Request $request): JsonResponse
    {
        $user = $request->user();

        $connected = $this->google->hasDriveAccess($user);

        return response()->json([
            'connected' => $connected,
            'email' => $connected ? $user->google_email : null,
        ]);
    }

    public function files(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$this->google->hasDriveAccess($user)) {
            return response()->json([
                'message' => 'Google Drive is not connected',
                'code' => 'GOOGLE_DRIVE_NOT_CONNECTED',
            ], 409);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'folder_id' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $files = $this->google->listFiles(
                $user,
                $validated['search'] ?? null,
                $validated['folder_id'] ?? null,
            );
        } catch (\RuntimeException $e) {
            report($e);

            return response()->json([
                'message' => 'Could not reach Google Drive. Try reconnecting your account.',
                'code' => 'GOOGLE_DRIVE_ERROR',
            ], 502);
        }

        return response()->json(['data' => $files]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $this->google->revoke($request->user());

        return response()->json(['message' => 'Google Drive disconnected']);
    }
}
