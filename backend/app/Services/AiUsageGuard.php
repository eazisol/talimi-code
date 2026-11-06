<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * Optional per-user cost control for interactive AI calls (Ask AI, quiz,
 * glossary, assistant). Off by default (daily_interactive_calls = 0), so it
 * changes nothing until the client approves a number.
 */
class AiUsageGuard
{
    public static function dailyLimit(): int
    {
        return max(0, (int) config('services.ai_limits.daily_interactive_calls', 0));
    }

    /**
     * Counts one interactive AI call for the user and reports whether it is within today's cap.
     */
    public static function allow(User $user): bool
    {
        $limit = self::dailyLimit();

        if ($limit === 0) {
            return true;
        }

        $key = 'ai-daily:'.$user->id.':'.now()->format('Y-m-d');

        Cache::add($key, 0, now()->endOfDay());
        $used = Cache::increment($key);

        return $used <= $limit;
    }

    public static function limitedResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'You have reached today\'s AI limit. Please try again tomorrow.',
            'code' => 'AI_DAILY_LIMIT',
        ], 429);
    }
}
