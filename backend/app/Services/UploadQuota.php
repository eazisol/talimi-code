<?php

namespace App\Services;

use App\Models\Lecture;
use App\Models\LectureQuotaSlot;
use App\Models\UsageCounter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * How many recordings a student may upload, and when the allowance renews.
 *
 * Free plan (client decision 2026-11-27): at most 3 lectures per WEEK (`uploads_per_week`) and at most 120 minutes per lecture
 * (`max_lecture_minutes`, checked by LectureIntake). There is no shared minutes balance.
 *
 * Other plans keep their existing MONTHLY upload counter (`uploads_per_month`, -1 = unlimited): their behaviour is unchanged.
 *
 * Weekly reservations are rows in `lecture_quota_slots` with UNIQUE (user, week, slot): the database itself refuses a second
 * holder of the same slot, so concurrent uploads cannot exceed the limit. A lecture holds at most one slot, so retrying,
 * re-processing or recovering the same lecture never costs another upload; deleting or archiving a lecture does not refund it.
 *
 * The week is Sunday 00:00 to Saturday 23:59:59 in the application calendar timezone (Asia/Jerusalem by default), the same week the
 * calendar page shows. Both are configurable (services.lectures.week_starts_on / quota_timezone). This boundary is a PROPOSAL the
 * client has not explicitly confirmed.
 *
 * Not decided by the client, so NOT invented here: a lecture whose processing fails still holds its slot (the upload was accepted);
 * unused allowance does not carry over; PDF/text/WhatsApp-generated lectures are not counted (as before this change).
 */
class UploadQuota
{
    public const MODE_WEEKLY = 'weekly';

    public const MODE_MONTHLY = 'monthly';

    public function timezone(): string
    {
        return (string) (config('services.lectures.quota_timezone') ?: config('app.calendar_timezone', 'Asia/Jerusalem'));
    }

    /** First instant of the week that contains $now, in the quota timezone. */
    public function weekStart(?CarbonImmutable $now = null): CarbonImmutable
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone($this->timezone())->startOfDay();
        $startDay = $this->weekStartsOnDayOfWeek();

