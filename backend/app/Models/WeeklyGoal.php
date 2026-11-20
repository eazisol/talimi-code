<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WeeklyGoal extends Model
{
    public const MIN_MINUTES = 10;

    public const MAX_MINUTES = 60 * 40;

    protected $fillable = ['user_id', 'week_start', 'target_minutes'];

    // week_start is kept as a plain Y-m-d string so lookups by day match exactly.
    protected function casts(): array
    {
        return ['target_minutes' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The day boundaries the student sees (Asia/Jerusalem by default), not UTC. */
    public static function localNow(): CarbonImmutable
    {
        return CarbonImmutable::now()->setTimezone((string) config('app.calendar_timezone', 'Asia/Jerusalem'));
    }

    /** Monday of the week containing the given moment. */
    public static function weekStart(?CarbonImmutable $at = null): CarbonImmutable
    {
        return ($at ?? self::localNow())->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
    }

    /**
     * The target that applies this week: an explicit row for the week, or the
     * most recent one the student set. Null when they never set one.
     */
    public static function currentFor(User $user): ?self
    {
        return $user->weeklyGoals()
            ->where('week_start', '<=', self::weekStart()->toDateString())
            ->orderByDesc('week_start')
            ->first();
    }
}
