<?php

namespace App\Services\Contracts;

use App\Exceptions\AiRequestFailedException;
use App\Models\Lecture;

interface AiSummaryProvider
{
    /**
     * Summarize a lecture transcript and return structured result.
     *
     * @return array{content: string, tokens_used: int, model: string}
     */
    public function summarize(Lecture $lecture, string $transcript): array;

    /**
     * Generate flashcards from a lecture transcript.
     *
     * @return array<int, array{front: string, back: string}>
     */
    public function generateFlashcards(Lecture $lecture, string $transcript): array;

    /**
     * Generate multiple-choice quiz questions from arbitrary study material.
     *
     * @return array<int, array{question: string, options: array<int, string>, correct_index: int, explanation: string}>
     */
    public function generateQuizQuestions(string $content, int $count = 8, ?Lecture $lecture = null, ?string $language = null): array;

    /**
     * Extract key glossary terms from arbitrary study material.
     *
     * @return array<int, array{term: string, definition: string}>
     */
    public function generateGlossary(string $content, int $count = 12, ?Lecture $lecture = null): array;

    /**
     * Answer a question about study material, optionally focused on a
     * highlighted passage.
     */
    public function answerQuestion(string $content, string $question, ?string $selection = null, ?Lecture $lecture = null): string;

    /**
     * Answer a follow-up question using prior conversation context.
     * $priorTurns: [ ['role'=>'user','text'=>'...'], ['role'=>'assistant','text'=>'...'], ... ]
     *
     * @param  array<int, array{role: string, text: string}>  $priorTurns
     */
    public function answerQuestionWithContext(string $content, string $question, array $priorTurns, ?string $selection = null, ?Lecture $lecture = null): string;

    /**
     * Rewrite a passage according to the given instruction.
     *
     * @return array{original: string, proposed: string}
     *
     * @throws AiRequestFailedException
     */
    public function rewritePassage(string $passage, string $instruction, ?Lecture $lecture = null): array;

    /**
     * Suggest a chart from the study material.
     * Returns null when no suitable quantitative data is found.
     *
     * @return array{type: string, title: string, labels: array<int, string>, data: array<int, float|int>}|null
     *
     * @throws AiRequestFailedException
     */
    public function suggestGraph(string $content, ?string $selection = null, ?Lecture $lecture = null): ?array;

    /**
     * One generic text-generation call for a named pipeline stage (plan, section, review ...).
     * Used by the structured summary pipeline so it stays provider-agnostic. Usage (input, output,
     * thinking tokens, cost) is recorded under the feature `pipeline.<stage>`.
     *
     * @return array{text: string, tokens_used: int, model: string}
     *
     * @throws AiRequestFailedException
     */
    public function generateStageText(string $stage, string $systemPrompt, string $prompt, ?Lecture $lecture = null, bool $json = false): array;
}
