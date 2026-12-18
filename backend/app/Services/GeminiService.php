<?php

namespace App\Services;

use App\Exceptions\AiEmptyTranscriptionException;
use App\Exceptions\AiInputRejectedException;
use App\Exceptions\AiInputTooLargeException;
use App\Exceptions\AiModelUnavailableException;
use App\Exceptions\AiNotConfiguredException;
use App\Exceptions\AiProviderUnavailableException;
use App\Exceptions\AiQuotaExhaustedException;
use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use App\Models\AiRequest;
use App\Models\Lecture;
use App\Services\Contracts\AiSummaryProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

class GeminiService implements AiSummaryProvider
{
    use Concerns\ChunkedTranscription;

    /**
     * Uploaded audio is transcoded asynchronously and is unusable until it
     * reports ACTIVE, so uploads are polled up to this many times.
     */
    private const LANGUAGE_NAMES = [
        'en' => 'English',
        'he' => 'Hebrew',
        'ar' => 'Arabic',
        'fr' => 'French',
        'es' => 'Spanish',
    ];

    private const LANGUAGE_CODES = [
        'en' => 'en-US',
        'he' => 'he-IL',
        'ar' => 'ar-EG',
        'fr' => 'fr-FR',
        'es' => 'es-419',
    ];

    private string $apiKey;

    private string $transcribeModel;

    private string $summaryModel;

    public function __construct()
    {
        $this->apiKey = (string) config('services.gemini.api_key');
        $this->transcribeModel = (string) config('services.gemini.transcribe_model');
        $this->summaryModel = (string) config('services.gemini.summary_model');
    }

    /**
     * Fails before any HTTP call when GEMINI_API_KEY is missing, so students get
     * a clear "not configured" outcome instead of a raw provider 400/403.
     *
     * @throws AiNotConfiguredException
     */
    private function ensureApiKeyConfigured(): void
    {
        if (trim($this->apiKey) === '') {
            Log::error('Gemini provider is not configured: API key missing');

            throw AiNotConfiguredException::make();
        }
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com'), '/');
    }

    /**
     * Seconds an INTERACTIVE call (Ask AI, rewrite, graph, quiz, glossary) may wait for the provider. It must stay below the web
     * server's own request limit (IIS/FastCGI answers an HTML 500 after roughly 70-100 s): a slow provider then ends as the usual
     * JSON "AI is unavailable" answer instead of a server error. Background work (lectures) keeps the long generate timeout.
     */
    private function interactiveTimeout(): int
    {
        return max(10, min($this->generateTimeout(), (int) config('services.gemini.interactive_timeout', 50)));
    }

    private function generateTimeout(): int
    {
        return max(1, (int) config('services.gemini.generate_timeout', 300));
    }

    // -------------------------------------------------------------------------
    // CM-B5: Document extraction (PDF / plain-text sources)
    // -------------------------------------------------------------------------

    /**
     * Extract readable text from a non-audio source attached to a lecture.
     *
     * For PDFs the file is uploaded to the Gemini Files API (which natively
     * understands PDF documents) and the model extracts the full text.
     * For plain-text / markdown files the content is read directly from storage.
     *
     * @throws AiRequestFailedException
     */
    public function extractFromDocument(Lecture $lecture): string
    {
        $sourceType = (string) ($lecture->source_type ?? 'audio');
        $documentPath = (string) ($lecture->document_path ?? '');

        if ($documentPath === '' || ! Storage::disk('private')->exists($documentPath)) {
            throw new AiRequestFailedException('Document path is missing or the file no longer exists.');
        }

        if ($sourceType === 'text' || $sourceType === 'manual') {
            $content = Storage::disk('private')->get($documentPath);
            $text = trim(is_string($content) ? $content : '');

            if ($text === '') {
                throw new AiRequestFailedException('The uploaded text file is empty.');
            }

            return $text;
        }

        if ($sourceType === 'pdf') {
            return $this->extractTextFromPdf($lecture, $documentPath);
        }

        throw new AiRequestFailedException("Unsupported source_type '{$sourceType}' for document extraction.");
    }

