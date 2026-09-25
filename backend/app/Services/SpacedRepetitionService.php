<?php

namespace App\Services;

use App\Models\Flashcard;
use Carbon\CarbonImmutable;

/**
 * SM-2 spaced repetition scheduling.
 * Grade scale: 0 = again, 3 = hard, 4 = good, 5 = easy.
 */
class SpacedRepetitionService
{
    public function review(Flashcard $card, int $grade): Flashcard
    {
        $grade = max(0, min(5, $grade));
        $ease = (float) ($card->ease_factor ?? 2.5);
        $reps = (int) ($card->repetitions ?? 0);
        $interval = (int) ($card->interval_days ?? 0);

        if ($grade < 3) {
            $reps = 0;
            $interval = 0; // due again today
            $card->lapses = (int) $card->lapses + 1;
        } else {
            $reps++;
            $interval = match (true) {
                $reps === 1 => 1,
                $reps === 2 => 6,
                default => max(1, (int) round($interval * $ease)),
            };
        }

        $ease = max(1.3, $ease + (0.1 - (5 - $grade) * (0.08 + (5 - $grade) * 0.02)));

        $card->fill([
            'repetitions' => $reps,
            'interval_days' => $interval,
            'ease_factor' => round($ease, 2),
            'due_at' => CarbonImmutable::now()->addDays($interval),
            'last_reviewed_at' => CarbonImmutable::now(),
        ])->save();

        return $card;
    }
}
