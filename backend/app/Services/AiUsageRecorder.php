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

    /**
     * @param array{input?:?int,output?:?int,thought?:?int,total?:?int,audio_seconds?:?int,status?:string,attempt?:int,user_id?:?int} $usage
     * @return int|null id of the ai_requests row (null when recording failed)
     */
    public function record(string $provider, string $model, string $feature, ?Lecture $lecture, int $durationMs, array $usage = []): ?int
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

            // Thinking tokens: reported explicitly, else the part of the reported total that is neither input nor output. Unknown stays null.
            $thought = $usage['thought'] ?? (($input !== null && $output !== null && $total > $input + $output) ? $total - $input - $output : null);

            [$micros, $currency, $costStatus, $rateId] = $status === 'success'
                ? $this->price($provider, $model, $input, $output, $audio, $at, $total)
                : [null, null, 'unknown', null];

            return AiRequest::create([
                'lecture_id' => $lecture?->id, 'user_id' => $usage['user_id'] ?? $lecture?->user_id, 'provider' => $provider, 'model' => $model,
                'feature' => $feature, 'tokens_used' => $total, 'input_tokens' => $input, 'output_tokens' => $output, 'thought_tokens' => $thought,
                'audio_seconds' => $audio, 'duration_ms' => $durationMs, 'status' => $status, 'attempt' => $usage['attempt'] ?? 1,
                'cost_micros' => $micros, 'cost_currency' => $currency, 'cost_status' => $costStatus, 'rate_id' => $rateId, 'created_at' => $at,
            ])->id;
        } catch (Throwable $e) {
            Log::warning('AI usage recording failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Prices one call. Token usage is priced per token; the per-minute (audio_second) rate is the fallback ONLY when no token rate
     * applies, so a call is never charged both ways (no blended + token double counting). A call with no matching rate is Unknown, not 0.
     *
     * @return array{0:?int,1:?string,2:string,3:?int}
     */
    public function price(string $provider, string $model, ?int $input, ?int $output, ?int $audioSeconds, $at, ?int $total = null): array
    {
        // Thinking (reasoning) tokens are not in candidatesTokenCount but Google bills them at the OUTPUT rate. They are the part of the
        // reported total that is neither input nor output; without this a thinking model is under-priced (measured 2026-12-08: up to 3x).
        if ($input !== null && $output !== null && $total !== null) {
            $output += max(0, $total - $input - $output);
        }

        $priceParts = function (array $parts) use ($provider, $model, $at): ?array {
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
                    return ['mixed' => true]; // mixed currencies cannot be summed without an FX rate we do not have
                }
                $micros += $quantity * $rate->price_micros_per_million; // divided by 1,000,000 once, below
                $currency = $rate->currency;
                $status = $status === null || $rate->status === 'estimated' ? $rate->status : $status;
                $rateId ??= $rate->id;
                $priced = true;
            }

            return $priced ? ['micros' => $micros, 'currency' => $currency, 'status' => $status, 'rate_id' => $rateId] : null;
        };

        $tokens = $priceParts(['input_token' => $input, 'output_token' => $output]);
        $fallback = $tokens === null ? $priceParts(['audio_second' => $audioSeconds]) : null;
        $request = $priceParts(['request' => 1]);

        $unknown = [null, null, 'unknown', null];

        if (($tokens['mixed'] ?? false) || ($fallback['mixed'] ?? false)) {
            return $unknown;
        }

        $main = $tokens ?? $fallback;

        if ($main === null) {
            return $request === null || isset($request['mixed']) ? $unknown : [intdiv(2 * $request['micros'] + 1_000_000, 2_000_000), $request['currency'], $request['status'], $request['rate_id']];
        }

        $micros = $main['micros'];
        $status = $main['status'];

        if ($request !== null && ! isset($request['mixed'])) {
            if ($request['currency'] !== $main['currency']) {
                return $unknown;
            }
            $micros += $request['micros'];
            $status = $request['status'] === 'estimated' ? 'estimated' : $status;
        }

        return [intdiv(2 * $micros + 1_000_000, 2_000_000), $main['currency'], $status, $main['rate_id']];
    }
}