    /**
     * Upload a PDF to the Gemini Files API and ask the model to extract its text.
     *
     * Gemini natively understands PDF files via the Files API — no server-side
     * PDF parser is required.
     *
     * @throws AiRequestFailedException
     */
    private function extractTextFromPdf(Lecture $lecture, string $documentPath): string
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);
        $file = $this->uploadDocument($lecture, $documentPath, 'application/pdf');

        try {
            [$result, $model] = $this->generateContentWithFallback(
                $this->summaryModels(),
                [
                    'systemInstruction' => [
                        'parts' => [[
                            'text' => 'You extract the full readable text from educational PDF documents. '
                                .'Return only the extracted text, preserving paragraph structure. '
                                .'Do not add commentary, headings not present in the original, or formatting.',
                        ]],
                    ],
                    'contents' => [[
                        'parts' => [
                            ['text' => 'Extract the complete text of this document. Preserve the original paragraph and section structure.'],
                            ['file_data' => [
                                'mime_type' => 'application/pdf',
                                'file_uri'  => $file['uri'],
                            ]],
                        ],
                    ]],
                ],
                timeout: $this->generateTimeout(),
                context: 'PDF text extraction',
                lecture: $lecture,
            );
        } finally {
            $this->deleteFile($file['name']);
        }

        $this->logRequest($lecture, $model, $this->tokensUsed($result), $this->elapsedMs($startTime), $result);

        $text = trim($this->stripCodeFence($this->extractText($result)));

        if ($text === '') {
            throw new AiRequestFailedException('Gemini returned empty text for the PDF.');
        }

        return $text;
    }

    /**
     * Upload a non-audio document (PDF, etc.) to the Gemini Files API.
     *
     * @return array{name: string, uri: string, mimeType: string}
     */
    private function uploadDocument(Lecture $lecture, string $storagePath, string $mimeType): array
    {
        $path = Storage::disk('private')->path($storagePath);
        $size = Storage::disk('private')->size($storagePath);
        $displayName = basename($storagePath);

        $start = Http::timeout(60)
            ->withHeaders([
                'x-goog-api-key'                        => $this->apiKey,
                'X-Goog-Upload-Protocol'                => 'resumable',
                'X-Goog-Upload-Command'                 => 'start',
                'X-Goog-Upload-Header-Content-Length'   => (string) $size,
                'X-Goog-Upload-Header-Content-Type'     => $mimeType,
            ])
            ->post($this->baseUrl().'/upload/v1beta/files', [
                'file' => ['display_name' => $displayName],
            ]);

        if ($start->failed()) {
            $this->fail('document upload could not be started', $lecture, $start->body(), $start->status());
        }

        $uploadUrl = $start->header('X-Goog-Upload-URL');

        if (blank($uploadUrl)) {
            $this->fail('document upload URL was missing from the response', $lecture, $start->body());
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            $this->fail('document file could not be opened', $lecture, $path);
        }

        try {
            $upload = Http::timeout(600)
                ->withHeaders([
                    'Content-Length'            => (string) $size,
                    'X-Goog-Upload-Offset'      => '0',
                    'X-Goog-Upload-Command'     => 'upload, finalize',
                ])
                ->withBody($handle, $mimeType)
                ->post($uploadUrl);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        if ($upload->failed()) {
            $this->fail('document upload failed', $lecture, $upload->body(), $upload->status());
        }

        $file = $upload->json('file', []);

        if (blank($file['name'] ?? null) || blank($file['uri'] ?? null)) {
            $this->fail('document upload returned no file handle', $lecture, $upload->body());
        }

        try {
            $this->awaitActiveFile($file, $lecture);
        } catch (AiRequestFailedException $e) {
            $this->deleteFile($file['name']);
            throw $e;
        }

        return [
            'name'     => $file['name'],
            'uri'      => $file['uri'],
            'mimeType' => $file['mimeType'] ?? $mimeType,
        ];
    }

    // -------------------------------------------------------------------------
    // Audio transcription
    // -------------------------------------------------------------------------

    public function transcribe(Lecture $lecture): string
    {
        $this->ensureApiKeyConfigured();

        // Recordings longer than the model accepts in one request (1 hour; verified exact only up to about 31 minutes) go through
        // persistent chunks. Shorter ones keep the single-request path.
        if ($this->shouldTranscribeInChunks($lecture)) {
            return $this->transcribeInChunks($lecture);
        }

        $startTime = microtime(true);
        $file = $this->reusableUpload($lecture) ?? $this->uploadAudio($lecture);

        try {
            [$transcript, $result, $model] = $this->transcribeFileWithFallback($lecture, $file);
        } catch (AiRateLimitedException|AiQuotaExhaustedException|ConnectionException $e) {
            // Transient or quota failures are retried later (or by hand). Keep the
            // uploaded file so the retry reuses it instead of sending the audio again.
            $this->rememberUpload($lecture, $file);

            throw $e;
        } catch (\Throwable $e) {
            $this->forgetUpload($lecture);
            $this->deleteFile($file['name']);

            throw $e;
        }

        $this->forgetUpload($lecture);
        $this->deleteFile($file['name']);

        $this->recordTranscriptionUsage($lecture, $model, $result, $this->elapsedMs($startTime), $lecture->duration_seconds);

        return $transcript;
    }

    private function uploadCacheKey(Lecture $lecture): string
    {
        return 'gemini-upload:'.$lecture->id;
    }

    /** @param  array{name: string, uri: string, mimeType: string}  $file */
    private function rememberUpload(Lecture $lecture, array $file): void
    {
        // Files API uploads expire after 48 hours on their own; stay well inside that.
        Cache::put($this->uploadCacheKey($lecture), $file, now()->addHours(40));
    }

    private function forgetUpload(Lecture $lecture): void
    {
        Cache::forget($this->uploadCacheKey($lecture));
    }

    /**
     * A previously uploaded file for this lecture, only when Google still reports it ACTIVE.
     * Anything else (expired, other key/project, network trouble) means: upload afresh.
     *
     * @return array{name: string, uri: string, mimeType: string}|null
     */
    private function reusableUpload(Lecture $lecture): ?array
    {
        $file = Cache::get($this->uploadCacheKey($lecture));

        if (! is_array($file) || blank($file['name'] ?? null) || blank($file['uri'] ?? null)) {
            return null;
        }

        try {
            $response = Http::timeout(30)
                ->withHeaders(['x-goog-api-key' => $this->apiKey])
                ->get($this->baseUrl().'/v1beta/'.$file['name']);

            if ($response->successful() && $response->json('state') === 'ACTIVE') {
                return [
                    'name' => (string) $file['name'],
                    'uri' => (string) $file['uri'],
                    'mimeType' => (string) ($file['mimeType'] ?? $this->transcriptionMimeType($lecture)),
                ];
            }
        } catch (\Throwable $e) {
            // Fall through to a fresh upload.
        }

        $this->forgetUpload($lecture);

        return null;
    }

    public function summarize(Lecture $lecture, string $transcript): array
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);

        $courseContext = '';
        if ($lecture->use_course_context && $lecture->course) {
            $courseContext = "Course: {$lecture->course->name}. ";
        }

        $languageInstruction = $this->summaryLanguageInstruction($lecture);

        $prompt = "Summarize the following lecture transcript into a comprehensive Markdown summary.

{$courseContext}Title: {$lecture->title}

Output language: {$languageInstruction}

Transcript:
{$transcript}

Provide a well-structured summary with:
- Key topics and main points
- Important concepts explained
- Key terms and definitions
- Summary sections

