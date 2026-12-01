<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps suspended accounts out of the authenticated API (alias "active").
 *
 * Login already refuses a suspended user, but a token issued before the
 * suspension would otherwise stay valid. The body matches AuthController::login
 * exactly so clients handle a single "suspended" shape. The presented token is
 * burned so it cannot be replayed if the account is later reinstated.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $user?->liftExpiredSuspension();

        if ($user && in_array($user->status, ['suspended', 'deactivated'], true)) {
            $token = $user->currentAccessToken();
            if ($token instanceof PersonalAccessToken) {
                $token->delete();
            }

            return $user->status === 'deactivated'
                ? response()->json(['message' => 'Account deactivated', 'code' => 'ACCOUNT_DEACTIVATED'], 403)
                : response()->json(['message' => 'Account suspended', 'code' => 'ACCOUNT_SUSPENDED'], 403);
        }

        return $next($request);
    }
}
