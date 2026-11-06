<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-level guard for every /admin endpoint (alias "admin").
 *
 * The admin controllers still check the role themselves; this makes the rule
 * hold for any new /admin route even if its controller forgets. The body
 * matches the controllers' abort(403, 'Admin access required.') exactly.
 *
 * An impersonating session carries the impersonated user's token, so its role
 * is that user's and it is refused here, just as the controllers refuse it.
 */
class EnsureUserIsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['message' => 'Admin access required.'], 403);
        }

        return $next($request);
    }
}