Format in clean Markdown.";

        [$result, $model] = $this->generateContentWithFallback(
            $this->summaryModels(),
            [
                'systemInstruction' => [
                    'parts' => [[
                        'text' => 'You are an expert educational content summarizer. '
                            .'Respond with Markdown only. Do not wrap the response in a code fence.',
                    ]],
                ],
                'contents' => [[
                    'parts' => [['text' => $prompt]],
                ]],
            ],
            timeout: $this->generateTimeout(),
            context: 'summarization',
            lecture: $lecture,
        );

        $tokensUsed = $this->tokensUsed($result);
        $this->logRequest($lecture, $model, $tokensUsed, $this->elapsedMs($startTime), $result);

        $content = $this->stripCodeFence($this->extractText($result));

        // An empty summary must fail the lecture (retryable) instead of being saved as a blank page.
        if ($content === '') {
            throw new AiRequestFailedException('Gemini returned an empty summary');
        }

        return [
            'content' => $content,
            'tokens_used' => $tokensUsed,
            'model' => $model,
        ];
    }

    /**
     * @return array<int, array{front: string, back: string}>
     */
    public function generateFlashcards(Lecture $lecture, string $transcript): array
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);

        $prompt = "Generate 8-15 flashcards based on this lecture transcript. Each flashcard should test understanding of key concepts.

Transcript:
{$transcript}

Rules:
- Questions should be clear and specific
- Answers should be concise but complete
- Cover main topics and key terms
- Difficulty should be appropriate for university level";

        try {
            [$result, $model] = $this->generateContentWithFallback(
                $this->summaryModels(),
                [
                    'systemInstruction' => [
                        'parts' => [['text' => 'You are an expert at creating educational flashcards.']],
                    ],
                    'contents' => [[
                        'parts' => [['text' => $prompt]],
                    ]],
                    // A response schema makes the model emit parseable JSON directly,
                    // rather than prose we would have to fish an array out of.
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                        'responseSchema' => [
                            'type' => 'ARRAY',
                            'items' => [
                                'type' => 'OBJECT',
                                'properties' => [
                                    'front' => ['type' => 'STRING'],
                                    'back' => ['type' => 'STRING'],
                                ],
                                'required' => ['front', 'back'],
                            ],
                        ],
                    ],
                ],
                timeout: $this->generateTimeout(),
                context: 'flashcard generation',
                lecture: $lecture,
            );
        } catch (AiRequestFailedException|ConnectionException $e) {
            // Flashcards are a nice-to-have, and the transcript and summary are
            // already saved by this point, so never fail the lecture over them.
            Log::warning('Gemini flashcard generation failed', [
                'lecture_id' => $lecture->id,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $this->logRequest($lecture, $model, $this->tokensUsed($result), $this->elapsedMs($startTime), $result);

        $cards = json_decode($this->extractText($result), true);

        if (! is_array($cards)) {
            Log::warning('Gemini returned unparseable flashcards', ['lecture_id' => $lecture->id]);

            return [];
        }

        return array_values(array_filter(
            $cards,
            fn ($card) => is_array($card) && filled($card['front'] ?? null) && filled($card['back'] ?? null)
        ));
    }

    /**
     * Builds multiple-choice questions from arbitrary study material.
     *
     * Unlike the lecture pipeline this takes raw text, because a quiz can be
     * generated from a single summary or from a folder of collected snippets.
     *
     * @return array<int, array{question: string, options: array<int, string>, correct_index: int, explanation: string}>
     *
     * @throws AiRequestFailedException
     */
    public function generateQuizQuestions(string $content, int $count = 8, ?Lecture $lecture = null, ?string $language = null): array
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);

        $prompt = "Write exactly {$count} multiple-choice questions that test understanding of the study material below.

Study material:
{$content}

Rules:
- Exactly four options per question, all plausible
- Exactly one option is correct
- correct_index is the zero-based index of the correct option
- Vary which position holds the correct option
- The explanation says why the correct option is right, in one or two sentences
- Questions must be answerable from the material alone
- Difficulty appropriate for university level".(($r = \App\Support\AiLanguage::rule($language)) !== '' ? "\n- {$r}" : '');

        [$result, $model] = $this->generateContentWithFallback(
            $this->summaryModels(),
            [
                'systemInstruction' => [
                    'parts' => [['text' => 'You are an expert at writing university-level multiple-choice assessment questions.']],
                ],
                'contents' => [[
                    'parts' => [['text' => $prompt]],
                ]],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'responseSchema' => [
                        'type' => 'ARRAY',
                        'items' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'question' => ['type' => 'STRING'],
                                'options' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                                'correct_index' => ['type' => 'INTEGER'],
                                'explanation' => ['type' => 'STRING'],
                            ],
                            'required' => ['question', 'options', 'correct_index', 'explanation'],
                        ],
                    ],
                ],
            ],
            timeout: $this->interactiveTimeout(),
            context: 'quiz generation',
            lecture: $lecture,
        );

        $this->logRequest($lecture, $model, $this->tokensUsed($result), $this->elapsedMs($startTime), $result);

        $decoded = json_decode($this->extractText($result), true);

        if (! is_array($decoded)) {
            throw new AiRequestFailedException('Gemini returned unparseable quiz questions');
        }

        $questions = array_values(array_filter(array_map(
            fn ($question) => $this->normalizeQuizQuestion($question),
            $decoded
        )));

        if ($questions === []) {
            throw new AiRequestFailedException('Gemini returned no usable quiz questions');
        }

        return array_slice($questions, 0, max(1, $count));
    }

    public function generateGlossary(string $content, int $count = 12, ?Lecture $lecture = null): array
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);

        $prompt = "Extract up to {$count} key glossary terms from the study material below.

Study material:
{$content}

