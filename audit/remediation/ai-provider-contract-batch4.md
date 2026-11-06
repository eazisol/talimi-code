# AI provider stub contract (batch 4, Agent B)

Read by Agent G to build local stubs. Nothing in this file requires a live provider.
Reference stub (working, used by `e2e/specs/ai-summary.spec.ts`): `e2e/support/ai-stub.mjs`.

## 1. Configuration

| Setting | Env | Default | Notes |
| --- | --- | --- | --- |
| `services.gemini.base_url` | `GEMINI_BASE_URL` | `https://generativelanguage.googleapis.com` | trailing `/` is trimmed |
| `services.gemini.api_key` | `GEMINI_API_KEY` | empty | sent as header `x-goog-api-key` (Gemini does not reject empty key in code; set `stub-key`) |
| `services.gemini.generate_timeout` | `GEMINI_GENERATE_TIMEOUT` | 300 | seconds, interactive generateContent calls (summary, flashcards, quiz, glossary, Ask AI, assistant) |
| `services.gemini.summary_model` / `summary_fallback_models` | `GEMINI_SUMMARY_MODEL` / `GEMINI_SUMMARY_FALLBACK_MODELS` | `gemini-3.6-flash` / `gemini-3.6-flash,gemini-3.7-flash,gemini-3.5-flash` | tried in order on 429/503/retired-model 404 |
| `services.gemini.transcribe_model` / `transcribe_fallback_models` | `GEMINI_TRANSCRIBE_MODEL` / `GEMINI_TRANSCRIBE_FALLBACK_MODELS` | `gemini-3.5-transcribe` / see `.env.example` | |
| `services.gemini.file_poll_attempts` / `file_poll_seconds` | `GEMINI_FILE_POLL_ATTEMPTS` / `GEMINI_FILE_POLL_SECONDS` | 180 / 5 | set `1` / `1` against a stub |
| `services.openai.base_url` | `OPENAI_BASE_URL` | `https://api.openai.com/v1` | |
| `services.openai.api_key` | `OPENAI_API_KEY` | empty | `Authorization: Bearer`. Empty key fails fast (`OPENAI_API_KEY is not configured.`) |
| `services.openai.chat_timeout` | `OPENAI_CHAT_TIMEOUT` | 300 | |
| `services.summary_model` | `SUMMARY_MODEL` | `gemini` | `gemini` (default, also for unknown values) or `openai` |

Provider is chosen once per request in `AiService`; transcription and all text features use the same provider.

## 2. Gemini endpoints the backend calls

All URLs are `{GEMINI_BASE_URL}` + path. Every request carries `x-goog-api-key`.

### 2.1 `POST /v1beta/models/{model}:generateContent`

Used for summary, flashcards, quiz, glossary, Ask AI, assistant chat (and for transcription with non-"transcribe" models).

Request body (JSON):

```json
{
  "systemInstruction": { "parts": [{ "text": "..." }] },
  "contents": [{ "parts": [{ "text": "<prompt>" }] }],
  "generationConfig": {
    "responseMimeType": "application/json",
    "responseSchema": { "type": "ARRAY", "items": { "type": "OBJECT", "properties": { ... } } }
  }
}
```

`generationConfig` is present only for JSON features. How to tell the feature apart in a stub:

| Feature | Marker in request |
| --- | --- |
| Summary | no `generationConfig`; system text contains `expert educational content summarizer` |
| Ask AI / assistant | no `generationConfig`; system text contains `study tutor` |
| Flashcards | schema properties `front`, `back` |
| Quiz | schema properties `question`, `options`, `correct_index`, `explanation` |
| Glossary | schema properties `term`, `definition` |
| Transcription (generateContent models) | contents has a `file_data` part (`mime_type`, `file_uri`) |

Success response (what the code reads):

```json
{
  "candidates": [{ "content": { "role": "model", "parts": [{ "text": "..." }] }, "finishReason": "STOP" }],
  "usageMetadata": { "totalTokenCount": 1200 }
}
```

- Text = concatenation of `candidates[0].content.parts[*].text`, skipping parts with `"thought": true`.
- Summary, Ask AI: plain Markdown/plain text. A single wrapping code fence is stripped.
- Flashcards: JSON array `[{ "front": "", "back": "" }]`. Quiz: `[{ "question", "options": [4 strings], "correct_index": int|digit-string, "explanation" }]`. Glossary: `[{ "term", "definition" }]`.
- Items that are structurally wrong are dropped; zero usable items is a failure.

Failure behaviour the backend implements (what a stub should be able to emit):

| Stub response | Backend result |
| --- | --- |
| HTTP 429 or 503 (body `{"error":{"code":429,"message":"...","status":"RESOURCE_EXHAUSTED"}}`) | `AiRateLimitedException`; next model in the fallback list is tried first. Ask AI / quiz / glossary / assistant answer HTTP 429 `AI_RATE_LIMITED`. Lecture job treats it as a retryable provider outage |
| HTTP 404 whose body mentions a retired model (`no longer available`, `not found for api version`, `use models/gemini-`) | next model tried |
| other 4xx/5xx | `AiRequestFailedException`. Interactive endpoints answer HTTP 502 `AI_GENERATION_FAILED`; lecture job marks the lecture failed |
| HTTP 200 with `promptFeedback.blockReason` or `candidates[0].finishReason` in `SAFETY, PROHIBITED_CONTENT, BLOCKLIST, SPII, IMAGE_SAFETY` | failure (blocked), same mapping as above |
| HTTP 200 but empty text | summary / Ask AI: failure ("empty summary" / "empty answer"); quiz/glossary: "no usable" failure; flashcards: empty list (lecture still succeeds) |
| HTTP 200, invalid or truncated JSON for quiz/glossary | failure (502 to the client) |
| connection reset / read timeout (`GEMINI_GENERATE_TIMEOUT`) | `ConnectionException`: Ask AI / quiz / glossary / assistant answer 502; lecture job fails the attempt |

