<?php

namespace App\Services;

use App\Models\AssistantRecommendationPreference;
use App\Models\MentorAvailability;
use App\Models\MentorProfile;
use App\Models\StudentAssignment;
use App\Models\StudentExam;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Proactive assistant: objective workload analysis, a deterministic adaptive study plan and real-provider recommendations.
 *
 * Rules (non-negotiable):
 *  - Only the student's OWN authorized data is read (exams, assignments), and only after personal-context consent.
 *  - "Busy period" is a pure count of deadlines; nothing here infers or diagnoses a mental-health condition.
 *  - Wellbeing tips and provider suggestions need the separate wellbeing consent.
 *  - Providers come from real, publicly visible marketplace records. Nothing is invented; no student data is passed to any provider.
 *  - Suggestion types the student dismissed recently are suppressed (feedback loop).
 */
class AssistantInsights
{
    public const HORIZON_DAYS = 14;

    public const BUSY_EXAMS_7D = 2;

    public const BUSY_ITEMS_7D = 5;

    public const SUPPRESS_DAYS = 14;

    public function forStudent(User $user, bool $personalContext, bool $wellbeing, array $filters = [], ?AssistantRecommendationPreference $saved = null): array
    {
        if (! $personalContext) {
            return ['consent_required' => true, 'workload' => null, 'study_plan' => [], 'time_management' => [], 'suggestions' => [], 'providers' => []];
        }

        $now = Carbon::now();
        $end = $now->copy()->addDays((int) config('platform.assistant.horizon_days', self::HORIZON_DAYS));
        $exams = StudentExam::where('user_id', $user->id)->whereBetween('exam_at', [$now, $end])->orderBy('exam_at')->get();
        $tasks = StudentAssignment::where('user_id', $user->id)->where('status', '!=', 'done')->whereNotNull('due_at')
            ->whereBetween('due_at', [$now, $end])->orderBy('due_at')->get();

        $week = $now->copy()->addDays(7);
        $exams7 = $exams->filter(fn ($e) => $e->exam_at <= $week)->count();
        $items7 = $exams7 + $tasks->filter(fn ($t) => $t->due_at <= $week)->count();
        $busy = $exams7 >= self::BUSY_EXAMS_7D || $items7 >= self::BUSY_ITEMS_7D;

        $workload = [
            'horizon_days' => (int) config('platform.assistant.horizon_days', self::HORIZON_DAYS),
            'exams_next_14_days' => $exams->count(),
            'tasks_due_next_14_days' => $tasks->count(),
            'exams_next_7_days' => $exams7,
            'items_due_next_7_days' => $items7,
            'busy_period' => $busy,
        ];

        $plan = $this->plan($exams, $tasks, $now);
        $timeManagement = $this->timeManagement($plan);
        $suppressed = $this->suppressed($user, $saved);

        $suggestions = [];
        $remindersOff = $saved?->reminder_frequency === 'off';
        if (! $remindersOff && ! empty($plan) && ! in_array('study_plan', $suppressed, true)) {
            $suggestions[] = ['type' => 'study_plan', 'text_key' => 'study_plan', 'data' => ['items' => count($plan)]];
        }
        if ($wellbeing && $busy && ! $remindersOff) {
            if (! in_array('break', $suppressed, true)) {
                $suggestions[] = ['type' => 'break', 'text_key' => 'break_reminder', 'data' => ['every_minutes' => 50, 'break_minutes' => 10]];
            }
            if (! in_array('wellbeing_tips', $suppressed, true)) {
                $suggestions[] = ['type' => 'wellbeing_tips', 'text_key' => 'general_tips', 'data' => ['tips' => ['breathing', 'short_walk', 'sleep', 'water']]];
            }
        }

        // Request filters win over the student's saved preferences. A student who opted out of recommendations gets none.
        $merged = [
            'expertise' => $filters['expertise'] ?? $saved?->expertise,
            'language' => $filters['language'] ?? $saved?->language,
            'available_only' => $filters['available_only'] ?? (bool) $saved?->available_only,
            'max_price_cents' => $saved?->max_price_cents,
            'gender_preference' => $saved?->gender_preference,
        ];
        $providers = [];
        $optedOut = $saved !== null && (! $saved->enabled || $saved->recommendation_frequency === 'off');
        if ($wellbeing && ! $optedOut && ! in_array('provider', $suppressed, true) && ! empty($merged['expertise'])) {
            $providers = $this->providers($merged);
        }

        return [
            'consent_required' => false,
            'wellbeing_consent' => $wellbeing,
            'recommendations_opted_out' => $optedOut,
            'workload' => $workload,
            'study_plan' => $plan,
            'time_management' => $timeManagement,
            'suggestions' => $suggestions,
            'providers' => $providers,
        ];
    }

    /** Rule-based, explainable time-management advice derived only from the student's own plan. */
    private function timeManagement(array $plan): array
    {
        if ($plan === []) {
            return [];
        }
        $tips = [['key' => 'start_with', 'data' => ['title' => $plan[0]['title'], 'days_left' => $plan[0]['days_left']]]];
        $daily = array_sum(array_column(array_filter($plan, fn ($p) => $p['days_left'] <= 7), 'suggested_minutes_per_day'));
        $tips[] = ['key' => 'daily_total', 'data' => ['minutes' => $daily]];
        if ($daily > 300) {
            $tips[] = ['key' => 'overload', 'data' => ['minutes' => $daily]]; // more than 5 h/day suggested: consider moving lower-priority tasks
        }
        if (count($plan) >= 3) {
            $tips[] = ['key' => 'block_sessions', 'data' => ['minutes' => 50]];
        }

        return $tips;
    }

