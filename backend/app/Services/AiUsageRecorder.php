<?php

namespace App\Services;

use App\Models\AiPricingRate;
use App\Models\AiRequest;
use App\Models\Lecture;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes one ai_requests row per provider call and prices it from the effective-dated rate table.
 * Cost status: calculated (usage x official rate), free_tier / estimated (taken from the rate row's status),
 * unknown (no rate effective at that time: cost stays NULL; nothing is invented or back-filled).
 * Recording must never break lecture processing, so every failure is swallowed and logged.
 */
class AiUsageRecorder
{
    /** @var array{feature?: string, user_id?: int}|null Attribution of the calls made inside {@see self::attributed()}. */
    private static ?array $attribution = null;

    /**
     * Runs $work and labels every AI call it makes with a feature name and an owner (used by features that call a generic AI method,
     * e.g. meeting summaries), so the Admin Expenses dashboard shows the REAL usage and cost under the right feature.
     *
     * @template T
     * @param  array{feature: string, user_id?: int}  $attribution
     * @param  \Closure(): T  $work
     * @return T
     */
    public static function attributed(array $attribution, \Closure $work): mixed
    {
        $previous = self::$attribution;
        self::$attribution = $attribution;
        try {
            return $work();
        } finally {
            self::$attribution = $previous;
        }
    }

    /** @param array{input?:?int,output?:?int,total?:?int,audio_seconds?:?int,status?:string,attempt?:int,user_id?:?int} $usage */
    public function record(string $provider, string $model, string $feature, ?Lecture $lecture, int $durationMs, array $usage = []): void
    {
        try {
            $feature = self::$attribution['feature'] ?? $feature;
            $usage['user_id'] ??= self::$attribution['user_id'] ?? null;
            $input = $usage['input'] ?? null;
            $output = $usage['output'] ?? null;
            $total = (int) ($usage['total'] ?? (($input ?? 0) + ($output ?? 0)));
            $audio = $usage['audio_seconds'] ?? null;
            $status = $usage['status'] ?? 'success';
            $at = now();

            [$micros, $currency, $costStatus, $rateId] = $status === 'success'
                ? $this->price($provider, $model, $input, $output, $audio, $at)
                : [null, null, 'unknown', null];

            AiRequest::create([
                'lecture_id' => $lecture?->id, 'user_id' => $usage['user_id'] ?? $lecture?->user_id, 'provider' => $provider, 'model' => $model,
                'feature' => $feature, 'tokens_used' => $total, 'input_tokens' => $input, 'output_tokens' => $output, 'audio_seconds' => $audio,
                'duration_ms' => $durationMs, 'status' => $status, 'attempt' => $usage['attempt'] ?? 1,
                'cost_micros' => $micros, 'cost_currency' => $currency, 'cost_status' => $costStatus, 'rate_id' => $rateId, 'created_at' => $at,
            ]);
        } catch (Throwable $e) {
            Log::warning('AI usage recording failed', ['error' => $e->getMessage()]);
        }
    }

    /** @return array{0:?int,1:?string,2:string,3:?int} */
    public function price(string $provider, string $model, ?int $input, ?int $output, ?int $audioSeconds, $at): array
    {
        $parts = ['input_token' => $input, 'output_token' => $output, 'audio_second' => $audioSeconds, 'request' => 1];
        $micros = 0;
        $currency = null;
        $status = null;
        $rateId = null;
        $priced = false;

        foreach ($parts as $unit => $quantity) {
            if ($quantity === null) {
                continue;
            }
            $rate = AiPricingRate::where('provider', $provider)->where('model', $model)->where('unit', $unit)
                ->where('effective_from', '<=', $at)->orderByDesc('effective_from')->first();
            if (! $rate) {
                continue;
            }
            if ($currency !== null && $currency !== $rate->currency) {
                return [null, null, 'unknown', null]; // mixed currencies cannot be summed without an FX rate we do not have
            }
            $micros += $quantity * $rate->price_micros_per_million; // divided by 1,000,000 once, below
            $currency = $rate->currency;
            $status = $status === null || $rate->status === 'estimated' ? $rate->status : $status;
            $rateId ??= $rate->id;
            $priced = true;
        }

        return $priced ? [intdiv(2 * $micros + 1_000_000, 2_000_000), $currency, $status, $rateId] : [null, null, 'unknown', null];
    }
}
