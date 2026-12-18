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

    /** First day of the week containing the given moment; one setting (services.lectures.week_starts_on, Sunday by default) drives quotas, goals and the dashboard strip. */
    public static function weekStart(?CarbonImmutable $at = null): CarbonImmutable
    {
        $names = ['sunday' => 0, 'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6];
        $first = $names[strtolower((string) config('services.lectures.week_starts_on', 'sunday'))] ?? 0;
        $day = ($at ?? self::localNow())->startOfDay();

        return $day->subDays(($day->dayOfWeek - $first + 7) % 7);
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
