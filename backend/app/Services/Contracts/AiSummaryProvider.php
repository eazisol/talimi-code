<?php

namespace App\Services\Contracts;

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
    public function generateQuizQuestions(string $content, int $count = 8, ?Lecture $lecture = null): array;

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
}
