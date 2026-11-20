<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentDirectoryController extends Controller
{
    /** Peer directory for the community page: active students only, safe fields only. */
    public function index(Request $request): JsonResponse
    {
        // Student peers only: a provider (mentor) sees their OWN students through
        // /mentor/students, never the global student directory.
        abort_unless(in_array($request->user()?->role, ['student', 'admin'], true), 403, 'Students only.');

        $query = User::query()
            ->with(['college', 'major'])
            ->where('role', 'student')
            ->where('status', 'active');

        if ($q = trim((string) $request->query('q'))) {
            $query->where(fn ($u) => $u->where('name', 'like', "%{$q}%"));
        }

        $students = $query->latest('id')->limit(min(60, (int) $request->query('limit', 24)))->get();

        return response()->json([
            'data' => $students->map(function (User $u) {
                $initials = collect(preg_split('/\s+/', trim((string) $u->name)))
                    ->filter()->take(2)->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))->implode('');

                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'initials' => $initials ?: 'S',
                    'university' => $u->college?->name,
                    'field' => $u->major?->name,
                    'study_year' => $u->study_year,
                    'country' => $u->country,
                ];
            })->values(),
        ]);
    }
}
