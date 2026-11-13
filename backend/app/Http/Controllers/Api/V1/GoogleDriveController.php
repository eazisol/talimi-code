<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\GoogleApiException;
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
            // The Google account that granted access, never the Talimi login email.
            'email' => $connected ? $user->google_email : null,
        ]);
    }

    /**
     * Browse the signed-in user's own Drive. `paged=1` returns the files together
     * with the next page token as `{data: {files, next_page_token}}`; without it the
     * response stays the plain `{data: [...]}` list the first version served.
     */
    public function files(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $this->google->hasDriveAccess($user)) {
            return response()->json([
                'message' => 'Google Drive is not connected',
                'code' => 'GOOGLE_DRIVE_NOT_CONNECTED',
            ], 409);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'folder_id' => ['nullable', 'string', 'max:120'],
            'page_token' => ['nullable', 'string', 'max:2048'],
            'paged' => ['nullable', 'boolean'],
        ]);

        try {
            $page = $this->google->listFilesPage(
                $user,
                $validated['search'] ?? null,
                $validated['folder_id'] ?? null,
                50,
                $validated['page_token'] ?? null,
            );
        } catch (GoogleApiException $e) {
            if ($e->shouldReport()) {
                report($e);
            }

            // A rejected request (bad folder id or page token) is the caller's input,
            // not a server fault; the upstream body is never echoed back.
            $status = $e->reason === GoogleApiException::FAILED ? 422 : $e->status();

            $response = response()->json([
                'message' => $e->reason === GoogleApiException::FAILED
                    ? 'Google Drive could not list that folder.'
                    : str_replace('Google Calendar', 'Google Drive', $e->getMessage()),
                'code' => $e->code('GOOGLE_DRIVE'),
            ], $status);

            return $e->retryAfter ? $response->header('Retry-After', (string) $e->retryAfter) : $response;
        }

        return response()->json($request->boolean('paged')
            ? ['data' => ['files' => $page['files'], 'next_page_token' => $page['next_page_token']]]
            : ['data' => $page['files'], 'next_page_token' => $page['next_page_token']]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $this->google->revoke($request->user());

        return response()->json(['message' => 'Google Drive disconnected']);
    }
}
