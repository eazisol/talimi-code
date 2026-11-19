<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdatePasswordRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Services\DataExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'user' => new UserResource($request->user()->load(['college', 'major'])),
        ]);
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validated();

        if (isset($data['avatar'])) {
            // Delete old avatar if exists
            if ($user->avatar_path) {
                Storage::disk('private')->delete($user->avatar_path);
            }
            $path = $request->file('avatar')->store('avatars', 'private');
            $data['avatar_path'] = $path;
            unset($data['avatar']);
        }

        if (array_key_exists('notification_preferences', $data)) {
            $data['notification_preferences'] = array_merge(
                $user::DEFAULT_NOTIFICATION_PREFERENCES,
                $data['notification_preferences'],
            );
        }

        $user->update($data);

        return response()->json([
            'message' => 'Profile updated',
            'user' => new UserResource($user->fresh()->load(['college', 'major'])),
        ]);
    }

    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'message' => 'Current password is incorrect',
                'code' => 'INVALID_PASSWORD',
            ], 400);
        }

        $user->update([
            'password' => Hash::make($request->password),
        ]);

        // Revoke all tokens except current
        $user->tokens()->where('id', '!=', $user->currentAccessToken()->id)->delete();

        return response()->json([
            'message' => 'Password updated',
        ]);
    }

    public function avatar(Request $request): StreamedResponse
    {
        $user = $request->user();

        abort_unless(
            $user->avatar_path && Storage::disk('private')->exists($user->avatar_path),
            404
        );

        return Storage::disk('private')->response($user->avatar_path);
    }

    public function destroy(Request $request): JsonResponse
    {
        $user = $request->user();

        // Delete avatar
        if ($user->avatar_path) {
            Storage::disk('private')->delete($user->avatar_path);
        }

        // Delete all tokens
        $user->tokens()->delete();

        $user->update(['status' => 'suspended']);

        return response()->json([
            'message' => 'Account deleted',
        ]);
    }

    /**
     * Privacy export: JSON attachment of the caller's own data.
     * Independent of account deletion (which remains a suspend).
     */
    public function export(Request $request, DataExportService $exports): StreamedResponse
    {
        $user = $request->user();
        $payload = $exports->build($user);
        $filename = 'talimi-data-export-'.$user->id.'-'.now()->format('Y-m-d').'.json';

        return response()->streamDownload(static function () use ($payload): void {
            echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        }, $filename, [
            'Content-Type' => 'application/json',
        ]);
    }
}
