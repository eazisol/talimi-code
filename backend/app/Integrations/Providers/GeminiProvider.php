<?php

namespace App\Integrations\Providers;

use App\Integrations\DTOs\ErrorCategory;
use App\Integrations\DTOs\Field;
use App\Integrations\DTOs\HealthStatus;
use App\Integrations\DTOs\TestResult;
use App\Integrations\Services\TestContext;

class GeminiProvider extends AbstractProvider
{
    public const HOSTS = ['generativelanguage.googleapis.com'];

    public function key(): string
    {
        return 'gemini';
    }

    public function meta(): array
    {
        return [
            'name' => 'Gemini',
            'description' => 'Google Gemini: transcription, summaries, quizzes, flashcards, glossary, Ask AI and PDF understanding.',
            'category' => 'ai',
            'icon' => 'sparkles',
            'order' => 20,
            'features' => ['transcription', 'summary', 'document', 'ask', 'quiz', 'flashcards', 'glossary', 'graph'],
            'criticality' => 'critical',
            'supports_enable' => false,
            'supports_test' => true,
            'documentation' => 'https://ai.google.dev/gemini-api/docs',
            'runtime_updates' => true,
            'external_setup' => 'Create an API key in Google AI Studio with billing enabled for the models you choose.',
            'schema_version' => 1,
            'status' => 'supported',
        ];
    }

    public function fields(): array
    {
        return [
            new Field('api_key', 'API key', 'secret', 'Google AI Studio API key.', required: true, configPath: 'services.gemini.api_key', envVar: 'GEMINI_API_KEY', group: 'credentials'),
            new Field('summary_model', 'Summary model', 'model', 'Model used for summaries, quizzes and Ask AI.', required: true, configPath: 'services.gemini.summary_model', envVar: 'GEMINI_SUMMARY_MODEL', default: 'gemini-3.6-flash', group: 'models'),
            new Field('transcribe_model', 'Transcription model', 'model', 'Model used to transcribe audio.', required: true, configPath: 'services.gemini.transcribe_model', envVar: 'GEMINI_TRANSCRIBE_MODEL', default: 'gemini-3.5-transcribe', group: 'models'),
            new Field('summary_fallback_models', 'Summary fallback models', 'csv', 'Comma-separated models tried in order if the summary model fails.', configPath: 'services.gemini.summary_fallback_models', envVar: 'GEMINI_SUMMARY_FALLBACK_MODELS', group: 'models'),
            new Field('transcribe_fallback_models', 'Transcription fallback models', 'csv', 'Comma-separated models tried in order if the transcription model fails.', configPath: 'services.gemini.transcribe_fallback_models', envVar: 'GEMINI_TRANSCRIBE_FALLBACK_MODELS', group: 'models'),
            new Field('transcribe_allow_general_fallback', 'Allow a general chat model as transcription fallback', 'boolean', 'Approved policy. A chat model bills per token, so this is off unless approved.', configPath: 'services.gemini.transcribe_allow_general_fallback', envVar: 'GEMINI_TRANSCRIBE_ALLOW_GENERAL_FALLBACK', default: false, group: 'policy'),
            new Field('generate_timeout', 'Generation timeout (seconds)', 'number', 'How long an interactive generation may take.', min: 10, max: 900, configPath: 'services.gemini.generate_timeout', envVar: 'GEMINI_GENERATE_TIMEOUT', default: 300, group: 'limits'),
            new Field('file_poll_attempts', 'File polling attempts', 'number', 'How many times an uploaded audio file is checked until it is ready.', min: 1, max: 1000, configPath: 'services.gemini.file_poll_attempts', envVar: 'GEMINI_FILE_POLL_ATTEMPTS', default: 180, group: 'limits'),
            new Field('file_poll_seconds', 'File polling interval (seconds)', 'number', 'Seconds between file checks.', min: 1, max: 60, configPath: 'services.gemini.file_poll_seconds', envVar: 'GEMINI_FILE_POLL_SECONDS', default: 5, group: 'limits'),
            new Field('base_url', 'API endpoint', 'readonly', 'Infrastructure-managed. Changing it requires a server change.', editable: false, configPath: null, envVar: 'GEMINI_BASE_URL', group: 'infrastructure'),
        ];
    }

    public function test(TestContext $context): TestResult
    {
        $key = (string) $context->value('api_key', '');
        $checks = [];
        if ($key === '') {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'The API key is missing.')], null, ErrorCategory::INVALID_CONFIGURATION, 'The API key is missing.');
        }
        $checks[] = TestResult::check('configuration', 'ok', 'An API key is present.');

        $base = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com'), '/');
        $start = microtime(true);
        try {
            $response = $context->guard->client($base.'/v1beta/models?pageSize=200', self::HOSTS)
                ->withHeaders(['x-goog-api-key' => $key])
                ->get($base.'/v1beta/models?pageSize=200');
        } catch (\Throwable $e) {
            return $this->fromException($e, $checks, $this->ms($start), $context->secretValues);
        }
        $ms = $this->ms($start);

        if (! $response->successful()) {
            return $this->fromResponse($response, $checks, $ms, $context->secretValues);
        }
        $checks[] = TestResult::check('authentication', 'ok', 'The key was accepted.');

        $available = collect($response->json('models', []))->pluck('name')->map(fn ($n) => preg_replace('#^models/#', '', (string) $n))->all();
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
        $checks[] = TestResult::check('resource', 'ok', 'The configured models are available ('.count($available).' models listed).');
        $checks[] = TestResult::check('end_to_end', 'skipped', 'No generation was run: that would bill the account.');

        return TestResult::make(HealthStatus::CONNECTED, $checks, $ms);
    }
}
