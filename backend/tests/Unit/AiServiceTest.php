<?php

namespace Tests\Unit;

use App\Models\Lecture;
use App\Services\AiService;
use App\Services\GeminiService;
use App\Services\OpenAiService;
use Mockery;
use Tests\TestCase;

class AiServiceTest extends TestCase
{
    public function test_it_routes_transcription_to_openai_when_openai_is_configured(): void
    {
        config()->set('services.summary_model', 'openai');

        $lecture = new Lecture(['title' => 'Lecture 1']);
        $gemini = Mockery::mock(GeminiService::class);
        $gemini->shouldNotReceive('transcribe');

        $openAi = Mockery::mock(OpenAiService::class);
        $openAi->shouldReceive('transcribe')->once()->with($lecture)->andReturn('OpenAI transcript');

        $service = new AiService($gemini, $openAi);

        $this->assertSame('OpenAI transcript', $service->transcribe($lecture));
    }
}
