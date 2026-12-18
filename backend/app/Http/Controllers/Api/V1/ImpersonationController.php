<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\ImpersonationLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Lets an admin sign in as a user to reproduce a support problem.
 *
 * The issued token is short-lived, marked with the admin's id, recorded in
 * impersonation_logs, and barred from credential and billing changes (see
 * BlockDuringImpersonation) so a support session can never become a takeover.
 */
class ImpersonationController extends Controller
{
    /** How long an impersonation session stays valid. */
    private const TOKEN_LIFETIME_MINUTES = 60;

    public function start(Request $request, int $id): JsonResponse
    {
        $admin = $request->user();
        abort_unless($admin?->role === 'admin', 403, 'Admin access required.');

        // An impersonation token already in hand must never mint another one.
        abort_if($admin->isImpersonated(), 403, 'You are already impersonating someone.');

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        $target = User::findOrFail($id);

        abort_if($target->id === $admin->id, 422, 'You are already signed in as yourself.');

        // Impersonating another admin would let any admin escalate into every
        // other admin's account, so the whole role is off limits.
        abort_if($target->role === 'admin', 403, 'Administrators cannot be impersonated.');
        abort_if($target->status === 'suspended', 422, 'This account is suspended.');
        abort_if($target->status === 'deactivated', 422, 'This account is deactivated.');

        $log = ImpersonationLog::create([
            'admin_id' => $admin->id,
            'user_id' => $target->id,
            'reason' => $data['reason'] ?? null,
            'ip' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 512),
            'started_at' => now(),
        ]);

        app(\App\Services\NotificationService::class)->supportAccessStarted($target, $data['reason'] ?? null);

        Log::warning('Admin started impersonating a user', [
            'admin_id' => $admin->id,
            'user_id' => $target->id,
            'log_id' => $log->id,
            'ip' => $request->ip(),
        ]);

        $token = $target->createToken(
            'impersonation',
            ['*', User::IMPERSONATION_ABILITY.$admin->id],
            now()->addMinutes(self::TOKEN_LIFETIME_MINUTES),
        )->plainTextToken;

        return response()->json([
            'message' => 'Impersonation started',
            'token' => $token,
            'user' => new UserResource($target),
            'impersonation' => [
                'id' => $log->id,
                'by' => ['id' => $admin->id, 'name' => $admin->name],
                'expires_in_minutes' => self::TOKEN_LIFETIME_MINUTES,
            ],
        ]);
    }

    /** Ends the session and hands the admin a fresh token for their own account. */
    public function stop(Request $request): JsonResponse
    {
        $user = $request->user();
        $adminId = $user?->impersonatorId();

        abort_if($adminId === null, 400, 'This session is not an impersonation.');

        // The admin may have been demoted or suspended mid-session; never hand
        // back a token for an account that could no longer log in normally.
        $admin = User::find($adminId);
        abort_if(
            ! $admin || $admin->role !== 'admin' || $admin->status === 'suspended',
            403,
            'The original admin account is no longer available. Please sign in again.',
        );

        ImpersonationLog::where('admin_id', $adminId)
            ->where('user_id', $user->id)
            ->whereNull('ended_at')
            ->latest('id')
            ->first()?->update(['ended_at' => now()]);

        // Burn the impersonation token before issuing the admin's own.
        $user->currentAccessToken()->delete();

        Log::info('Admin stopped impersonating a user', [
            'admin_id' => $adminId,
            'user_id' => $user->id,
        ]);

        return response()->json([
            'message' => 'Impersonation ended',
            'token' => $admin->createToken('auth_token')->plainTextToken,
            'user' => new UserResource($admin),
        ]);
    }

    /** Audit trail for the admin dashboard. */
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()?->role === 'admin', 403, 'Admin access required.');

        $logs = ImpersonationLog::with(['admin:id,name,email', 'user:id,name,email'])
            ->latest('id')
            ->limit(200)
            ->get()
            ->map(fn (ImpersonationLog $l) => [
                'id' => $l->id,
                'admin' => $l->admin?->name,
                'user' => $l->user?->name,
                'user_email' => $l->user?->email,
                'reason' => $l->reason,
                'ip' => $l->ip,
                'started_at' => $l->started_at?->toIso8601String(),
                'ended_at' => $l->ended_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $logs]);
    }
}
