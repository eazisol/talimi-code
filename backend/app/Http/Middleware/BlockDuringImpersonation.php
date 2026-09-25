<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses actions an admin must never take while signed in as someone else:
 * anything that changes credentials, destroys the account, or spends money.
 *
 * Without this, impersonation is a permanent account takeover — an admin could
 * set a new password and log back in as that user whenever they liked.
 */
class BlockDuringImpersonation
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->isImpersonated()) {
            Log::warning('Blocked a restricted action during impersonation', [
                'admin_id' => $user->impersonatorId(),
                'user_id' => $user->id,
                'route' => $request->path(),
            ]);

            return response()->json([
                'message' => 'This action is not available while impersonating a user.',
                'code' => 'IMPERSONATION_FORBIDDEN',
            ], 403);
        }

        return $next($request);
    }
}
