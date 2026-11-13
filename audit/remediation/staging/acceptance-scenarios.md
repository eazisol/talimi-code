# Staging acceptance scenarios (NOT EXECUTED: all need real provider accounts)

Everything in batches 1-5 for Google, Gemini, OpenAI, CRM email and the mobile app was verified only with `Http::fake()` and local stubs. These scenarios are the live sign-off. Use throwaway staging accounts, a spend-capped AI key, and never production customer data. Record result, date, tester and screenshot per scenario.

## S1. Google sign-in, Calendar and Drive
Follow `audit/remediation/live-verification-google-calendar-checklist.md` step by step (staging OAuth Web client, redirect URI `https://<api-host>/api/v1/auth/google/callback`, test user added on the consent screen). Pass criteria are listed there: sign-in, connect/disconnect in profile settings, two-way calendar sync, Drive status shows the Google account email (`users.google_email`, migration 150000), revoke removes tokens.

## S2. Gemini (default) and OpenAI (optional)
Follow section 6 of `audit/remediation/ai-provider-contract-batch4.md` ("NEEDS LIVE TEST"). Minimum:
1. `GEMINI_API_KEY` set, `SUMMARY_MODEL=gemini`. Upload a 2-3 minute audio file; expect transcript plus summary within ~5 minutes, notification created, `uploads_used` incremented exactly once.
2. Ask AI on that summary, generate a quiz, generate glossary terms: each returns content; unauthenticated and cross-user calls are refused.
3. Force a provider error (temporarily wrong key on staging only): the lecture ends `Failed` with a readable reason and retry works after the key is fixed.
4. Optional: `SUMMARY_MODEL=openai` with `OPENAI_API_KEY`; files above 25 MB are refused up front.
5. Confirm the configured model ids still exist (providers retire them); the fallback list is in `config/services.php`.

## S3. CRM email (WebXceed)
1. Set the ROTATED `TALIMI_EMAIL_API_KEY`. Run `php artisan talimi:test-email <your address>`: mail arrives from `TALIMI_EMAIL_FROM_NAME`.
2. Trigger a notification email (e.g. book a mentor session between two staging accounts with email notifications on): the recipient gets one email.
3. Blank the key: the same action still succeeds (HTTP 2xx) and `laravel.log` shows "Email skipped - TALIMI_EMAIL_API_KEY is not configured".
4. Password reset uses Laravel Mail, not the CRM: it needs `MAIL_MAILER`/SMTP credentials (see `external-blockers.md`). Verify a real reset email arrives and the link opens the SPA reset page.

## S4. Mobile app (Capacitor)
1. Apply the approved staging flavor (proposed diff in `deployment-instructions.md` section 9) and run `npm run sync` in `mobile/`.
2. Android emulator/device: the app opens `<spa-host>/login?talimi_app=1`, login works, API calls reach `<api-host>` (CORS accepts `capacitor://localhost` / the SPA origin), language switcher and bottom navigation work, a small lecture upload completes, push of long uploads (background) is NOT supported: warn on leaving.
3. iOS needs macOS and signing (external). Not testable on Windows.
4. Release build: `TALIMI_RELEASE=1` (no debug logging), points at production only after sign-off.

## S5. Realtime (Reverb)
Two accounts in a mentor conversation: a message sent by A appears for B without refresh over `wss://`; connecting with `Origin: https://evil.example` is refused (see `audit/remediation/infra-hardening-batch2-2026-11-05.md` P6).

## S6. Slot concurrency on MySQL
Two sessions try to book the same mentor slot at the same time (two tabs / two curl calls): exactly one succeeds, the other gets the "slot taken" error, no 500. This is the part SQLite cannot prove.
