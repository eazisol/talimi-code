<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-level guard for the /mentor endpoints (alias "mentor"): provider profile, availability,
 * earnings and student roster belong to mentor accounts only. Students and admins get a 403.
 */
class EnsureUserIsMentor
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->role !== 'mentor') {
            return response()->json(['message' => 'This feature is available to service provider accounts only.'], 403);
        }

        return $next($request);
    }
}
