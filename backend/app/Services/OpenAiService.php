<?php

namespace App\Services;

use App\Exceptions\AiNotConfiguredException;
use App\Exceptions\AiProviderUnavailableException;
use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use App\Models\AiRequest;
use App\Models\Lecture;
use App\Services\Contracts\AiSummaryProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class OpenAiService implements AiSummaryProvider
{
    private const MAX_TRANSCRIPTION_FILE_BYTES = 25 * 1024 * 1024;

    private const LANGUAGE_NAMES = [
        'en' => 'English',
        'he' => 'Hebrew',
        'ar' => 'Arabic',
        'fr' => 'French',
        'es' => 'Spanish',
    ];

    private string $apiKey;

    private string $transcribeModel;

    private string $summaryModel;

    public function __construct()
    {
        $this->apiKey = (string) config('services.openai.api_key');
        $this->transcribeModel = (string) config('services.openai.transcribe_model', 'gpt-transcribe');
        $this->summaryModel = (string) config('services.openai.summary_model', 'gpt-4o-mini');
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.openai.base_url', 'https://api.openai.com/v1'), '/');
    }

    public function transcribe(Lecture $lecture): string
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);
        $maxBytes = (int) config('services.openai.transcribe_max_file_size', self::MAX_TRANSCRIPTION_FILE_BYTES);

        if ((int) $lecture->audio_size > $maxBytes) {
            throw new AiRequestFailedException('OpenAI transcription accepts files up to 25 MB. Please upload a shorter or compressed audio file.');
        }

        if (! Storage::disk('private')->exists($lecture->audio_path)) {
            throw new AiRequestFailedException('OpenAI transcription audio file could not be opened.');
        }

        $path = Storage::disk('private')->path($lecture->audio_path);
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new AiRequestFailedException('OpenAI transcription audio file could not be opened.');
        }

        try {
            $payload = [
                'model' => $this->transcribeModel,
                'response_format' => 'json',
            ];

            if ($language = $this->transcriptionLanguage($lecture)) {
                $payload['language'] = $language;
            }

            $response = Http::timeout((int) config('services.openai.transcribe_timeout', 900))
                ->withToken($this->apiKey)
                ->attach('file', $handle, basename($path), ['Content-Type' => $lecture->audio_mime])
                ->post($this->baseUrl().'/audio/transcriptions', $payload);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        if ($response->status() === 429) {
            $this->fail('transcription rate-limited', $lecture, $response->body(), 429);
        }

        if ($response->failed()) {
            $this->fail('transcription failed', $lecture, $response->body(), $response->status());
        }

        $result = $response->json();
        $text = trim((string) data_get($result, 'text', ''));

        if ($text === '') {
            throw new AiRequestFailedException('OpenAI transcription returned empty text.');
        }

        $this->logRequest($lecture, $this->transcribeModel, (int) data_get($result, 'usage.total_tokens', 0), $this->elapsedMs($startTime), $result);

        return $text;
    }

    /**
     * @return array{content: string, tokens_used: int, model: string}
     */
    public function summarize(Lecture $lecture, string $transcript): array
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);

        $courseContext = '';
        if ($lecture->use_course_context && $lecture->course) {
            $courseContext = "Course: {$lecture->course->name}. ";
        }

        $languageInstruction = $this->summaryLanguageInstruction($lecture);

        $prompt = "Summarize the following lecture transcript into a comprehensive Markdown summary.\n\n"
            ."{$courseContext}Title: {$lecture->title}\n\n"
            ."Output language: {$languageInstruction}\n\n"
            ."Transcript:\n{$transcript}\n\n"
            ."Provide a well-structured summary with:\n"
            ."- Key topics and main points\n"
            ."- Important concepts explained\n"
            ."- Key terms and definitions\n"
            ."- Summary sections\n\n"
            .'Format in clean Markdown. Do not wrap the response in a code fence.';

        $result = $this->chat(
            systemPrompt: 'You are an expert educational content summarizer. Respond with Markdown only. Do not wrap the response in a code fence.',
            userPrompt: $prompt,
            context: 'summarization',
            lecture: $lecture,
        );

        $tokensUsed = (int) data_get($result, 'usage.total_tokens', 0);
        $this->logRequest($lecture, $this->summaryModel, $tokensUsed, $this->elapsedMs($startTime), $result);

        $content = $this->stripCodeFence((string) data_get($result, 'choices.0.message.content', ''));

        if ($content === '') {
            throw new AiRequestFailedException('OpenAI returned an empty summary');
        }

        return [
            'content' => $content,
            'tokens_used' => $tokensUsed,
            'model' => $this->summaryModel,
        ];
    }

    /**
     * @return array<int, array{front: string, back: string}>
     */
    public function generateFlashcards(Lecture $lecture, string $transcript): array
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);

        $prompt = "Generate 8-15 flashcards based on this lecture transcript. Each flashcard should test understanding of key concepts.\n\n"
            ."Transcript:\n{$transcript}\n\n"
            ."Rules:\n"
            ."- Questions should be clear and specific\n"
            ."- Answers should be concise but complete\n"
            ."- Cover main topics and key terms\n"
            ."- Difficulty should be appropriate for university level\n\n"
            .'Return a JSON array where each element has "front" and "back" string keys. No prose, only JSON.';

        try {
            $result = $this->chat(
                systemPrompt: 'You are an expert at creating educational flashcards. Return only a valid JSON array.',
                userPrompt: $prompt,
                context: 'flashcard generation',
                lecture: $lecture,
                jsonMode: true,
            );
        } catch (AiRequestFailedException|ConnectionException $e) {
            Log::warning('OpenAI flashcard generation failed', [
                'lecture_id' => $lecture->id,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $this->logRequest($lecture, $this->summaryModel, (int) data_get($result, 'usage.total_tokens', 0), $this->elapsedMs($startTime), $result);

        $raw = (string) data_get($result, 'choices.0.message.content', '[]');
        $cards = json_decode($raw, true);

        // The model may return {"flashcards": [...]} instead of a bare array.
        if (is_array($cards) && isset($cards['flashcards'])) {
            $cards = $cards['flashcards'];
        }

        if (! is_array($cards)) {
            Log::warning('OpenAI returned unparseable flashcards', ['lecture_id' => $lecture->id]);

            return [];
        }

        return array_values(array_filter(
            $cards,
            fn ($card) => is_array($card) && filled($card['front'] ?? null) && filled($card['back'] ?? null)
        ));
    }

    /**
     * @return array<int, array{question: string, options: array<int, string>, correct_index: int, explanation: string}>
     *
     * @throws AiRequestFailedException
     */
    public function generateQuizQuestions(string $content, int $count = 8, ?Lecture $lecture = null, ?string $language = null): array
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);

        $prompt = "Write exactly {$count} multiple-choice questions that test understanding of the study material below.\n\n"
            ."Study material:\n{$content}\n\n"
            ."Rules:\n"
            ."- Exactly four options per question, all plausible\n"
            ."- Exactly one option is correct\n"
            ."- correct_index is the zero-based index of the correct option\n"
            ."- Vary which position holds the correct option\n"
            ."- The explanation says why the correct option is right, in one or two sentences\n"
            ."- Questions must be answerable from the material alone\n"
            ."- Difficulty appropriate for university level\n"
            .((($r = \App\Support\AiLanguage::rule($language)) !== '') ? "- {$r}\n" : '')."\n"
            .'Return a JSON array. Each element must have keys: "question" (string), "options" (array of 4 strings), "correct_index" (integer), "explanation" (string). No prose, only JSON.';

        $result = $this->chat(
            systemPrompt: 'You are an expert at writing university-level multiple-choice assessment questions. Return only a valid JSON array.',
            userPrompt: $prompt,
            context: 'quiz generation',
            lecture: $lecture,
            jsonMode: true,
        );

        $this->logRequest($lecture, $this->summaryModel, (int) data_get($result, 'usage.total_tokens', 0), $this->elapsedMs($startTime), $result);

        $raw = (string) data_get($result, 'choices.0.message.content', '[]');
        $decoded = json_decode($raw, true);

        if (is_array($decoded) && isset($decoded['questions'])) {
            $decoded = $decoded['questions'];
        }

        if (! is_array($decoded)) {
            throw new AiRequestFailedException('OpenAI returned unparseable quiz questions');
        }

        $questions = array_values(array_filter(array_map(
            fn ($question) => $this->normalizeQuizQuestion($question),
            $decoded
        )));

        if ($questions === []) {
            throw new AiRequestFailedException('OpenAI returned no usable quiz questions');
        }

        return array_slice($questions, 0, max(1, $count));
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Send a chat completion request to the OpenAI API.
     *
     * @return array<string, mixed>
     */
    public function generateGlossary(string $content, int $count = 12, ?Lecture $lecture = null): array
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);

        $prompt = "Extract up to {$count} key glossary terms from the study material below.\n\n"
            ."Study material:\n{$content}\n\n"
            ."Rules:\n"
            ."- Only terms that actually appear in or are directly implied by the material\n"
            ."- The definition is one or two clear sentences, in the same language as the material\n"
            ."- No duplicate terms\n\n"
            .'Return JSON shaped as {"terms": [{"term": string, "definition": string}]}. No prose, only JSON.';

        $result = $this->chat(
            systemPrompt: 'You build concise study glossaries from university lecture material. Return only valid JSON.',
            userPrompt: $prompt,
            context: 'glossary generation',
            lecture: $lecture,
            jsonMode: true,
        );

        $this->logRequest($lecture, $this->summaryModel, (int) data_get($result, 'usage.total_tokens', 0), $this->elapsedMs($startTime), $result);

        $decoded = json_decode((string) data_get($result, 'choices.0.message.content', '[]'), true);

        if (is_array($decoded) && isset($decoded['terms'])) {
            $decoded = $decoded['terms'];
        }

        if (! is_array($decoded)) {
            throw new AiRequestFailedException('OpenAI returned an unparseable glossary');
        }

        $terms = [];
        $seen = [];

        foreach ($decoded as $item) {
            if (! is_array($item)) {
                continue;
            }

            $term = trim((string) ($item['term'] ?? ''));
            $definition = trim((string) ($item['definition'] ?? ''));

            if ($term === '' || $definition === '' || isset($seen[mb_strtolower($term)])) {
                continue;
            }

            $seen[mb_strtolower($term)] = true;
            $terms[] = ['term' => $term, 'definition' => $definition];
        }

        if ($terms === []) {
            throw new AiRequestFailedException('OpenAI returned no usable glossary terms');
        }

        return $terms;
    }

    public function answerQuestion(string $content, string $question, ?string $selection = null, ?Lecture $lecture = null): string
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);

        $passage = blank($selection) ? '' : "\n\nThe student highlighted this passage:\n\"{$selection}\"";

        $result = $this->chat(
            systemPrompt: 'You are a patient study tutor. Answer using the study material provided. Be concise (at most three short paragraphs), use plain language, and say clearly when the material does not contain the answer. Reply in the same language as the question.',
            userPrompt: "Study material:\n{$content}{$passage}\n\nStudent question:\n{$question}",
            context: 'ask ai',
            lecture: $lecture,
        );

        $this->logRequest($lecture, $this->summaryModel, (int) data_get($result, 'usage.total_tokens', 0), $this->elapsedMs($startTime), $result);

        $answer = trim($this->stripCodeFence((string) data_get($result, 'choices.0.message.content', '')));

        if ($answer === '') {
            throw new AiRequestFailedException('OpenAI returned an empty answer');
        }

        return $answer;
    }

    /** {@inheritdoc} */
    public function answerQuestionWithContext(string $content, string $question, array $priorTurns, ?string $selection = null, ?Lecture $lecture = null): string
    {
        // Build messages from prior turns, then append new question.
        $messages = [];
        $passage = blank($selection) ? '' : "\n\nThe student highlighted this passage:\n\"{$selection}\"";
        $contextPrefix = "Study material:\n{$content}{$passage}\n\n";

        foreach ($priorTurns as $i => $turn) {
            $openAiRole = $turn['role'] === 'assistant' ? 'assistant' : 'user';
            $text = $i === 0 ? $contextPrefix . $turn['text'] : $turn['text'];
            $messages[] = ['role' => $openAiRole, 'content' => $text];
        }

        $newText = empty($priorTurns) ? $contextPrefix . $question : $question;
        $messages[] = ['role' => 'user', 'content' => $newText];

        $this->ensureApiKeyConfigured();
        $startTime = microtime(true);

        $result = $this->chatMultiTurn(
            systemPrompt: 'You are a patient study tutor. Be concise and reply in the same language as the question.',
            messages: $messages,
            context: 'ask ai with context',
            lecture: $lecture,
        );

        $this->logRequest($lecture, $this->summaryModel, (int) data_get($result, 'usage.total_tokens', 0), $this->elapsedMs($startTime), $result);

        $answer = trim($this->stripCodeFence((string) data_get($result, 'choices.0.message.content', '')));
        if ($answer === '') {
            throw new AiRequestFailedException('OpenAI returned an empty answer');
        }

        return $answer;
    }

    /** {@inheritdoc} */
    public function rewritePassage(string $passage, string $instruction, ?Lecture $lecture = null): array
    {
        $this->ensureApiKeyConfigured();
        $startTime = microtime(true);

        $result = $this->chat(
            systemPrompt: 'You are a writing assistant. Return ONLY a JSON object: {"original": "<exact original>", "proposed": "<improved version>"}. Preserve language.',
            userPrompt: "Passage:\n{$passage}\n\nInstruction:\n{$instruction}",
            context: 'rewrite passage',
            lecture: $lecture,
            jsonMode: true,
        );

        $this->logRequest($lecture, $this->summaryModel, (int) data_get($result, 'usage.total_tokens', 0), $this->elapsedMs($startTime), $result);

        $raw = trim($this->stripCodeFence((string) data_get($result, 'choices.0.message.content', '')));
        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || blank($decoded['original'] ?? null) || blank($decoded['proposed'] ?? null)) {
            throw new AiRequestFailedException('OpenAI returned an unexpected rewrite response');
        }

        return ['original' => (string) $decoded['original'], 'proposed' => (string) $decoded['proposed']];
    }

    /** {@inheritdoc} */
    public function suggestGraph(string $content, ?string $selection = null, ?Lecture $lecture = null): ?array
    {
        $this->ensureApiKeyConfigured();
        $startTime = microtime(true);

        $source = blank($selection) ? $content : $selection;

        $result = $this->chat(
            systemPrompt: 'You are a data visualization assistant. Extract numeric data for a chart from study material. Return JSON: {"type":"bar","title":"...","labels":[...],"data":[...]}. If no data, return {"type":null}.',
            userPrompt: "Study material:\n{$source}",
            context: 'suggest graph',
            lecture: $lecture,
            jsonMode: true,
        );

        $this->logRequest($lecture, $this->summaryModel, (int) data_get($result, 'usage.total_tokens', 0), $this->elapsedMs($startTime), $result);

        $raw = trim($this->stripCodeFence((string) data_get($result, 'choices.0.message.content', '')));
        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || ($decoded['type'] ?? null) === null) {
            return null;
        }

        $type = in_array($decoded['type'], ['bar', 'line', 'pie'], true) ? $decoded['type'] : 'bar';
        $labels = array_values(array_filter(array_map('strval', (array) ($decoded['labels'] ?? []))));
        $data = array_values(array_map(fn ($v) => is_numeric($v) ? (float) $v : 0.0, (array) ($decoded['data'] ?? [])));

        return empty($labels) || empty($data) ? null : [
            'type'   => $type,
            'title'  => (string) ($decoded['title'] ?? 'Chart'),
            'labels' => $labels,
            'data'   => $data,
        ];
    }

    /**
     * Multi-turn chat – messages already built by the caller.
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     */
    private function chatMultiTurn(string $systemPrompt, array $messages, string $context, ?Lecture $lecture, bool $jsonMode = false): array
    {
        $payload = [
            'model'    => $this->summaryModel,
            'messages' => array_merge([['role' => 'system', 'content' => $systemPrompt]], $messages),
        ];
        if ($jsonMode) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $response = Http::timeout(max(1, (int) config('services.openai.chat_timeout', 300)))
            ->withToken($this->apiKey)
            ->post($this->baseUrl().'/chat/completions', $payload);

        if (in_array($response->status(), [429, 503], true)) {
            $this->fail($context.' rate-limited', $lecture, $response->body(), $response->status());
        }
        if ($response->failed()) {
            $this->fail($context.' failed', $lecture, $response->body(), $response->status());
        }

        $result = $response->json();
        $result = is_array($result) ? $result : [];

        if (data_get($result, 'choices.0.finish_reason') === 'content_filter' || filled(data_get($result, 'choices.0.message.refusal'))) {
            $this->fail($context.' was refused by the model', $lecture, $response->body());
        }

        return $result;
    }

    private function chat(
        string $systemPrompt,
        string $userPrompt,
        string $context,
        ?Lecture $lecture,
        bool $jsonMode = false,
    ): array {
        $payload = [
            'model' => $this->summaryModel,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user',   'content' => $userPrompt],
            ],
        ];

        if ($jsonMode) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $response = Http::timeout(max(1, (int) config('services.openai.chat_timeout', 300)))
            ->withToken($this->apiKey)
            ->post($this->baseUrl().'/chat/completions', $payload);

        if (in_array($response->status(), [429, 503], true)) {
            $this->fail($context.' rate-limited', $lecture, $response->body(), $response->status());
        }

        if ($response->failed()) {
            $this->fail($context.' failed', $lecture, $response->body(), $response->status());
        }

        $result = $response->json();
        $result = is_array($result) ? $result : [];

        if (data_get($result, 'choices.0.finish_reason') === 'content_filter' || filled(data_get($result, 'choices.0.message.refusal'))) {
            $this->fail($context.' was refused by the model', $lecture, $response->body());
        }

        return $result;
    }

    /**
     * @return array{question: string, options: array<int, string>, correct_index: int, explanation: string}|null
     */
    private function normalizeQuizQuestion(mixed $question): ?array
    {
        if (! is_array($question) || blank($question['question'] ?? null)) {
            return null;
        }

        $options = $question['options'] ?? null;

        if (! is_array($options)) {
            return null;
        }

        $options = array_values(array_filter(
            array_map(fn ($option) => is_scalar($option) ? trim((string) $option) : '', $options),
            fn ($option) => $option !== ''
        ));

        if (count($options) < 2) {
            return null;
        }

        $correctIndex = $question['correct_index'] ?? null;

        if (is_string($correctIndex) && ctype_digit($correctIndex)) {
            $correctIndex = (int) $correctIndex;
        }

        if (! is_int($correctIndex) || $correctIndex < 0 || $correctIndex >= count($options)) {
            return null;
        }

        return [
            'question' => trim((string) $question['question']),
            'options' => $options,
            'correct_index' => $correctIndex,
            'explanation' => trim((string) ($question['explanation'] ?? '')),
        ];
    }

    /** Whisper wants an ISO code, so a typed language name is left for auto-detection. */
    private function transcriptionLanguage(Lecture $lecture): ?string
    {
        return isset(self::LANGUAGE_NAMES[$lecture->language]) ? $lecture->language : null;
    }

    private function summaryLanguageInstruction(Lecture $lecture): string
    {
        $language = trim((string) $lecture->language);

        if ($language !== '' && $language !== 'auto') {
            return 'Write the entire summary in '.(self::LANGUAGE_NAMES[$language] ?? $language).'.';
        }

        return 'Write the summary in the same language as the transcript.';
    }

    private function ensureApiKeyConfigured(): void
    {
        if ($this->apiKey === '') {
            Log::error('OpenAI provider is not configured: API key missing');

            throw AiNotConfiguredException::make();
        }
    }

    /**
     * Models occasionally wrap Markdown in a fence despite being told not to.
     */
    private function stripCodeFence(string $content): string
    {
        if (preg_match('/^```(?:markdown|md|json)?\s*\n([\s\S]*?)\n?```$/', trim($content), $matches)) {
            return trim($matches[1]);
        }

        return trim($content);
    }

    private function elapsedMs(float $startTime): int
    {
        return (int) ((microtime(true) - $startTime) * 1000);
    }

    /**
     * Only the provider's short error.message (never the whole JSON body, which
     * can carry project ids and links) is allowed into the exception message.
     */
    private function providerReason(string $body): string
    {
        $reason = data_get(json_decode($body, true), 'error.message');

        return is_string($reason) && trim($reason) !== '' ? ': '.mb_substr(trim($reason), 0, 200) : '';
    }

    private function fail(string $message, ?Lecture $lecture, string $body, ?int $status = null): never
    {
        app(AiUsageRecorder::class)->record('openai', 'unknown', (string) (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3)[2]['function'] ?? 'unknown'), $lecture, 0, [
            'status' => match (true) { $status === 429 => 'rate_limited', in_array($status, [500, 502, 503, 504], true) => 'unavailable', default => 'failed' },
        ]);

        Log::error('OpenAI '.$message, [
            'lecture_id' => $lecture?->id,
            'status' => $status,
            'response' => $body,
        ]);

        // Provider body stays in the log; the message becomes the user-visible failure_reason.
        $message = 'OpenAI '.$message.($status ? " (HTTP {$status})" : '').$this->providerReason($body);

        throw match ($status) {
            429 => new AiRateLimitedException($message),
            503 => new AiProviderUnavailableException($message),
            default => new AiRequestFailedException($message),
        };
    }

    /** @param array<string, mixed>|null $result raw provider response (for the token breakdown) */
    public function generateStageText(string $stage, string $systemPrompt, string $prompt, ?Lecture $lecture = null, bool $json = false): array
    {
        $this->ensureApiKeyConfigured();
        $start = microtime(true);
        $result = $this->chat($systemPrompt, $prompt, 'pipeline.'.$stage, $lecture, $json);
        $tokens = (int) data_get($result, 'usage.total_tokens', 0);
        $input = data_get($result, 'usage.prompt_tokens', data_get($result, 'usage.input_tokens'));
        $output = data_get($result, 'usage.completion_tokens', data_get($result, 'usage.output_tokens'));
        $thought = data_get($result, 'usage.completion_tokens_details.reasoning_tokens');
        app(AiUsageRecorder::class)->record('openai', $this->summaryModel, 'pipeline.'.$stage, $lecture, $this->elapsedMs($start), [
            'input' => $input === null ? null : (int) $input, 'output' => $output === null ? null : (int) $output,
            'thought' => $thought === null ? null : (int) $thought, 'total' => $tokens,
        ]);
        $text = (string) data_get($result, 'choices.0.message.content', '');
        $text = $json ? trim($text) : $this->stripCodeFence($text);
        if ($text === '') {
            throw new AiRequestFailedException('OpenAI returned an empty answer for stage '.$stage);
        }

        return ['text' => $text, 'tokens_used' => $tokens, 'model' => $this->summaryModel];
    }

    private function logRequest(?Lecture $lecture, string $model, int $tokensUsed, int $durationMs, ?array $result = null): void
    {
        $feature = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? 'unknown';
        $input = data_get($result, 'usage.input_tokens', data_get($result, 'usage.prompt_tokens')); $output = data_get($result, 'usage.output_tokens', data_get($result, 'usage.completion_tokens'));
        app(AiUsageRecorder::class)->record('openai', $model, (string) $feature, $lecture, $durationMs, [
            'input' => $input === null ? null : (int) $input, 'output' => $output === null ? null : (int) $output, 'total' => $tokensUsed,
            'audio_seconds' => str_contains(strtolower((string) $feature), 'transcri') ? $lecture?->duration_seconds : null,
        ]);
    }
}
