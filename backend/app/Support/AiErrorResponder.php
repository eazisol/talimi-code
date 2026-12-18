<?php

namespace App\Support;

use App\Exceptions\AiNotConfiguredException;
use App\Exceptions\AiProviderUnavailableException;
use App\Exceptions\AiQuotaExhaustedException;
use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * One mapping from AI provider failures to the JSON the interactive endpoints (Ask AI,
 * quiz, glossary, assistant) return. Three distinct outcomes, never provider text:
 *   daily quota   -> 429 AI_QUOTA_EXHAUSTED
 *   rate limit    -> 429 AI_RATE_LIMITED
 *   unavailable / network / anything else -> 502 AI_GENERATION_FAILED
 */
final class AiErrorResponder
{
    public const QUOTA_MESSAGE = 'AI daily quota reached. Please try again later.';

    /** @var array<string, array{busy: string, failed: string}> */
    private const MESSAGES = [
        'assistant' => [
            'busy' => 'The assistant is busy right now. Please try again in a moment.',
            'failed' => 'The assistant could not answer. Please try again.',
        ],
        'quiz' => [
            'busy' => 'The question generator is busy right now. Please try again in a moment.',
            'failed' => 'Questions could not be generated. Please try again.',
        ],
        'glossary' => [
            'busy' => 'The glossary generator is busy right now. Please try again in a moment.',
            'failed' => 'The glossary could not be generated. Please try again.',
        ],
    ];

    /** Sanitized, aggregated record for Admin > Integrations > errors. Never breaks the response. */
    private static function record(Throwable $e, string $kind): void
    {
        try {
            $category = match (true) {
                $e instanceof AiNotConfiguredException => 'INVALID_CONFIGURATION',
                $e instanceof AiQuotaExhaustedException => 'QUOTA_EXCEEDED',
                $e instanceof AiProviderUnavailableException => 'PROVIDER_UNAVAILABLE',
                $e instanceof AiRateLimitedException => 'RATE_LIMITED',
                $e instanceof ConnectionException => 'NETWORK_ERROR',
                default => 'UNKNOWN_ERROR',
            };
            $provider = strtolower((string) config('services.summary_model', 'gemini')) === 'openai' ? 'openai' : 'gemini';
            app(\App\Integrations\Services\IntegrationErrors::class)->record($provider, $kind, $category, $e->getMessage());
        } catch (Throwable) {
            // the error log must never turn a handled provider failure into a crash
        }
    }

    /** @param  'assistant'|'quiz'|'glossary'  $kind */
    public static function respond(Throwable $e, string $kind): JsonResponse
    {
        $messages = self::MESSAGES[$kind];
        self::record($e, $kind);

        if ($e instanceof AiNotConfiguredException) {
            return response()->json([
                'message' => AiNotConfiguredException::USER_MESSAGE,
                'code' => AiNotConfiguredException::CODE,
            ], 503);
        }

        if ($e instanceof AiQuotaExhaustedException) {
            return response()->json(['message' => self::QUOTA_MESSAGE, 'code' => AiQuotaExhaustedException::CODE], 429);
        }

        // The specific outage class must be checked before its parent.
        if ($e instanceof AiRateLimitedException && ! $e instanceof AiProviderUnavailableException) {
            return response()->json(['message' => $messages['busy'], 'code' => 'AI_RATE_LIMITED'], 429);
        }

        // AiProviderUnavailableException, ConnectionException (network/timeout) and any other failure.
        return response()->json(['message' => $messages['failed'], 'code' => 'AI_GENERATION_FAILED'], 502);
    }

    public static function handles(Throwable $e): bool
    {
        return $e instanceof AiRequestFailedException || $e instanceof ConnectionException || $e instanceof AiNotConfiguredException;
    }
}