        return $now->subDays(($now->dayOfWeek - $startDay + 7) % 7);
    }

    public function weekRenewsAt(?CarbonImmutable $now = null): CarbonImmutable
    {
        return $this->weekStart($now)->addDays(7);
    }

    private function weekStartsOnDayOfWeek(): int
    {
        $names = ['sunday' => 0, 'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6];

        return $names[strtolower((string) config('services.lectures.week_starts_on', 'sunday'))] ?? 0;
    }

    /** Weekly limit for the user's plan, or null when the plan is not on the weekly policy. -1 = unlimited. */
    public function weeklyLimit(User $user): ?int
    {
        $plan = $user->currentPlan();
        $configured = $plan?->features['uploads_per_week'] ?? null;
        if (is_numeric($configured)) {
            return (int) $configured;
        }

        return ($plan?->code ?? 'free') === 'free' ? (int) config('services.lectures.free_uploads_per_week', 3) : null;
    }

    public function weeklyUsed(User $user, ?CarbonImmutable $now = null): int
    {
        return (int) LectureQuotaSlot::where('user_id', $user->id)
            ->whereDate('week_start', $this->weekStart($now)->toDateString())
            ->count();
    }

    /** Everything the UI needs: limit, used, remaining, when it renews and the per-lecture cap. */
    public function summary(User $user, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $plan = $user->currentPlan();
        $maxMinutes = $plan?->features['max_lecture_minutes'] ?? (($plan?->code ?? 'free') === 'free' ? (int) config('services.lectures.free_max_lecture_minutes', LectureIntake::FREE_PLAN_MAX_MINUTES) : -1);
        $maxMinutes = is_numeric($maxMinutes) && (int) $maxMinutes >= 0 ? (int) $maxMinutes : null;
        $weekly = $this->weeklyLimit($user);

        if ($weekly !== null) {
            $used = $this->weeklyUsed($user, $now);

            return [
                'mode' => self::MODE_WEEKLY,
                'uploads_used' => $used,
                'uploads_limit' => $weekly,
                'remaining' => $weekly < 0 ? PHP_INT_MAX : max(0, $weekly - $used),
                'period_start' => $this->weekStart($now)->toIso8601String(),
                'renews_at' => $weekly < 0 ? null : $this->weekRenewsAt($now)->toIso8601String(),
                'timezone' => $this->timezone(),
                'max_lecture_minutes' => $maxMinutes,
            ];
        }

        $tz = $this->timezone();
        $counter = $user->usageCounters()->firstOrCreate(['period' => $now->format('Y-m')], ['uploads_used' => 0]);
        $limit = (int) ($plan?->features['uploads_per_month'] ?? 3);

        return [
            'mode' => self::MODE_MONTHLY,
            'uploads_used' => (int) $counter->uploads_used,
            'uploads_limit' => $limit,
            'remaining' => $limit < 0 ? PHP_INT_MAX : max(0, $limit - (int) $counter->uploads_used),
            'period_start' => $now->setTimezone($tz)->startOfMonth()->toIso8601String(),
            'renews_at' => $limit < 0 ? null : $now->setTimezone($tz)->startOfMonth()->addMonth()->toIso8601String(),
            'timezone' => $tz,
            'max_lecture_minutes' => $maxMinutes,
        ];
    }

    public function canUpload(User $user): bool
    {
        return $this->summary($user)['remaining'] > 0;
    }

    /**
     * Claims one allowance for $lecture. Call inside the transaction that creates the lecture: when the allowance is gone the
     * HttpResponseException rolls that transaction back, so no lecture and no slot exist.
     */
    public function reserve(User $user, Lecture $lecture): void
    {
        $weekly = $this->weeklyLimit($user);

        if ($weekly === null) {
            UsageCounter::firstOrCreate(
                ['user_id' => $user->id, 'period' => now()->format('Y-m')],
                ['uploads_used' => 0]
            )->incrementUsage();

            return;
        }

        if ($weekly < 0) {
            return;
        }

        $weekStart = $this->weekStart()->toDateString();

        // The unique (user, week, slot) key decides races: the loser re-counts and is refused when the week is full.
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $used = LectureQuotaSlot::where('user_id', $user->id)->whereDate('week_start', $weekStart)->count();
            if ($used >= $weekly) {
                throw $this->exceeded($user);
            }

            try {
                DB::transaction(fn () => LectureQuotaSlot::create([
                    'user_id' => $user->id,
                    'week_start' => $weekStart,
                    'slot' => $used + 1,
                    'lecture_id' => $lecture->id,
                ]));

                return;
            } catch (UniqueConstraintViolationException) {
                // Another upload took this slot a moment ago (or this lecture already holds one): look again.
                if (LectureQuotaSlot::where('lecture_id', $lecture->id)->exists()) {
                    return;
                }
            }
        }

        throw $this->exceeded($user);
    }

    /** Admin "reset usage": gives the current period's allowance back. Returns how much had been used. */
    public function reset(User $user): int
    {
        if ($this->weeklyLimit($user) !== null) {
            $used = $this->weeklyUsed($user);
            LectureQuotaSlot::where('user_id', $user->id)->whereDate('week_start', $this->weekStart()->toDateString())->delete();

            return $used;
        }

        $counter = $user->usageCounters()->firstOrCreate(['period' => now()->format('Y-m')], ['uploads_used' => 0]);
        $previous = (int) $counter->uploads_used;
        $counter->update(['uploads_used' => 0]);

        return $previous;
    }

    public function exceeded(User $user): HttpResponseException
    {
        $usage = $this->summary($user);
        $renews = $usage['renews_at'] ? CarbonImmutable::parse($usage['renews_at'])->setTimezone($this->timezone())->format('Y-m-d') : null;

        $message = $usage['mode'] === self::MODE_WEEKLY
            ? sprintf('You have used your %d lectures for this week. Your allowance renews on %s.', $usage['uploads_limit'], $renews)
            : 'Upload limit exceeded';

        return new HttpResponseException(response()->json([
            'message' => $message,
            'code' => 'QUOTA_EXCEEDED',
            'usage' => $usage,
            'renews_at' => $usage['renews_at'],
        ], 403));
    }
}
