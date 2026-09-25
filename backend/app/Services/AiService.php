<?php

namespace App\Services;

use App\Exceptions\AiRequestFailedException;
use App\Models\Lecture;
use App\Services\Contracts\AiSummaryProvider;

/**
 * Facade that routes AI work to the provider configured via
 * SUMMARY_MODEL in .env ("gemini" or "openai").
 */
class AiService
{
    private AiSummaryProvider $summaryProvider;

    private string $driver;

    private GeminiService $gemini;

    private OpenAiService $openAi;

    public function __construct(GeminiService $gemini, OpenAiService $openAi)
    {
        $this->gemini = $gemini;
        $this->openAi = $openAi;

        $this->driver = strtolower((string) config('services.summary_model', 'gemini'));

        $this->summaryProvider = match ($this->driver) {
            'openai' => $openAi,
            default  => $gemini,  // 'gemini' or any unrecognised value falls back to Gemini
        };
    }

    // -------------------------------------------------------------------------
    // Transcription — routed to configured provider
    // -------------------------------------------------------------------------

    public function transcribe(Lecture $lecture): string
    {
        return $this->driver === 'openai'
            ? $this->openAi->transcribe($lecture)
            : $this->gemini->transcribe($lecture);
    }

    // -------------------------------------------------------------------------
    // Summarization — routed to configured provider
    // -------------------------------------------------------------------------

    /**
     * @return array{content: string, tokens_used: int, model: string}
     */
    public function summarize(Lecture $lecture, string $transcript): array
    {
        return $this->summaryProvider->summarize($lecture, $transcript);
    }

    /**
     * @return array<int, array{front: string, back: string}>
     */
    public function generateFlashcards(Lecture $lecture, string $transcript): array
    {
        return $this->summaryProvider->generateFlashcards($lecture, $transcript);
    }

    /**
     * @return array<int, array{question: string, options: array<int, string>, correct_index: int, explanation: string}>
     *
     * @throws AiRequestFailedException
     */
    public function generateQuizQuestions(string $content, int $count = 8, ?Lecture $lecture = null): array
    {
        return $this->summaryProvider->generateQuizQuestions($content, $count, $lecture);
    }

    /**
     * @return array<int, array{term: string, definition: string}>
     *
     * @throws AiRequestFailedException
     */
    public function generateGlossary(string $content, int $count = 12, ?Lecture $lecture = null): array
    {
        return $this->summaryProvider->generateGlossary($content, $count, $lecture);
    }

    /**
     * @throws AiRequestFailedException
     */
    public function answerQuestion(string $content, string $question, ?string $selection = null, ?Lecture $lecture = null): string
    {
        return $this->summaryProvider->answerQuestion($content, $question, $selection, $lecture);
    }
}
