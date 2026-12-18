<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * STUDENT-M-2 / M-3: unique @username, live availability check, change limit
 * and EXACT-match lookup. There is deliberately no list/partial search here:
 * a username can only be resolved when typed in full, so this cannot be used
 * to browse students (the directory was removed, see B11 authorization test).
 */
class UsernameController extends Controller
{
    private const PATTERN = '/^[A-Za-z0-9._]{3,30}$/';

    /** @return array{ok:bool, reason:?string} */
    private function validateFormat(string $raw): array
    {
        $u = trim($raw);
        if (! preg_match(self::PATTERN, $u)) {
            return ['ok' => false, 'reason' => 'format'];
        }
        if (str_starts_with($u, '.') || str_ends_with($u, '.') || str_contains($u, '..')) {
            return ['ok' => false, 'reason' => 'format'];
        }
        $lower = Str::lower($u);
        $reserved = array_map('strtolower', (array) config('usernames.reserved', []));
        if (in_array($lower, $reserved, true)) {
            return ['ok' => false, 'reason' => 'reserved'];
        }

        return ['ok' => true, 'reason' => null];
    }

    private function taken(string $lower, ?int $exceptId): bool
    {
        return User::query()
            ->where('username_lower', $lower)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
    }

    public function check(Request $request): JsonResponse
    {
        $raw = (string) $request->query('username', '');
        $v = $this->validateFormat($raw);
        if (! $v['ok']) {
            return response()->json(['available' => false, 'reason' => $v['reason']]);
        }
        $lower = Str::lower(trim($raw));
        if ($this->taken($lower, $request->user()->id)) {
            return response()->json(['available' => false, 'reason' => 'taken']);
        }

        return response()->json(['available' => true, 'reason' => null]);
    }

    public function suggest(Request $request): JsonResponse
    {
        $base = Str::lower(preg_replace('/[^A-Za-z0-9]+/', '', Str::ascii((string) $request->user()->name)) ?: 'user');
        $base = substr($base, 0, 20);
        if (strlen($base) < 3) {
            $base = 'user';
        }
        for ($i = 0; $i < 20; $i++) {
            $candidate = $base.random_int(10, 9999);
            if ($this->validateFormat($candidate)['ok'] && ! $this->taken(Str::lower($candidate), null)) {
                return response()->json(['username' => $candidate]);
            }
        }

        return response()->json(['username' => $base.Str::lower(Str::random(6))]);
    }

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        $raw = trim((string) $request->input('username', ''));
        $v = $this->validateFormat($raw);
        if (! $v['ok']) {
            return response()->json(['message' => 'Invalid username', 'code' => 'USERNAME_'.strtoupper($v['reason'])], 422);
        }
        $lower = Str::lower($raw);

        if ($user->username_lower === $lower) {
            // Same name (possibly a different letter case): allowed, not a "change" of identity.
            $user->forceFill(['username' => $raw])->save();

            return response()->json(['username' => $user->username]);
        }

        $days = (int) config('usernames.change_days', 30);
        if ($user->username_lower !== null && $days > 0 && $user->username_changed_at
            && $user->username_changed_at->gt(now()->subDays($days))) {
            return response()->json([
                'message' => 'Username was changed recently',
                'code' => 'USERNAME_CHANGE_TOO_SOON',
                'retry_after' => $user->username_changed_at->copy()->addDays($days)->toIso8601String(),
            ], 429);
        }

        if ($this->taken($lower, $user->id)) {
            return response()->json(['message' => 'Username is taken', 'code' => 'USERNAME_TAKEN'], 422);
        }

        try {
            $user->forceFill([
                'username' => $raw,
                'username_lower' => $lower,
                'username_changed_at' => now(),
            ])->save();
        } catch (QueryException) {
            // Lost a race with another account: the unique index decides.
            return response()->json(['message' => 'Username is taken', 'code' => 'USERNAME_TAKEN'], 422);
        }

        return response()->json(['username' => $user->username]);
    }

    /** Exact lookup. Only public fields; never email, college, major or anything else. */
    public function lookup(Request $request, string $username): JsonResponse
    {
        $u = User::query()
            ->where('username_lower', Str::lower(trim($username)))
            ->where('status', 'active')
            ->first(['id', 'name', 'username', 'avatar_path']);

        // Users who blocked the searcher never appear (STUDENT-M-3).
        if (! $u || $u->id === $request->user()->id || \App\Models\UserBlock::where('blocker_id', $u->id)->where('blocked_id', $request->user()->id)->exists()) {
            return response()->json(['message' => 'Not found'], 404);
        }

        return response()->json(['data' => [
            'id' => $u->id,
            'display_name' => $u->name,
            'username' => $u->username,
        ]]);
    }
}
