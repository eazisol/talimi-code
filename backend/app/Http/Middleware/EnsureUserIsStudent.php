<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-level guard for the learning endpoints (alias "student"): lectures, summaries, books,
 * courses, study tools, planner, dashboard and Drive import belong to students only.
 *
 * Mentors and admins have their own areas, so they get a 403 here instead of reaching another
 * role's data or features. An admin who impersonates a student carries that student's token, so
 * the role seen here is the student's and the request passes.
 */
class EnsureUserIsStudent
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // A missing role is the column default (student); only a mentor or admin is turned away.
        if (! $user || ! in_array($user->role ?? 'student', ['student'], true)) {
            return response()->json(['message' => 'This feature is available to student accounts only.'], 403);
        }

        return $next($request);
    }
}
