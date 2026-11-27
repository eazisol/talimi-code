<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Services\TestContext;

class OpenAiProvider extends AbstractProvider
{
    public const HOSTS = ['api.openai.com'];

    public function key(): string
    {
        return 'openai';
    }

    public function meta(): array
    {
        return [
            'name' => 'OpenAI',
            'description' => 'Optional alternative AI provider (transcription, summaries, quizzes, flashcards, glossary, Ask AI).',
            'category' => 'ai',
            'icon' => 'bot',
            'order' => 30,
            'features' => ['transcription', 'summary', 'ask', 'quiz', 'flashcards', 'glossary', 'graph'],
            'criticality' => 'optional',
            'supports_enable' => false,
            'supports_test' => true,
            'documentation' => 'https://platform.openai.com/docs',
            'runtime_updates' => true,
            'external_setup' => 'Create an API key in the OpenAI dashboard with access to the chosen models.',
            'schema_version' => 1,
            'status' => 'supported',
        ];
    }

    public function fields(): array
    {
        return [
            new Field('api_key', 'API key', 'secret', 'OpenAI API key.', required: true, configPath: 'services.openai.api_key', envVar: 'OPENAI_API_KEY', group: 'credentials'),
            new Field('summary_model', 'Summary model', 'model', 'Model used for summaries and Ask AI.', required: true, configPath: 'services.openai.summary_model', envVar: 'OPENAI_SUMMARY_MODEL', default: 'gpt-4o-mini', group: 'models'),
            new Field('transcribe_model', 'Transcription model', 'model', 'Model used to transcribe audio.', required: true, configPath: 'services.openai.transcribe_model', envVar: 'OPENAI_TRANSCRIBE_MODEL', default: 'gpt-transcribe', group: 'models'),
            new Field('chat_timeout', 'Chat timeout (seconds)', 'number', 'Seconds a chat/summary call may take.', min: 10, max: 900, configPath: 'services.openai.chat_timeout', envVar: 'OPENAI_CHAT_TIMEOUT', default: 300, group: 'limits'),
            new Field('transcribe_timeout', 'Transcription timeout (seconds)', 'number', 'Seconds a transcription call may take.', min: 30, max: 3600, configPath: 'services.openai.transcribe_timeout', envVar: 'OPENAI_TRANSCRIBE_TIMEOUT', default: 900, group: 'limits'),
            new Field('transcribe_max_file_size', 'Largest audio file (bytes)', 'number', 'OpenAI accepts up to 25 MB per transcription request.', min: 1_048_576, max: 26_214_400, configPath: 'services.openai.transcribe_max_file_size', envVar: 'OPENAI_TRANSCRIBE_MAX_FILE_SIZE', default: 26_214_400, group: 'limits'),
            new Field('base_url', 'API endpoint', 'readonly', 'Infrastructure-managed. Changing it requires a server change.', editable: false, envVar: 'OPENAI_BASE_URL', group: 'infrastructure'),
        ];
    }

    public function test(TestContext $context): TestResult
    {
        $key = (string) $context->value('api_key', '');
        if ($key === '') {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'The API key is missing.')], null, ErrorCategory::INVALID_CONFIGURATION, 'The API key is missing.');
        }
        $checks = [TestResult::check('configuration', 'ok', 'An API key is present.')];

        $base = rtrim((string) config('services.openai.base_url', 'https://api.openai.com/v1'), '/');
        $start = microtime(true);
        try {
            $response = $context->guard->client($base.'/models', self::HOSTS)->withToken($key)->get($base.'/models');
        } catch (\Throwable $e) {
            return $this->fromException($e, $checks, $this->ms($start), $context->secretValues);
        }
        $ms = $this->ms($start);
        if (! $response->successful()) {
            return $this->fromResponse($response, $checks, $ms, $context->secretValues);
        }
        $checks[] = TestResult::check('authentication', 'ok', 'The key was accepted.');

        $available = collect($response->json('data', []))->pluck('id')->all();
        $missing = [];
        foreach (['summary_model', 'transcribe_model'] as $field) {
            $model = (string) $context->value($field, '');
            if ($model !== '' && ! in_array($model, $available, true)) {
                $missing[] = $model;
            }
        }
        if ($missing) {
            $checks[] = TestResult::check('resource', 'failed', 'Not offered to this key: '.implode(', ', $missing));

            return TestResult::make(HealthStatus::PROVIDER_UNAVAILABLE, $checks, $ms, ErrorCategory::MODEL_UNAVAILABLE, 'A configured model is not available.');
        }
        $checks[] = TestResult::check('resource', 'ok', 'The configured models are available.');
        $checks[] = TestResult::check('end_to_end', 'skipped', 'No completion was run: that would bill the account.');

        return TestResult::make(HealthStatus::CONNECTED, $checks, $ms);
    }
}
