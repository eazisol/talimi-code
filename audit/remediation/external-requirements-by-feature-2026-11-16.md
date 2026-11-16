# What is still needed to finish the remaining 24 features (2026-11-16)

After feature #35 the tracker (`feature-status-2026-11-11.csv`) reads: 44 Complete, 9 Partial, 14 Needs Live Test, 1 Missing, 2 Excluded.
Every feature below is blocked by something that is not code: a credential, an account, a file, a client decision, or an approval.
Nothing here is guessed or simulated. "Ready" means the code, tests and a runbook already exist and only the input is missing.

## 1. Unblock order (most features per input)

| Order | Input needed | Unblocks | Features |
|---|---|---|---|
| 1 | **Gemini API key** (OpenAI key only if that provider is chosen) with a spend cap and written approval to spend | Live summaries, transcription, questions, glossary AI, Ask AI, assistant chat | #7, #8, #12, #13, #25, #49, #59 |
| 2 | **Google Cloud staging project**: OAuth Web client (ID + secret), redirect URI `<api-host>/api/v1/auth/google/callback`, consent screen in test mode with one test account, Calendar API and Drive API enabled | Google sign-in, Calendar sync, Drive | #4, #60, #39, #41, #61, #62 (live part) |
| 3 | **One client decision meeting** (section 2) | Seven features that are built behind flags or need a rule | #5, #10, #11, #15, #34, #62, #63 |
| 4 | **Staging server access** (Windows host or Forge, MySQL 8, mail transport) | Worker, deploy, email | #65, #66, #68 |
| 5 | **Official logo / icon files** | Branding | #51 |
| 6 | **Native Arabic and Hebrew reviewer** | Wording sign-off | #52 |

## 2. Client decisions (no third party involved)

| # | Feature | Decision needed | Current behaviour (safe default) |
|---|---|---|---|
| 5 | Delete account | What "delete" means: keep suspending, anonymise, or erase; retention period; grace period | Only suspends the account |
| 10 | Beautify markdown | Is the client-side clean-up enough, or should it call AI on the server (costs money) | Client-side only, no AI call |
| 11 | Summary layout on phones | Should tables be allowed in summaries (the sanitiser flattens them today) | Tables flattened, no overflow |
| 15 | Free plan 120 min / month | Monthly-minutes rule and what to do with files of unknown length | Per-lecture 120 min cap and 3 uploads/month; monthly ledger built, flag OFF |
| 34 | Messaging | Who may start a chat (student first, mentor first, both) | Flag OFF |
| 62 | Drive import | Allowed file types, size limit, quota, whether files are copied or linked | Browse/search only |
| 63 | WhatsApp summaries | Is it in scope at all; provider (WhatsApp Business API or a reseller), opt-in wording, templates, cost | Design page only, no backend |
| 12 | Ask AI | Daily/monthly cost cap and whether a summary is required first | Flags built, OFF |

## 3. Credentials, accounts and files

| Needed | For | Who provides | Status in code |
|---|---|---|---|
| Gemini API key + spend limit (+ OpenAI key if chosen) | #7, #8, #12, #13, #25, #49, #59 | Owner | Ready: provider contract and live-test section in `ai-provider-contract-batch4.md` section 6; mocked and stub tests pass |
| Google OAuth client ID/secret, staging redirect URI, test account | #4, #60, #39, #41, #61, #62 | Owner (Google Cloud admin) | Ready: step-by-step table in `live-verification-google-calendar-checklist.md` (Calendar, Drive, sign-in, booking mirror) |
| Rotated WebXceed CRM key (the old one is in git history and must be treated as burnt) | #65 | Owner / WebXceed account holder | Ready: CRM email suite passes with a dummy key |
| SMTP or mail-provider credentials and a verified sender domain | #65 (password reset mail) | Owner | Ready: uses Laravel Mail; `MAIL_MAILER=log` would write reset links to logs |
| Windows staging host (`C:\Talimi-Staging` does not exist on this machine) and approval to run `Install-BackgroundServices.ps1` (installs disabled by default) | #68 | Ops / Owner | Ready: supervisor script, timeouts 1800 / retry_after 2000 verified in config and tests |
| Staging MySQL 8 (utf8mb4, UTC) | #66, #68 and the five pending migrations | Ops | All tests ran on SQLite; MySQL is unverified |
| Forge / server access, DNS and TLS for the API host (the current config points the app at the beta site) | #66 | Ops / Owner | Runbooks in `audit/remediation/staging/` |
| Reverb app credentials (`REVERB_APP_ID/KEY/SECRET`, allowed origins) | #34 live realtime | Ops | Long-polling fallback verified |
| Official logo and app-icon files (PNG/SVG, plus a social-share image and the iOS/Android launcher icon) | #51 | Owner / designer | Fallback logo works; the real files exist only on the old design host |
| Arabic and Hebrew native reviewer (about 2 hours) | #52 | Owner | All strings translated; new strings unreviewed |

## 4. Approvals that are needed before anything touches a paid or shared system

- Spending on Gemini/OpenAI (set a monthly cap first).
- Running the five pending migrations on staging (take a backup first; never `migrate:fresh`).
- Enabling the queue worker on staging (the installer refuses to enable it while provider keys are present unless `-ApprovePaidProviders` is passed).
- Writing test accounts to staging (one throwaway student already exists: `e2e-native47-1794820138@example.test`; it can be deleted).

## 5. What is deliberately not being built

Payments, payouts and new pricing rules (#64 and the earnings balance/lifetime figures), student levels and perks (#70), and any behaviour that would need a guessed business rule.
