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

    /**
     * The provider for one capability. An administrator may assign a capability to a specific provider
     * (Admin > Integrations > AI provider settings: services.ai_capabilities.*); otherwise, and whenever the
     * assignment is missing or not 'gemini'/'openai', the active provider is used, exactly as before.
     * No provider is ever substituted silently: only an explicit, validated assignment changes the choice.
     */
    private function providerFor(string $capability): AiSummaryProvider
    {
        $choice = strtolower((string) config('services.ai_capabilities.'.$capability, 'default'));

        return match ($choice) {
            'gemini' => $this->gemini,
            'openai' => $this->openAi,
            default => $this->summaryProvider,
        };
    }

    // -------------------------------------------------------------------------
    // Transcription — routed to configured provider
    // -------------------------------------------------------------------------

    public function transcribe(Lecture $lecture): string
    {
        $driver = strtolower((string) config('services.ai_capabilities.transcription', 'default'));
        $driver = in_array($driver, ['gemini', 'openai'], true) ? $driver : $this->driver;

        return $driver === 'openai'
            ? $this->openAi->transcribe($lecture)
            : $this->gemini->transcribe($lecture);
    }

    // -------------------------------------------------------------------------
    // CM-B5: Document text extraction (PDF / text / manual sources)
    // Always routed to Gemini (OpenAI does not have a Files API equivalent).
    // -------------------------------------------------------------------------

    /**
     * Extract readable text from a non-audio document attached to a lecture.
     *
     * @throws \App\Exceptions\AiRequestFailedException
     */
    public function extractFromDocument(Lecture $lecture): string
    {
        return $this->gemini->extractFromDocument($lecture);
    }

    /** Generic stage call for the structured summary pipeline (routed like a summary). */
    public function generateStageText(string $stage, string $systemPrompt, string $prompt, ?Lecture $lecture = null, bool $json = false): array
    {
        return $this->providerFor('summary')->generateStageText($stage, $systemPrompt, $prompt, $lecture, $json);
    }

    // -------------------------------------------------------------------------
    // Summarization — routed to configured provider
    // -------------------------------------------------------------------------

    /**
     * @return array{content: string, tokens_used: int, model: string}
     */
    public function summarize(Lecture $lecture, string $transcript): array
    {
        return $this->providerFor('summary')->summarize($lecture, $transcript);
    }

    /**
     * @return array<int, array{front: string, back: string}>
     */
    public function generateFlashcards(Lecture $lecture, string $transcript): array
    {
        return $this->providerFor('flashcards')->generateFlashcards($lecture, $transcript);
    }

    /**
     * @return array<int, array{question: string, options: array<int, string>, correct_index: int, explanation: string}>
     *
     * @throws AiRequestFailedException
     */
    public function generateQuizQuestions(string $content, int $count = 8, ?Lecture $lecture = null, ?string $language = null): array
    {
        return $this->providerFor('quiz')->generateQuizQuestions($content, $count, $lecture, $language);
    }

    /**
     * @return array<int, array{term: string, definition: string}>
     *
     * @throws AiRequestFailedException
     */
    public function generateGlossary(string $content, int $count = 12, ?Lecture $lecture = null): array
    {
        return $this->providerFor('glossary')->generateGlossary($content, $count, $lecture);
    }

    /**
     * @throws AiRequestFailedException
     */
    public function answerQuestion(string $content, string $question, ?string $selection = null, ?Lecture $lecture = null): string
    {
        return $this->providerFor('ask')->answerQuestion($content, $question, $selection, $lecture);
    }

    /**
     * Answer a follow-up question using prior conversation context.
     *
     * @param  array<int, array{role: string, text: string}>  $priorTurns
     *
     * @throws AiRequestFailedException
     */
    public function answerQuestionWithContext(string $content, string $question, array $priorTurns, ?string $selection = null, ?Lecture $lecture = null): string
    {
        return $this->providerFor('ask')->answerQuestionWithContext($content, $question, $priorTurns, $selection, $lecture);
    }

    /**
     * Rewrite a passage according to the given instruction.
     *
     * @return array{original: string, proposed: string}
     *
     * @throws AiRequestFailedException
     */
    public function rewritePassage(string $passage, string $instruction, ?Lecture $lecture = null): array
    {
        return $this->providerFor('rewrite')->rewritePassage($passage, $instruction, $lecture);
    }

    /**
     * Suggest a chart from study material. Returns null when no suitable data exists.
     *
     * @return array{type: string, title: string, labels: array<int, string>, data: array<int, float|int>}|null
     *
     * @throws AiRequestFailedException
     */
    public function suggestGraph(string $content, ?string $selection = null, ?Lecture $lecture = null): ?array
    {
        return $this->providerFor('graph')->suggestGraph($content, $selection, $lecture);
    }
}
