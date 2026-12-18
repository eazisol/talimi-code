<?php

namespace Tests\Feature;

use App\Services\GeminiService;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Live finding LB-02 (2026-11-27): Ask AI shared the 300 s lecture timeout, so a slow provider call outlived the web server's own
 * request limit (IIS answers an HTML 500 after roughly 70-100 s). Interactive calls now use their own, shorter timeout.
 */
class GeminiInteractiveTimeoutTest extends TestCase
{
    private function interactive(): int
    {
        $m = new ReflectionMethod(GeminiService::class, 'interactiveTimeout');
        $m->setAccessible(true);

        return $m->invoke(app(GeminiService::class));
    }

    public function test_interactive_calls_wait_far_less_than_lecture_processing_by_default(): void
    {
        config(['services.gemini.generate_timeout' => 300]);

        $this->assertSame(50, $this->interactive(), 'default must stay below the web server request limit');
    }

    public function test_the_interactive_timeout_is_configurable_but_never_longer_than_the_generate_timeout_and_never_below_ten_seconds(): void
    {
        config(['services.gemini.generate_timeout' => 120, 'services.gemini.interactive_timeout' => 80]);
        $this->assertSame(80, $this->interactive());

        config(['services.gemini.generate_timeout' => 60, 'services.gemini.interactive_timeout' => 500]);
        $this->assertSame(60, $this->interactive(), 'capped by the generate timeout');

        config(['services.gemini.generate_timeout' => 300, 'services.gemini.interactive_timeout' => 1]);
        $this->assertSame(10, $this->interactive(), 'never below 10 s');
    }

    public function test_every_interactive_method_uses_it_and_lecture_processing_keeps_the_long_timeout(): void
    {
        $src = (string) file_get_contents(app_path('Services/GeminiService.php'));
        foreach (['generateQuizQuestions', 'generateGlossary', 'answerQuestion', 'answerQuestionWithContext', 'rewritePassage', 'suggestGraph'] as $method) {
            $this->assertMatchesRegularExpression('/function '.$method.'\(.*?timeout: \$this->interactiveTimeout\(\)/s', $src, "{$method} must use the interactive timeout");
        }
        foreach (['summarize', 'generateFlashcards', 'extractFromDocument'] as $method) {
            $this->assertDoesNotMatchRegularExpression('/function '.$method.'\([^}]*?interactiveTimeout\(\)\s*,\s*\n\s*\)/s', $src);
        }
    }
}
