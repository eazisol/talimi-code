# Integration configuration + functional testing: status tracker (2026-12-01, updated)

Owner requests of 2026-12-01 / 2026-12-01. Machine-readable copy: `audit/remediation/scope-lock-2026-11-30/integration-tracker-2026-12-01.csv`.
Everything below is verified LOCALLY with mocked providers (plus an optional local Reverb WebSocket run with `E2E_REVERB=1`). No staging provider was contacted; nothing is live-verified; nothing is activated.

| Integration | Guide EN/AR/HE | Functional tests | Operational only when | External dependency for live proof |
| --- | --- | --- | --- | --- |
| ai_settings | yes | models (primary + each fallback of the selected provider) | a passing primary/fallback test on the ACTIVE configuration | owner decides about a second paid provider |
| gemini | yes | prompt (editable prompt, model from configured models, answer, ms, tokens) | a passing prompt test (active) | owner key + billing |
| openai | yes | prompt (same) | a passing prompt test (active) | not approved as a second paid provider |
| google_oauth | yes | authorization (real consent screen, sign-in scopes only, nothing linked) | a passing authorization test | Google Cloud client + consent screen + test user (client already configured on staging; remaining issue = QA account consent) |
| google_calendar | yes | event_roundtrip (create, read, update, delete only the test event on the admin's own account) | a passing round trip (active) | authorized Google account + Calendar API enabled (API already enabled on staging) |
| google_drive | yes | list_files; read_file (max 5 MB, temp copy deleted); **import_file** (real import checks on a temporary copy, nothing saved as a lecture/study record; proves end-to-end) | a passing **import_file** (active) | authorized Google account with Drive scope (API already enabled on staging; remaining issue = QA account consent) |
| smtp | yes | send_email (editable recipient, subject, message) + confirm_inbox (person confirms) | send_email AND confirm_inbox (acceptance alone is never inbox delivery) | mailbox + credentials (C-02) |
| webxceed | yes | send_email + confirm_inbox | send_email AND confirm_inbox | CRM API key + approved sender (C-02) |
| reverb | yes | **websocket** (private channel, one-time nonce through the socket, WebSocket transport only; polling never counts) | a passing websocket test | Reverb process + IIS ARR `/app`+`/apps` + `VITE_REVERB_*` in the web build (credentials already on staging; remaining issue = process/proxy not enabled) |
| whatsapp_green_api | yes | webhook_receipt, group_sync, phone_match, summary_readiness, **summary_generation** (real AI summary from an approved group; readiness alone is not end-to-end) | a passing **summary_generation** (active) | rotated Green API token, authorized instance, approved test group with messages, active AI key |
| aws_storage | yes | object_roundtrip (PUT, GET, DELETE only integration-tests/\<random\>) | a passing round trip | bucket + IAM user (not used by the app yet) |
| payments | framework only | sandbox_readiness (never contacts a provider) | never (disabled, no gateway approved) | owner approval of scope + gateway |

Security checks covered by tests: secrets never in responses/history/logs, re-authentication for token generate/copy, audit rows, rate limits, input validation
(no host or URL input, no header injection), permissions (students and admins without a grant get 403), pending tests isolated from the live configuration.

## Field-level status (2026-12-08)

All 13 providers now show a status beside every editable field (active / pending / unsaved / missing / optional) and a compact configuration summary, produced by the shared `FieldStatus.tsx` + `IntegrationManager::fieldStatuses()`; no provider-specific code. Saved or pending credentials are configuration only, never "connected". Tracker: `audit/remediation/field-status-2026-12-08/integration-field-status-tracker.csv`. Evidence is local and mocked (not live verification).