    /** Nearest deadline first; more suggested minutes the closer the deadline. Deterministic and explainable. */
    private function plan($exams, $tasks, Carbon $now): array
    {
        $items = [];
        foreach ($exams as $e) {
            $items[] = ['kind' => 'exam', 'id' => $e->id, 'title' => $e->title, 'at' => $e->exam_at, 'weight' => 3];
        }
        foreach ($tasks as $t) {
            $items[] = ['kind' => 'task', 'id' => $t->id, 'title' => $t->title, 'at' => $t->due_at, 'weight' => 1];
        }
        usort($items, fn ($a, $b) => $a['at'] <=> $b['at']);

        return array_map(function ($i) use ($now) {
            $days = max(1, (int) ceil($now->floatDiffInDays($i['at'])));
            $minutesPerDay = (int) min(180, max(20, round(($i['weight'] * 120) / $days)));

            return [
                'kind' => $i['kind'], 'id' => $i['id'], 'title' => $i['title'],
                'due_at' => $i['at']->toIso8601String(), 'days_left' => $days, 'suggested_minutes_per_day' => $minutesPerDay,
            ];
        }, array_slice($items, 0, 10));
    }

    /**
     * Card types not to show right now. With no frequency chosen the old rule applies (a dismissed card is paused for 14 days).
     * With a frequency (daily/weekly/monthly) a card is paused for that period after the student responded to it either way.
     */
    private function suppressed(User $user, ?AssistantRecommendationPreference $saved = null): array
    {
        $windows = ['daily' => 1, 'weekly' => 7, 'monthly' => 30];
        $perType = [
            'study_plan' => $saved?->reminder_frequency, 'break' => $saved?->reminder_frequency, 'wellbeing_tips' => $saved?->reminder_frequency,
            'provider' => $saved?->recommendation_frequency,
        ];
        $out = [];
        foreach ($perType as $type => $frequency) {
            $q = DB::table('assistant_suggestion_feedback')->where('user_id', $user->id)->where('suggestion_type', $type);
            if (isset($windows[$frequency])) {
                $hit = $q->where('created_at', '>=', Carbon::now()->subDays($windows[$frequency]))->exists();
            } else {
                $hit = $q->where('action', 'dismissed')->where('created_at', '>=', Carbon::now()->subDays((int) config('platform.assistant.dismissed_suppress_days', self::SUPPRESS_DAYS)))->exists();
            }
            if ($hit) {
                $out[] = $type;
            }
        }

        return $out;
    }

    /** Real, publicly visible providers matching the student's stated expertise/language, best rated first. */
    private function providers(array $f): array
    {
        $needle = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_strtolower((string) $f['expertise'])).'%';
        $q = MentorProfile::query()->publiclyVisible()->with('user:id,name')
            ->where(fn ($w) => $w->whereRaw('lower(profession) like ?', [$needle])->orWhereRaw('lower(field) like ?', [$needle])
                ->orWhereRaw('lower(coalesce(bio, \'\')) like ?', [$needle]));

        $rows = $q->orderByDesc('rating_avg')->orderByDesc('rating_count')->limit(30)->get();
        if (! empty($f['language'])) {
            $lang = mb_strtolower((string) $f['language']);
            $rows = $rows->filter(fn ($p) => collect($p->languages ?? [])->contains(fn ($l) => mb_strtolower((string) $l) === $lang));
        }
        if (config('assistant_matching.sensitive_filters_enabled', false) && ! empty($f['gender_preference'])) {
            // Only when the STUDENT asked, the provider supplied the detail voluntarily AND gave a specific consent that is still in force.
            // Never inferred; a provider without consent is simply not matched by this request. Nothing sensitive leaves this filter.
            $rows = $rows->filter(fn ($p) => $p->gender_consent_at !== null && $p->gender === $f['gender_preference']);
        }
        if (! empty($f['max_price_cents'])) {
            // Only providers whose cheapest offered session fits the budget; a provider with no price set is not "free", so excluded.
            $rows = $rows->filter(function ($p) use ($f) {
                $prices = array_filter([$p->chat_price_cents, $p->zoom_price_cents], fn ($x) => $x !== null);

                return $prices !== [] && min($prices) <= $f['max_price_cents'];
            });
        }
        $withSlots = MentorAvailability::whereIn('mentor_profile_id', $rows->pluck('id'))->distinct()->pluck('mentor_profile_id')->all();
        if (! empty($f['available_only'])) {
            $rows = $rows->filter(fn ($p) => in_array($p->id, $withSlots, true));
        }

        return $rows->take(5)->values()->map(fn ($p) => [
            'slug' => $p->slug,
            'name' => $p->user?->name,
            'profession' => $p->profession,
            'field' => $p->field,
            'languages' => $p->languages ?? [],
            'rating_avg' => (float) $p->rating_avg,
            'rating_count' => (int) $p->rating_count,
            'chat_price_cents' => $p->chat_price_cents,
            'zoom_price_cents' => $p->zoom_price_cents,
            'has_availability' => in_array($p->id, $withSlots, true),
            'book_path' => '/mentors/'.$p->slug, // existing booking flow; the assistant never books on the student's behalf
        ])->all();
    }
}
