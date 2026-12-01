<?php

namespace App\Integrations\Providers;

use App\Integrations\Security\Redactor;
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

    /** @return array<int, string> models offered for the prompt test */
    private function promptModels(array $values): array
    {
        $models = array_filter(array_merge([(string) ($values['summary_model'] ?? '')], array_map('trim', explode(',', (string) ($values['summary_fallback_models'] ?? '')))));

        return array_values(array_unique($models));
    }

    public function functionalTests(array $values = []): array
    {
        $options = array_map(fn ($m) => ['value' => $m, 'label' => $m], $this->promptModels($values));

        return [[
            'id' => 'prompt', 'title' => 'Send a test prompt', 'kind' => 'server', 'writes' => false, 'proves_end_to_end' => true, 'trigger' => 'func:prompt',
            'description' => 'Sends one short prompt to the selected model and shows the real answer, duration and token usage. This is a (very small) billed request.',
            'limit' => ['attempts' => 6, 'minutes' => 10],
            'inputs' => [
                ['name' => 'model', 'label' => 'Model', 'type' => 'select', 'required' => true, 'options' => $options, 'default' => $options[0]['value'] ?? null],
                ['name' => 'prompt', 'label' => 'Prompt', 'type' => 'textarea', 'required' => true, 'max' => 500, 'default' => 'Reply with one short sentence confirming that you are working.'],
            ],
        ]];
    }

    public function runFunctional(string $id, TestContext $context, array $input, \App\Models\User $admin): TestResult
    {
        if ($id !== 'prompt') {
            return parent::runFunctional($id, $context, $input, $admin);
        }

        return $this->promptTest($context->values, $context, (string) $input['model'], (string) $input['prompt']);
    }

    /** One real generation. Also used by AI settings to test the primary and every fallback model. */
    public function promptTest(array $values, TestContext $context, string $model, string $prompt): TestResult
    {
        $key = (string) ($values['api_key'] ?? '');
        if ($key === '') {
            return TestResult::make(HealthStatus::NOT_CONFIGURED, [TestResult::check('configuration', 'failed', 'The API key is missing.')], null, ErrorCategory::INVALID_CONFIGURATION, 'The API key is missing.');
        }
        $checks = [TestResult::check('configuration', 'ok', 'An API key is present.')];
        $base = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com'), '/');
        $url = $base.'/v1beta/models/'.rawurlencode($model).':generateContent';
        $timeout = max(5, min(60, (int) ($values['generate_timeout'] ?? 30)));
        $start = microtime(true);
        try {
            $response = $context->guard->client($url, self::HOSTS)->timeout($timeout)->withHeaders(['x-goog-api-key' => $key])
                ->post($url, ['contents' => [['parts' => [['text' => $prompt]]]], 'generationConfig' => ['maxOutputTokens' => 256, 'temperature' => 0]]);
        } catch (\Throwable $e) {
            return $this->fromException($e, $checks, $this->ms($start), $context->secretValues);
        }
        $ms = $this->ms($start);
        if (! $response->successful()) {
            return $this->fromResponse($response, $checks, $ms, $context->secretValues);
        }
        $text = collect($response->json('candidates.0.content.parts', []))->reject(fn ($p) => ! empty($p['thought']))->pluck('text')->filter()->implode('');
        if (trim($text) === '') {
            $checks[] = TestResult::check('model_response', 'failed', 'The model answered with no text ('.$model.').');

            return TestResult::make(HealthStatus::DEGRADED, $checks, $ms, ErrorCategory::UNKNOWN_ERROR, 'The model returned an empty answer.');
        }
        $tokens = (int) $response->json('usageMetadata.totalTokenCount', 0);
        $checks[] = TestResult::check('authentication', 'ok', 'The key was accepted.');
        $checks[] = TestResult::check('model_response', 'ok', 'Model '.$model.' answered in '.$ms.' ms'.($tokens ? ' using '.$tokens.' tokens' : '').': '.mb_substr(Redactor::clean(trim($text), $context->secretValues, 400), 0, 400));

        return TestResult::make(HealthStatus::CONNECTED, $checks, $ms);
    }
}