Rules:
- Only terms that actually appear in or are directly implied by the material
- The definition is one or two clear sentences, in the same language as the material
- No duplicate terms
- Order the terms as they appear in the material";

        [$result, $model] = $this->generateContentWithFallback(
            $this->summaryModels(),
            [
                'systemInstruction' => [
                    'parts' => [['text' => 'You build concise study glossaries from university lecture material.']],
                ],
                'contents' => [[
                    'parts' => [['text' => $prompt]],
                ]],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'responseSchema' => [
                        'type' => 'ARRAY',
                        'items' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'term' => ['type' => 'STRING'],
                                'definition' => ['type' => 'STRING'],
                            ],
                            'required' => ['term', 'definition'],
                        ],
                    ],
                ],
            ],
            timeout: $this->interactiveTimeout(),
            context: 'glossary generation',
            lecture: $lecture,
        );

        $this->logRequest($lecture, $model, $this->tokensUsed($result), $this->elapsedMs($startTime), $result);

        $decoded = json_decode($this->extractText($result), true);

        if (! is_array($decoded)) {
            throw new AiRequestFailedException('Gemini returned an unparseable glossary');
        }

        $terms = $this->normalizeGlossary($decoded);

        if ($terms === []) {
            throw new AiRequestFailedException('Gemini returned no usable glossary terms');
        }

        return $terms;
    }

    public function answerQuestion(string $content, string $question, ?string $selection = null, ?Lecture $lecture = null): string
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);

        $passage = blank($selection)
            ? ''
            : "\n\nThe student highlighted this passage:\n\"{$selection}\"";

        $prompt = "Study material:\n{$content}{$passage}\n\nStudent question:\n{$question}";

        [$result, $model] = $this->generateContentWithFallback(
            $this->summaryModels(),
            [
                'systemInstruction' => [
                    'parts' => [['text' => 'You are a patient study tutor. Answer using the study material provided. Be concise (at most three short paragraphs), use plain language, and say clearly when the material does not contain the answer. Reply in the same language as the question.']],
                ],
                'contents' => [[
                    'parts' => [['text' => $prompt]],
                ]],
            ],
            timeout: $this->interactiveTimeout(),
            context: 'ask ai',
            lecture: $lecture,
        );

        $this->logRequest($lecture, $model, $this->tokensUsed($result), $this->elapsedMs($startTime), $result);

        $answer = trim($this->stripCodeFence($this->extractText($result)));

        if ($answer === '') {
            throw new AiRequestFailedException('Gemini returned an empty answer');
        }

        return $answer;
    }

    /**
     * Answer a follow-up question using prior conversation turns as multi-turn context.
     *
     * @param  array<int, array{role: string, text: string}>  $priorTurns
     */
    public function answerQuestionWithContext(string $content, string $question, array $priorTurns, ?string $selection = null, ?Lecture $lecture = null): string
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);

        $passage = blank($selection) ? '' : "\n\nThe student highlighted this passage:\n\"{$selection}\"";
        $contextPrefix = "Study material:\n{$content}{$passage}\n\n";

        // Build multi-turn contents array.
        $contents = [];

        // The first user turn carries the full study material as context.
        // Subsequent turns are plain conversation exchanges.
        foreach ($priorTurns as $i => $turn) {
            $geminiRole = $turn['role'] === 'assistant' ? 'model' : 'user';
            $text = $i === 0 ? $contextPrefix . $turn['text'] : $turn['text'];
            $contents[] = ['role' => $geminiRole, 'parts' => [['text' => $text]]];
        }

        // Append the new question. If there were no prior turns, prepend context.
        $newText = empty($priorTurns) ? $contextPrefix . $question : $question;
        $contents[] = ['role' => 'user', 'parts' => [['text' => $newText]]];

        [$result, $model] = $this->generateContentWithFallback(
            $this->summaryModels(),
            [
                'systemInstruction' => [
                    'parts' => [['text' => 'You are a patient study tutor. Answer using the study material provided. Be concise (at most three short paragraphs), use plain language, and say clearly when the material does not contain the answer. Reply in the same language as the question.']],
                ],
                'contents' => $contents,
            ],
            timeout: $this->interactiveTimeout(),
            context: 'ask ai with context',
            lecture: $lecture,
        );

        $this->logRequest($lecture, $model, $this->tokensUsed($result), $this->elapsedMs($startTime), $result);

        $answer = trim($this->stripCodeFence($this->extractText($result)));

        if ($answer === '') {
            throw new AiRequestFailedException('Gemini returned an empty answer');
        }

        return $answer;
    }

    /**
     * Rewrite a passage according to a student instruction.
     *
     * @return array{original: string, proposed: string}
     *
     * @throws AiRequestFailedException
     */
    public function rewritePassage(string $passage, string $instruction, ?Lecture $lecture = null): array
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);

        $prompt = "Passage:\n{$passage}\n\nInstruction:\n{$instruction}";

        [$result, $model] = $this->generateContentWithFallback(
            $this->summaryModels(),
            [
                'systemInstruction' => [
                    'parts' => [['text' => 'You are a writing assistant helping a student improve their notes. When given a passage and an instruction, return ONLY a JSON object (no markdown, no code fences): {"original": "<exact original>", "proposed": "<improved version>"}. Preserve the original meaning and language. Do not add extra keys.']],
                ],
                'contents' => [
                    ['parts' => [['text' => $prompt]]],
                ],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'responseSchema' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'original' => ['type' => 'STRING'],
                            'proposed' => ['type' => 'STRING'],
                        ],
                        'required' => ['original', 'proposed'],
                    ],
                ],
            ],
            timeout: $this->interactiveTimeout(),
            context: 'rewrite passage',
            lecture: $lecture,
        );

        $this->logRequest($lecture, $model, $this->tokensUsed($result), $this->elapsedMs($startTime), $result);

        $raw = trim($this->stripCodeFence($this->extractText($result)));
        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || blank($decoded['original'] ?? null) || blank($decoded['proposed'] ?? null)) {
            throw new AiRequestFailedException('Gemini returned an unexpected rewrite response');
        }

        return [
            'original' => (string) $decoded['original'],
            'proposed' => (string) $decoded['proposed'],
        ];
    }

    /**
     * Suggest a chart from study material.
     * Returns null when no suitable quantitative data is found.
     *
     * @return array{type: string, title: string, labels: array<int, string>, data: array<int, float|int>}|null
     *
     * @throws AiRequestFailedException
     */
    public function suggestGraph(string $content, ?string $selection = null, ?Lecture $lecture = null): ?array
    {
        $this->ensureApiKeyConfigured();

        $startTime = microtime(true);

        $source = blank($selection) ? $content : $selection;
        $prompt = "Study material:\n{$source}\n\nIf this content contains numeric data suitable for a chart, extract it. Return ONLY a JSON object: {\"type\":\"bar\",\"title\":\"...\",\"labels\":[...],\"data\":[...]}. If no suitable data exists, return {\"type\":null}.";

        [$result, $model] = $this->generateContentWithFallback(
            $this->summaryModels(),
            [
                'systemInstruction' => [
                    'parts' => [['text' => 'You are a data visualization assistant for student notes. Extract quantitative data for a simple chart (bar, line, or pie). Keep labels short. Return null type if no numeric data exists.']],
                ],
                'contents' => [
                    ['parts' => [['text' => $prompt]]],
                ],
            ],
            timeout: $this->interactiveTimeout(),
            context: 'suggest graph',
            lecture: $lecture,
        );

        $this->logRequest($lecture, $model, $this->tokensUsed($result), $this->elapsedMs($startTime), $result);

        $raw = trim($this->stripCodeFence($this->extractText($result)));
        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || ($decoded['type'] ?? null) === null) {
            return null;
        }

        $type = in_array($decoded['type'], ['bar', 'line', 'pie'], true) ? $decoded['type'] : 'bar';
        $labels = array_values(array_filter(array_map('strval', (array) ($decoded['labels'] ?? []))));
        $rawData = (array) ($decoded['data'] ?? []);
        $data = array_values(array_map(fn ($v) => is_numeric($v) ? (float) $v : 0.0, $rawData));

        if (empty($labels) || empty($data)) {
            return null;
        }

        return [
            'type'   => $type,
            'title'  => (string) ($decoded['title'] ?? 'Chart'),
            'labels' => $labels,
            'data'   => $data,
        ];
    }

    /**
     * @param  array<int, mixed>  $decoded
     * @return array<int, array{term: string, definition: string}>
     */
    private function normalizeGlossary(array $decoded): array
    {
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

        return $terms;
    }

    /**
     * Drops questions the model got structurally wrong rather than persisting a
     * quiz with an unanswerable or mis-keyed item.
     *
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

    /**
     * @param  array{name: string, uri: string, mimeType: string}  $file
     * @return array{0: string, 1: array<string, mixed>, 2: string}
     */
    private function transcribeFileWithFallback(Lecture $lecture, array $file): array
    {
        $models = $this->transcribeModels();
        $lastException = null;

        foreach ($models as $index => $model) {
            try {
                [$transcript, $result] = $this->transcribeFileWithModel($model, $lecture, $file);

                return [$transcript, $result, $model];
            } catch (AiRateLimitedException|AiQuotaExhaustedException|AiEmptyTranscriptionException|AiModelUnavailableException|AiInputRejectedException $e) {
                $lastException = $e;

                if (! isset($models[$index + 1])) {
                    break;
                }

                $message = match (true) {
                    $e instanceof AiEmptyTranscriptionException => 'Gemini transcription model returned empty text, trying fallback model',
                    $e instanceof AiModelUnavailableException => 'Gemini transcription model retired or unavailable, trying fallback model',
                    $e instanceof AiInputRejectedException => 'Gemini transcribe model rejected this audio, trying a general model',
                    default => 'Gemini transcription model unavailable, trying fallback model',
                };

                Log::warning($message, [
                    'lecture_id' => $lecture->id,
                    'model' => $model,
                    'fallback_model' => $models[$index + 1],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($lastException instanceof AiEmptyTranscriptionException) {
            throw new AiRequestFailedException('Gemini could not transcribe this audio after trying all configured transcription models. The recording may be silent, muted, or unsupported.', 0, $lastException);
        }

        throw $lastException ?? new AiRequestFailedException('Gemini transcription failed before a model could run.');
    }

    /**
     * @param  array{name: string, uri: string, mimeType: string}  $file
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function transcribeFileWithModel(string $model, Lecture $lecture, array $file): array
    {
        $result = $this->isTranscribeInteractionModel($model)
            ? $this->transcribeViaInteractions($model, $lecture, $file)
            : $this->generateContent(
                $model,
                [
                    'systemInstruction' => [
                        'parts' => [[
                            'text' => 'You transcribe university lecture recordings verbatim. '
                                .(config('media.transcription.timestamps')
                                    ? 'Return only the transcript text. Start every paragraph with a time marker [mm:ss] (or [h:mm:ss] after one hour) giving when it begins, counted from the start of the audio you are given. No other commentary, headings or speaker labels.'
                                    : 'Return only the transcript text, with no commentary, headings, timestamps or speaker labels.'),
                        ]],
                    ],
                    'contents' => [[
                        'parts' => [
                            ['text' => $this->transcribeInstruction($lecture)],
                            ['file_data' => [
                                'mime_type' => $file['mimeType'],
                                'file_uri' => $file['uri'],
                            ]],
                        ],
                    ]],
                ],
                timeout: 900,
                context: 'transcription',
                lecture: $lecture,
            );

        $transcript = trim($this->isTranscribeInteractionModel($model)
            ? $this->extractInteractionText($result)
            : $this->extractText($result));

        if ($transcript === '') {
            throw new AiEmptyTranscriptionException('Gemini transcription returned empty text');
        }

        return [$transcript, $result];
    }

    /**
     * @param  array{name: string, uri: string, mimeType: string}  $file
     * @return array<string, mixed>
     */
    private function transcribeViaInteractions(string $model, Lecture $lecture, array $file): array
    {
        $transcriptionConfig = [
            'mode' => [
                'type' => 'verbatim',
            ],
        ];

        if ($languageCode = $this->transcriptionLanguageCode($lecture)) {
            $transcriptionConfig['language_codes'] = [$languageCode];
        }

        $response = Http::timeout(900)
            ->withHeaders(['x-goog-api-key' => $this->apiKey])
            ->post($this->baseUrl().'/v1beta/interactions', [
                'model' => $model,
                'input' => [[
                    'type' => 'audio',
                    'uri' => $file['uri'],
                    'mime_type' => $file['mimeType'],
                ]],
                'generation_config' => [
                    'transcription_config' => $transcriptionConfig,
                ],
            ]);

        if ($response->failed()) {
            // Say exactly what was sent: a bare "Invalid input received" from
            // Google is useless without the mime type and language beside it.
            $inputs = [
                'model' => $model,
                'mime_type' => $file['mimeType'],
                'language_code' => $transcriptionConfig['language_codes'][0] ?? null,
                'audio_size' => $lecture->audio_size,
                'duration_seconds' => $lecture->duration_seconds,
            ];

            if ($response->status() === 400) {
                Log::error('Gemini transcribe model rejected the input', ['lecture_id' => $lecture->id, 'response' => $response->body()] + $inputs);

                if ($this->isInputTokenLimitResponse($response->body())) {
                    throw new AiInputTooLargeException('Gemini transcription input is too large (HTTP 400)');
                }

                throw new AiInputRejectedException('Gemini transcription failed (HTTP 400)'.$this->providerReason($response->body()));
            }

            $this->fail('transcription failed', $lecture, $response->body(), $response->status(), $inputs);
        }

        $result = $response->json();

        return is_array($result) ? $result : [];
    }

    /**
     * @param  array<int, string>  $models
     * @param  array<string, mixed>  $payload
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function generateContentWithFallback(array $models, array $payload, int $timeout, string $context, ?Lecture $lecture): array
    {
        $lastException = null;

        foreach ($models as $index => $model) {
            try {
                return [
                    $this->generateContent($model, $payload, $timeout, $context, $lecture),
                    $model,
                ];
            } catch (AiRateLimitedException|AiQuotaExhaustedException|AiModelUnavailableException $e) {
                $lastException = $e;

                if (! isset($models[$index + 1])) {
                    break;
                }

                $message = $e instanceof AiModelUnavailableException
                    ? 'Gemini model retired or unavailable, trying fallback model'
                    : 'Gemini model unavailable, trying fallback model';

                Log::warning($message, [
                    'lecture_id' => $lecture?->id,
                    'context' => $context,
                    'model' => $model,
                    'fallback_model' => $models[$index + 1],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        throw $lastException ?? new AiRequestFailedException("Gemini {$context} failed before a model could run.");
    }

    /**
     * Uploads the lecture audio through the resumable Files API and waits for
     * it to become usable.
     *
     * Lecture uploads are allowed up to 500 MB, well past the 100 MB ceiling
     * for inline data, so this is the only viable path. The handle is streamed
     * rather than read into memory.
     *
     * @return array{name: string, uri: string, mimeType: string}
     */
    private function uploadAudio(Lecture $lecture): array
    {
        return $this->uploadAudioFile(
            $lecture,
            Storage::disk('private')->path($lecture->audio_path),
            $this->transcriptionMimeType($lecture),
        );
    }

    /** @return array{name: string, uri: string, mimeType: string} */
    private function uploadAudioFile(Lecture $lecture, string $path, string $mimeType): array
    {
        $size = filesize($path);

        $start = Http::timeout(60)
            ->withHeaders([
                'x-goog-api-key' => $this->apiKey,
                'X-Goog-Upload-Protocol' => 'resumable',
                'X-Goog-Upload-Command' => 'start',
                'X-Goog-Upload-Header-Content-Length' => (string) $size,
                'X-Goog-Upload-Header-Content-Type' => $mimeType,
            ])
            ->post($this->baseUrl().'/upload/v1beta/files', [
                'file' => ['display_name' => basename($path)],
            ]);

        if ($start->failed()) {
            $this->fail('audio upload could not be started', $lecture, $start->body(), $start->status());
        }

        $uploadUrl = $start->header('X-Goog-Upload-URL');

        if (blank($uploadUrl)) {
            $this->fail('audio upload URL was missing from the response', $lecture, $start->body());
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            $this->fail('audio file could not be opened', $lecture, $path);
        }

        try {
            $upload = Http::timeout(900)
                ->withHeaders([
                    'Content-Length' => (string) $size,
                    'X-Goog-Upload-Offset' => '0',
                    'X-Goog-Upload-Command' => 'upload, finalize',
                ])
                ->withBody($handle, $mimeType)
                ->post($uploadUrl);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        if ($upload->failed()) {
            $this->fail('audio upload failed', $lecture, $upload->body(), $upload->status());
        }

        $file = $upload->json('file', []);

        if (blank($file['name'] ?? null) || blank($file['uri'] ?? null)) {
            $this->fail('audio upload returned no file handle', $lecture, $upload->body());
        }

        try {
            $this->awaitActiveFile($file, $lecture);
        } catch (AiRequestFailedException $e) {
            $this->deleteFile($file['name']);

            throw $e;
        }

        return [
            'name' => $file['name'],
            'uri' => $file['uri'],
            'mimeType' => $file['mimeType'] ?? $mimeType,
        ];
    }

    /**
     * @param  array<string, mixed>  $file
     */
    private function awaitActiveFile(array $file, Lecture $lecture): void
    {
        $state = $file['state'] ?? 'ACTIVE';

        $attempts = (int) config('services.gemini.file_poll_attempts', 180);
        $seconds = (int) config('services.gemini.file_poll_seconds', 5);

        for ($attempt = 0; $state === 'PROCESSING' && $attempt < $attempts; $attempt++) {
            Sleep::for($seconds)->seconds();

            $response = Http::timeout(30)
                ->withHeaders(['x-goog-api-key' => $this->apiKey])
                ->get($this->baseUrl().'/v1beta/'.$file['name']);

            if ($response->failed()) {
                $this->fail('audio upload status could not be read', $lecture, $response->body(), $response->status());
            }

            $state = $response->json('state', 'PROCESSING');
        }

        if ($state !== 'ACTIVE') {
            $this->fail("audio upload was not processed in time (state: {$state})", $lecture, '');
        }
    }

    private function deleteFile(string $name): void
    {
        try {
            Http::timeout(30)
                ->withHeaders(['x-goog-api-key' => $this->apiKey])
                ->delete($this->baseUrl().'/v1beta/'.$name);
        } catch (\Throwable $e) {
            // Uploads expire after 48 hours on their own, so a failed cleanup
            // must not fail the lecture.
            Log::warning('Could not delete Gemini upload', ['file' => $name, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function generateContent(string $model, array $payload, int $timeout, string $context, ?Lecture $lecture): array
    {
        $this->ensureApiKeyConfigured();

        $response = Http::timeout($timeout)
            ->withHeaders(['x-goog-api-key' => $this->apiKey])
            ->post($this->baseUrl()."/v1beta/models/{$model}:generateContent", $payload);

        if ($response->failed()) {
            $this->fail($context.' failed', $lecture, $response->body(), $response->status());
        }

        $result = $response->json();

        if ($blockReason = data_get($result, 'promptFeedback.blockReason')) {
            $this->fail($context." was blocked ({$blockReason})", $lecture, $response->body());
        }

        $result = is_array($result) ? $result : [];

        // A candidate cut off by the safety filter carries no usable text, so
        // report it as a block instead of an "empty" answer.
        $finishReason = (string) data_get($result, 'candidates.0.finishReason', '');

        if (in_array($finishReason, ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII', 'IMAGE_SAFETY'], true)) {
            $this->fail($context." was blocked ({$finishReason})", $lecture, $response->body());
        }

        return $result;
    }

    /**
     * Concatenates the text parts of the first candidate, skipping the
     * reasoning parts that thinking models include alongside the answer.
     *
     * @param  array<string, mixed>  $result
     */
    private function extractText(array $result): string
    {
        $parts = data_get($result, 'candidates.0.content.parts', []);

        if (! is_array($parts)) {
            return '';
        }

        $text = '';

        foreach ($parts as $part) {
            // A malformed part (not an object, or a non-string text) is skipped
            // rather than raising an array-to-string ErrorException.
            if (! is_array($part) || ($part['thought'] ?? false) === true) {
                continue;
            }

            $text .= is_string($part['text'] ?? null) ? $part['text'] : '';
        }

        return $text;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function tokensUsed(array $result): int
    {
        return (int) data_get($result, 'usageMetadata.totalTokenCount', 0);
    }

    /**
     * The MIME type to declare when handing audio to Gemini.
     *
     * WebM and MP4 are containers, and finfo cannot tell an audio-only file from one
     * with a video track, so a browser recording is detected as `video/webm`. Declaring
     * that makes Gemini tokenise the upload as VIDEO — roughly 290 tokens per second
     * against 32 for audio, a ~9x bill for frames that do not exist. We only ever want
     * the audio track here, so ask for it explicitly.
     */
    private function transcriptionMimeType(Lecture $lecture): string
    {
        $mimeType = (string) $lecture->audio_mime;

        return match ($mimeType) {
            'video/webm' => 'audio/webm',
            'video/mp4' => 'audio/mp4',
            'application/ogg' => 'audio/ogg',
            default => $mimeType,
        };
    }

    /**
     * @return array<int, string>
     */
    private function transcribeModels(): array
    {
        $models = $this->modelList(
            $this->transcribeModel,
            config('services.gemini.transcribe_fallback_models', '')
        );

        if ((bool) config('services.gemini.transcribe_allow_general_fallback', false)) {
            return $models;
        }

        // Falling back from a transcription model to a general chat model changes the
        // price per audio minute, so it is opt-in. The configured primary is always kept.
        return array_values(array_filter(
            $models,
            fn ($model, $index) => $index === 0 || $this->isTranscribeInteractionModel($model),
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /**
     * @return array<int, string>
     */
    private function summaryModels(): array
    {
        return $this->modelList(
            $this->summaryModel,
            config('services.gemini.summary_fallback_models', '')
        );
    }

    /**
     * @return array<int, string>
     */
    private function modelList(string $primary, mixed $fallbacks): array
    {
        $models = array_merge([$primary], $this->normalizeModelList($fallbacks));

        return array_values(array_unique(array_filter(
            array_map(fn ($model) => trim((string) $model), $models),
            fn ($model) => $model !== '',
        )));
    }

    /**
     * @return array<int, string>
     */
    private function normalizeModelList(mixed $models): array
    {
        if (is_string($models)) {
            return explode(',', $models);
        }

        if (is_array($models)) {
            return $models;
        }

        return [];
    }

    private function isTranscribeInteractionModel(string $model): bool
    {
        return str_contains($model, 'transcribe')
            && ! str_contains($model, 'transcribe-live');
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function extractInteractionText(array $result): string
    {
        if (is_scalar($result['output_text'] ?? null)) {
            return (string) $result['output_text'];
        }

        $text = '';

        foreach ((array) ($result['steps'] ?? []) as $step) {
            if (! is_array($step)) {
                continue;
            }

            foreach ((array) ($step['content'] ?? []) as $content) {
                if (! is_array($content)) {
                    continue;
                }

                if (($content['type'] ?? null) === 'text' && is_scalar($content['text'] ?? null)) {
                    $text .= $content['text'];
                }
            }
        }

        return $text;
    }

    private function transcribeInstruction(Lecture $lecture): string
    {
        $name = $this->languageName($lecture);

        $stamps = config('media.transcription.timestamps')
            ? ' Begin each paragraph (roughly every 30 to 60 seconds) with a [mm:ss] marker relative to the start of this audio.'
            : '';

        if ($name === null) {
            return 'Transcribe this lecture recording in its original spoken language.'.$stamps;
        }

        return 'Transcribe this lecture recording. The audio is in '.$name.'.'.$stamps;
    }

    /** Display name for a known code, the typed name for anything else, null for auto. */
    private function languageName(Lecture $lecture): ?string
    {
        $language = trim((string) $lecture->language);

        if ($language === '' || $language === 'auto') {
            return null;
        }

        return self::LANGUAGE_NAMES[$language] ?? $language;
    }

    private function transcriptionLanguageCode(Lecture $lecture): ?string
    {
        return self::LANGUAGE_CODES[$lecture->language] ?? null;
    }

    private function summaryLanguageInstruction(Lecture $lecture): string
    {
        if ($name = $this->languageName($lecture)) {
            return 'Write the entire summary in '.$name.'.';
        }

        return 'Write the summary in the same language as the transcript.';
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

    private function fail(string $message, ?Lecture $lecture, string $body, ?int $status = null, array $context = []): never
    {
        app(AiUsageRecorder::class)->record('gemini', 'unknown', (string) (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3)[2]['function'] ?? 'unknown'), $lecture, 0, [
            'status' => match (true) { $status === 429 => 'rate_limited', in_array($status, [500, 502, 503, 504], true) => 'unavailable', default => 'failed' },
        ]);

        Log::error('Gemini '.$message, [
            'lecture_id' => $lecture?->id,
            'status' => $status,
            'response' => $body,
        ] + $context);

        // The provider body stays in the log. The exception message is stored as the
        // lecture's user-visible failure_reason, so it must not carry raw provider JSON.
        $message = 'Gemini '.$message.($status ? " (HTTP {$status})" : '').$this->providerReason($body);

        // A 429 whose body names a per-day quota will not clear in minutes: no automatic retry.
        if ($status === 429 && $this->isDailyQuotaResponse($body)) {
            throw AiQuotaExhaustedException::make();
        }

        // 429/503 are capacity failures. Some 404s are retired model ids, which
        // are also worth trying against the next configured Gemini model.
        throw match ($status) {
            404 => $this->isModelUnavailableResponse($body)
                ? new AiModelUnavailableException($message)
                : new AiRequestFailedException($message),
            // 500/502/504 are transient upstream failures and take the same retryable path as 503.
            429 => new AiRateLimitedException($message),
            500, 502, 503, 504 => new AiProviderUnavailableException($message),
            default => new AiRequestFailedException($message),
        };
    }

    /**
     * Daily quota exhaustion, read only from Google's documented error structure:
     * error.status RESOURCE_EXHAUSTED plus a QuotaFailure violation whose quotaId names a
     * per-day limit (e.g. "...PerDay..."). Anything else (per-minute limits, bare 429s,
     * unparseable bodies) stays a temporary, bounded rate limit.
     */
    private function isDailyQuotaResponse(string $body): bool
    {
        $error = data_get(json_decode($body, true), 'error');

        if (! is_array($error) || ($error['status'] ?? null) !== 'RESOURCE_EXHAUSTED') {
            return false;
        }

        foreach ((array) ($error['details'] ?? []) as $detail) {
            foreach ((array) data_get($detail, 'violations', []) as $violation) {
                $quotaId = data_get($violation, 'quotaId');

                if (is_string($quotaId) && stripos($quotaId, 'PerDay') !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isModelUnavailableResponse(string $body): bool
    {
        $body = strtolower($body);

        return str_contains($body, 'model')
            && (
                str_contains($body, 'no longer available')
                || str_contains($body, 'not found for api version')
                || str_contains($body, 'use models/gemini-')
            );
    }

    /** @param array<string, mixed>|null $result raw provider response (for the token breakdown) */
    public function generateStageText(string $stage, string $systemPrompt, string $prompt, ?Lecture $lecture = null, bool $json = false): array
    {
        $this->ensureApiKeyConfigured();
        $start = microtime(true);
        $payload = [
            'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
            'contents' => [['parts' => [['text' => $prompt]]]],
        ];
        if ($json) {
            $payload['generationConfig'] = ['responseMimeType' => 'application/json'];
        }
        [$result, $model] = $this->generateContentWithFallback($this->summaryModels(), $payload, timeout: $this->generateTimeout(), context: 'pipeline.'.$stage, lecture: $lecture);
        $tokens = $this->tokensUsed($result);
        $thought = data_get($result, 'usageMetadata.thoughtsTokenCount');
        $input = data_get($result, 'usageMetadata.promptTokenCount');
        $output = data_get($result, 'usageMetadata.candidatesTokenCount');
        app(AiUsageRecorder::class)->record('gemini', $model, 'pipeline.'.$stage, $lecture, $this->elapsedMs($start), [
            'input' => $input === null ? null : (int) $input, 'output' => $output === null ? null : (int) $output,
            'thought' => $thought === null ? null : (int) $thought, 'total' => $tokens,
        ]);
        $text = $this->extractText($result);
        $text = $json ? trim($text) : $this->stripCodeFence($text);
        if ($text === '') {
            throw new AiRequestFailedException('Gemini returned an empty answer for stage '.$stage);
        }

        return ['text' => $text, 'tokens_used' => $tokens, 'model' => $model];
    }

    private function logRequest(?Lecture $lecture, string $model, int $tokensUsed, int $durationMs, ?array $result = null): void
    {
        $feature = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? 'unknown';
        $input = data_get($result, 'usageMetadata.promptTokenCount'); $output = data_get($result, 'usageMetadata.candidatesTokenCount');
        app(AiUsageRecorder::class)->record('gemini', $model, (string) $feature, $lecture, $durationMs, [
            'input' => $input === null ? null : (int) $input, 'output' => $output === null ? null : (int) $output, 'total' => $tokensUsed,
            'audio_seconds' => str_contains(strtolower((string) $feature), 'transcri') ? $lecture?->duration_seconds : null,
        ]);
    }
}