### 2.2 Files API (lecture audio, transcription only)

1. `POST /upload/v1beta/files` with headers `X-Goog-Upload-Protocol: resumable`, `X-Goog-Upload-Command: start`, `X-Goog-Upload-Header-Content-Length`, `X-Goog-Upload-Header-Content-Type`; JSON body `{"file":{"display_name":"..."}}`. Response: any 2xx with header **`X-Goog-Upload-URL`** = absolute URL of step 2 (the stub must point it at itself).
2. `POST {X-Goog-Upload-URL}` with headers `X-Goog-Upload-Offset: 0`, `X-Goog-Upload-Command: upload, finalize`, body = raw audio bytes. Response JSON: `{"file":{"name":"files/abc123","uri":"<absolute uri>","mimeType":"audio/mpeg","state":"ACTIVE"}}`.
3. If `state` is `PROCESSING`: `GET /v1beta/files/abc123` repeatedly (sleeps `GEMINI_FILE_POLL_SECONDS` between polls, up to `GEMINI_FILE_POLL_ATTEMPTS`) until response JSON `{"state":"ACTIVE"}`. Any other terminal state, or running out of attempts, fails the lecture.
4. `DELETE /v1beta/files/abc123` after transcription (errors ignored).

### 2.3 `POST /v1beta/interactions` (only for model ids starting with the transcribe family, default `gemini-3.5-transcribe`)

Request: `{"model":"...","input":[{"type":"audio","uri":"...","mime_type":"..."}],"generation_config":{"transcription_config":{"mode":{"type":"verbatim"},"language_codes":["ar-EG"]}}}`.
Response text is read from `output_text` (scalar), else from `steps[*].content[*]` entries with `"type":"text"` and a `text` string. Minimal safe stub answer: `{"output_text":"transcript","usageMetadata":{"totalTokenCount":10}}`. HTTP 400 is treated as "model rejected the audio" and falls through to the general models.

## 3. OpenAI endpoints (only when `SUMMARY_MODEL=openai`)

Every request carries `Authorization: Bearer {OPENAI_API_KEY}`.

- `POST {OPENAI_BASE_URL}/chat/completions` (summary, flashcards, quiz, glossary, Ask AI). Body `{"model","messages":[{"role":"system"},{"role":"user"}], "response_format":{"type":"json_object"}?}`. Response read: `choices[0].message.content` (string), `choices[0].finish_reason`, `choices[0].message.refusal`, `usage.total_tokens`.
  - Quiz content must be a JSON array or `{"questions":[...]}`; glossary `{"terms":[...]}` (or bare array).
  - 429 and 503: rate-limited. Other non-2xx: failure. `finish_reason: "content_filter"` or a non-empty `message.refusal`: failure. Empty summary / answer: failure.
- `POST {OPENAI_BASE_URL}/audio/transcriptions` (multipart `file`, `model`, `response_format=json`, optional `language`). Response JSON `{"text":"..."}`. Files above `OPENAI_TRANSCRIBE_MAX_FILE_SIZE` (25 MB) are refused before any request.

## 4. Error text exposed to users

Exception messages are stored in `lectures.failure_reason` and shown to the student, so they contain only `Gemini|OpenAI <context> (HTTP <status>)` plus the provider's short `error.message` (max 200 chars). The raw provider body is logged only.

## 5. Stub behaviour used by the reference stub

Markers inside the prompt text select behaviour so that tests are deterministic: `[[500]]`, `[[429]]`, `[[503]]`, `[[safety]]` (SAFETY finish, no parts), `[[empty]]`, `[[badjson]]` (truncated JSON), `[[slow]]` (6 s). Otherwise valid answers for Ask AI, quiz (3 questions) and glossary (2 terms). `GET /__requests` returns the call count.

## 6. NEEDS LIVE TEST (staging checklist, requires real keys and spend approval)

1. `SUMMARY_MODEL=gemini`, real `GEMINI_API_KEY`: upload a 2 minute Arabic and a 2 minute Hebrew recording; confirm transcript language, summary language matches the lecture language, `content_html` renders RTL, tokens recorded in `ai_requests`.
2. Confirm the configured model ids still exist (`GEMINI_SUMMARY_MODEL`, `GEMINI_TRANSCRIBE_MODEL`); a 404 "no longer available" must fall through the fallback list.
3. Large (>100 MB) file through the Files API: `PROCESSING` -> `ACTIVE` polling finishes within `GEMINI_FILE_POLL_ATTEMPTS`.
4. Ask AI, Questions, Glossary on an Arabic summary: output language equals the question/material language.
5. Provoke a real 429 (burst) and confirm the student sees "busy"/"cooling down" and the lecture job retries after the provider-outage delay.
6. `SUMMARY_MODEL=openai`: same flows; confirm the 25 MB transcription cap message.
7. Safety block: a transcript about a sensitive but legitimate medical topic is not wrongly blocked (tune or document).
