# Integration Management — final security review (2026-11-27)

Scope: the Integration Management framework, the Green API/WhatsApp provider and the summary-image handling.
Method: code reading plus the automated tests named below. **Local verification only** (disposable databases,
mocked providers). Nothing here is live verified and nothing was deployed.

| Area | Result | Evidence |
|---|---|---|
| Provider operations use central config | Pass | Business code reads `config('services.*')`; the resolver overlays the active version at boot, before each queued job and in each worker loop. `IntegrationExtensibilityTest::test_a_provider_that_reads_a_new_settings_block_must_be_registered` fails the build when application code reads a `services.*` block no provider covers. `grep env(` outside `config/` returns nothing. |
| No unmanaged secret access | Pass | `SmtpProvider` previously called `env()`; moved to `config('integrations.smtp_allowed_hosts')`. |
| Decrypted secrets in persistent caches | Pass | The only cache entries are the revision counter and the re-auth timestamp (no secret). The overlay lives in the in-memory `config()` repository; `config:cache` stores `.env` values only. |
| Decrypted secrets in logs / job payloads | Pass | `test_no_secret_reaches_logs_or_any_table_across_a_whole_workflow`; `Redactor` scrubs provider errors; jobs carry ids only (`GenerateWhatsAppSummaryJob` takes a run id). Green API's token sits in the request URL, so `GreenApiClient` rethrows sanitized exceptions. |
| Cross-request / cross-job leakage | Pass (design) | PHP-FPM requests start clean; `test_the_queue_hooks_refresh_the_configuration_before_every_job` and `test_activation_bumps_the_revision_so_a_running_worker_picks_the_change_up` cover long-running workers. Not exercised: Octane/Swoole (not used). |
| Missing migrations / keys | Pass | New `test_before_the_migrations_run_the_environment_applies_and_nothing_crashes`; `test_without_an_encryption_key_credentials_cannot_be_stored`; `test_an_undecryptable_credential_fails_secure`. |
| First deployment and import | Pass | `test_env_import_is_dry_run_by_default_idempotent_and_never_prints_a_secret`; without a database record the environment applies unchanged. |
| Key rotation and recovery | Pass | `test_key_rotation_reencrypts_every_version_with_the_new_key`; ciphertext is context-bound (`environment:integration:field:version`). Recovery needs the previous key retained in `INTEGRATIONS_ENCRYPTION_KEYS` (documented). |
| Concurrent activation | Pass | Optimistic `lock_version` (`test_concurrent_edits_are_detected_with_the_lock_version`). A real bug (first save with lock version 0 returned 409) was found by e2e and fixed. |
| Revoked-credential protection | Pass | `test_revoked_versions_lose_their_credentials_and_cannot_be_restored`. |
| Per-provider SSRF | Pass | `EndpointGuard` (https only, allow-list per provider, no redirects, DNS pinned, private ranges blocked): `test_the_network_guard_blocks_internal_and_unlisted_destinations`, `test_tests_never_follow_redirects_and_cannot_be_aimed_by_an_admin`. Green API media downloads (`fetchMedia`) go through the same guard with a 20 MB cap. |
| Authorization and re-auth | Pass | Grants only by CLI; every change needs a recent password confirmation (`test_changing_anything_needs_a_recent_password_confirmation`). |
| No permission escalation | Pass | `test_only_an_explicit_server_side_grant_gives_an_admin_access`; `WhatsAppIntegrationTest::test_the_admin_whatsapp_endpoints_belong_to_admins_only` covers the WhatsApp admin routes (guest 401, student/mentor 403). |
| Test-only providers outside testing | Pass | `test_the_demo_provider_is_never_part_of_the_deployed_provider_list`. |
| Webhook authentication (Green API) | Pass (local) | Green API does not sign webhooks; it sends `webhookUrlToken` as `Authorization: Bearer`. The controller compares with `hash_equals`; a blank secret is refused outside local/testing. Not live verified. |
| WhatsApp data exposure | Pass | Membership-only access; transcript anonymised ("Member N"); message text is never returned by admin endpoints; attachments are private-disk files behind signed, short-lived links; mime allow-list by file content. |
| Summary images | **Pass (fixed 2026-11-27)** | Files live on the PRIVATE disk (`summary-images/<id>/<uuid>`), never web-reachable. Stored HTML holds one canonical path; the API signs it into a short-lived URL (owner 6 h, share link 1 h) when it hands the HTML out; a guessed, unsigned, tampered or expired URL answers 403, and another summary's key is never signed. SVG/remote images are still stripped on save. `SummaryImageAccessTest` (8), `SummaryImagePrivacyTest`. Legacy public files: `php artisan summaries:privatize-images --apply` (idempotent). Residual: a valid signed URL works until it expires for whoever holds it (the same model as the signed book downloads). |

## Defects found and fixed during this review

* `IntegrationException` returned HTTP 500 for an unknown provider key (now renders JSON with its status).
* Authorization-matrix test tripped the shared throttle (test now flushes the cache per route).
* Original WhatsApp webhook used an HMAC signature and wrong payload keys that Green API never sends; rewritten.

## Not covered / follow-up

* Live behaviour against real providers; MySQL; load/concurrency beyond the optimistic-lock test.
* Penetration testing of the deployed staging gate (unchanged and out of scope).
