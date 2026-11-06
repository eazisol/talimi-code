# Local provider stubs (no network, no dependencies)

Real Gemini / OpenAI / Google are never called from tests. These two plain-node servers stand in
for them. They are driven by the base-URL env names agreed in batch 4 (`COMMON-RULES.md` section 3),
which Agent B (Gemini) and Agent F (Google) add to `backend/config/services.php`. **Until those
merge, the current backend ignores the env vars**, so every spec that needs a stub is gated with
`E2E_STUBS=1`.

| Stub | File | Default port | Replaces |
| --- | --- | --- | --- |
| fake-gemini | `fake-gemini.mjs` | 8497 (`--port`, `STUB_PORT`) | `generativelanguage.googleapis.com` |
| fake-google | `fake-google.mjs` | 8498 (`--port`, `STUB_PORT`) | accounts.google.com, oauth2.googleapis.com, www.googleapis.com (Calendar/Drive/userinfo) |

```powershell
node e2e/support/stubs/fake-gemini.mjs --port 8497
node e2e/support/stubs/fake-google.mjs --port 8498
node e2e/support/stubs/selfcheck.mjs      # contract check of both stubs, no backend needed
```

Specs start (and stop) the stubs themselves through `e2e/support/flow-stubs.ts` when `E2E_STUBS=1`;
a stub already answering on its port is reused.

## Backend env (set for the API server AND any queue worker)

```
GEMINI_API_KEY=stub
GEMINI_BASE_URL=http://127.0.0.1:8497
GEMINI_FILE_POLL_SECONDS=0
GOOGLE_CLIENT_ID=stub-client
GOOGLE_CLIENT_SECRET=stub-secret
GOOGLE_REDIRECT_URI=http://127.0.0.1:<api port>/api/v1/auth/google/callback
GOOGLE_API_BASE=http://127.0.0.1:8498
GOOGLE_OAUTH_TOKEN_URL=http://127.0.0.1:8498/token
GOOGLE_OAUTH_REVOKE_URL=http://127.0.0.1:8498/revoke
GOOGLE_OAUTH_AUTH_URL=http://127.0.0.1:8498/o/oauth2/v2/auth
```

Process env wins over `.env`, so start the API with these set in the shell
(`$env:GEMINI_BASE_URL = ...; php artisan serve ...`). The flow specs start the queue worker
themselves with the same values (`stubBackendEnv()`).

## What the stubs assume of the backend

fake-gemini serves exactly what `GeminiService` calls today:
`POST /upload/v1beta/files` (header `X-Goog-Upload-URL`) -> `POST /upload-session/{id}` ->
`GET|DELETE /v1beta/files/{id}` -> `POST /v1beta/interactions` (`output_text`, used by the
`*-transcribe` model) and `POST /v1beta/models/{model}:generateContent` (transcription fallback,
summary, flashcards, quiz, glossary, ask-AI; the endpoint is identified by the system instruction).
Config key: `services.gemini.base_url` <- `GEMINI_BASE_URL`, paths appended as today
(`/v1beta/...`, `/upload/v1beta/files`). If Agent B changes a prompt's system instruction wording
(the stub matches on `transcribe university lecture`, `educational content summarizer`,
`educational flashcards`, `multiple-choice assessment`, `study glossaries`, `study tutor`) an
unclassified call gets the harmless text `STUB-OK`; update `classify()` in `fake-gemini.mjs`.

fake-google assumes `services.google.api_base` is the host prefix (`/calendar/v3/...`,
`/drive/v3/...` appended), the token URL accepts the form grants `authorization_code` and
`refresh_token`, and Socialite's Google driver is pointed at the stub (auth URL, token URL and
`/oauth2/v3/userinfo`). The Google account for a consent flow is chosen with `login_hint=<email>`
(else the control default), so several users can be connected at once; each identity has its own
in-memory calendar.

## Failure modes

fake-gemini: `POST /__control {"mode":"500|429|400|malformed|empty|blocked","stage":"transcribe|summarize|flashcards|quiz|glossary|ask|any","times":N}`
(`times` 0 = until `POST /__reset`). Or embed `E2E_FAIL_500` / `E2E_FAIL_429` / `E2E_FAIL_MALFORMED` /
`E2E_FAIL_EMPTY` in a lecture title or an ask-AI question to fail only that request (safe with
parallel users). `{"processingPolls":N}` makes uploads report `PROCESSING` for N polls.

fake-google: `POST /__control {"failNext":{"status":429,"times":1,"reason":"rateLimitExceeded"},"expireSync":true,"refreshFails":true,"expiresIn":1}`;
`POST /__seed {user,summary,start,end}` creates an event "inside Google"; `GET /__events?user=<email>`
shows what the backend mirrored (cancelled events stay with `status: cancelled`).

Both: `GET /__health`, `GET /__requests`, `POST /__reset`.
