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

    /**
     * POST /profile/deactivate: the person deactivates THEIR OWN account (#5, client decision 2026-11-27: deactivation
     * only). Nothing is deleted or anonymised: personal data and uploads stay. The account is locked, every session
     * and token is revoked, and providers disappear from the directory. Only an administrator can reactivate it.
     *
     * Needs explicit confirmation and recent authentication: the current password, or, for an account that signed in
     * with Google and has no password of its own, a session that was started in the last 10 minutes.
     */
    public function deactivate(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'confirm' => ['required', 'accepted'],
            'password' => ['nullable', 'string', 'max:255'],
        ]);

        $recent = $user->currentAccessToken()?->created_at?->gt(now()->subMinutes(10)) ?? false;
        $passwordOk = filled($data['password'] ?? null) && Hash::check($data['password'], $user->password);
        $googleOnly = filled($user->google_id) && blank($data['password'] ?? null);

        if (! $passwordOk && ! ($googleOnly && $recent)) {
            return response()->json([
                'message' => $googleOnly ? 'Please sign in again, then deactivate within a few minutes.' : 'The password is not correct.',
                'code' => $googleOnly ? 'RECENT_LOGIN_REQUIRED' : 'INVALID_PASSWORD',
                'errors' => ['password' => [$googleOnly ? 'Recent sign-in required.' : 'The password is not correct.']],
            ], 422);
        }

        $user->tokens()->delete();
        $user->forceFill(['status' => 'deactivated'])->save();

        return response()->json(['message' => 'Account deactivated']);
    }

    /**
     * Privacy export: JSON attachment of the caller's own data.
     * Independent of deactivation; available to any active account.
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
