<?php

namespace App\Services;

use App\Models\StudyActivity;
use App\Models\User;
use App\Models\WeeklyGoal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Tracks how much a student studied on each day. Everything the dashboard
 * shows about progress (streak, week strip, weekly-goal minutes) is derived
 * from these daily rows.
 */
class StudyActivityService
{
    /** Credit for grading one flashcard. */
    public const CARD_REVIEW_SECONDS = 30;

    /** Credit for answering one quiz question. */
    public const QUIZ_QUESTION_SECONDS = 60;

    /** Floor for a lecture whose duration is unknown. */
    public const MIN_LECTURE_SECONDS = 60;

    public function record(User|int $user, int $seconds, ?CarbonImmutable $at = null): void
    {
        $userId = $user instanceof User ? $user->id : $user;
        $date = ($at ?? WeeklyGoal::localNow())->toDateString();
        $seconds = max(0, $seconds);

        // Upsert so concurrent reviews never race on the unique (user, day) key.
        DB::transaction(function () use ($userId, $date, $seconds) {
            $row = StudyActivity::query()
                ->where('user_id', $userId)
                ->where('activity_date', $date)
                ->lockForUpdate()
                ->first();

            if ($row) {
                $row->increment('seconds', $seconds, ['events' => $row->events + 1]);

                return;
            }

            StudyActivity::create([
                'user_id' => $userId,
                'activity_date' => $date,
                'seconds' => $seconds,
                'events' => 1,
            ]);
        });
    }

    /**
     * Consecutive days with activity, counted back from today. A quiet day so
     * far today does not break a streak that ran through yesterday.
     */
    public function streak(User $user): int
    {
        $dates = $user->studyActivities()
            ->orderByDesc('activity_date')
            ->limit(400)
            ->pluck('activity_date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())
            ->unique()
            ->values();

        if ($dates->isEmpty()) {
            return 0;
        }

        $cursor = WeeklyGoal::localNow()->startOfDay();
        if ($dates->first() !== $cursor->toDateString()) {
            $cursor = $cursor->subDay();
            if ($dates->first() !== $cursor->toDateString()) {
                return 0;
            }
        }

        $streak = 0;
        foreach ($dates as $date) {
            if ($date !== $cursor->toDateString()) {
                break;
            }
            $streak++;
            $cursor = $cursor->subDay();
        }

        return $streak;
    }

    /**
     * The streak in full: how long it is now, the longest it has ever been, and
     * the last day anything was studied.
     *
     * @return array{current: int, longest: int, last_active_date: ?string}
     */
    public function streakStats(User $user): array
    {
        $dates = $user->studyActivities()
            ->orderByDesc('activity_date')
            ->limit(400)
            ->pluck('activity_date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())
            ->unique()
            ->values();

        if ($dates->isEmpty()) {
            return ['current' => 0, 'longest' => 0, 'last_active_date' => null];
        }

        // Longest run of consecutive days anywhere in the history.
        $longest = 1;
        $run = 1;
        for ($i = 1; $i < $dates->count(); $i++) {
            $previous = CarbonImmutable::parse($dates[$i - 1]);
            $run = $previous->subDay()->toDateString() === $dates[$i] ? $run + 1 : 1;
            $longest = max($longest, $run);
        }

        $current = $this->streak($user);

        return [
            'current' => $current,
            'longest' => max($longest, $current),
            'last_active_date' => $dates->first(),
        ];
    }

    /**
     * The seven days of the current week (first day set by services.lectures.week_starts_on).
     *
     * @return array<int, array{label: string, date: string, done: bool}>
     */
    public function weekDays(User $user): array
    {
        $start = WeeklyGoal::weekStart();
        $end = $start->addDays(6);

        $done = $user->studyActivities()
            ->whereBetween('activity_date', [$start->toDateString(), $end->toDateString()])
            ->where('seconds', '>', 0)
            ->pluck('activity_date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())
            ->all();

        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $day = $start->addDays($i);
            $days[] = [
                'label' => $day->format('D'),
                'date' => $day->toDateString(),
                'done' => in_array($day->toDateString(), $done, true),
            ];
        }

        return $days;
    }

    /** Seconds studied since the start of the week. */
    public function weekSeconds(User $user): int
    {
        $start = WeeklyGoal::weekStart();

        return (int) $user->studyActivities()
            ->whereBetween('activity_date', [$start->toDateString(), $start->addDays(6)->toDateString()])
            ->sum('seconds');
    }
}
