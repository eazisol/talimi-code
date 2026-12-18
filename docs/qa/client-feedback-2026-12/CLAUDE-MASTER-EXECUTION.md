# TALIMI — Complete Student + Provider Feedback Remediation

## Mandate

Implement all 43 student and 63 provider source feedback items deeply, with the AI quality improvement and remaining Phase 3 live acceptance. Do not stop after writing plans, trackers or partial code. Owner has directed implementation of all feedback; implement independent portions of all requested features. Only genuinely unresolved product choices, credentials, paid-budget or infrastructure approvals may block affected sub-items. Record exact dependencies and keep working. Do not reinterpret this as approval to activate paid/live services, change NOA, or invent prices, policies or data.

## Start here

Read `AGENTS.md`, `docs/PROJECT_MEMORY.md`, `docs/TALIMI_PROJECT_PROGRESS.md`, `docs/Talimi_Project_Status.xlsx`, the current git diff, existing trackers and release briefs. Copy/merge this pack into `docs/qa/client-feedback-2026-12/` (do not overwrite more recent evidence). Read all six Markdown files and the original student/provider PDFs, reference AI code and output files. Keep private inputs outside Git. The two detailed requirement files preserve all 106 source IDs and source wording with per-item QA. Use the source PDFs when extracted mixed-script text or visuals are ambiguous.

First reconcile all 106 original IDs (retain namespaced STUDENT-/PROVIDER- IDs), 120 prior core requirements, 27 Stripe rows and 421 acceptance records including the 58 previously unmapped client-QA fixes. Do not force sums or count duplicate rows as separate features; document exact mapping and residual unknowns. Existing CSV/XLSX and Markdown trackers must agree. Create traceable crosswalk with requirement/source/related IDs, actual route/API, root cause, fix, tests, local and staging evidence, status, blocker. Distinguish client-required behavior from suggested proposals. No requirements may disappear from the tracker.

## Implementation sequence

Complete one end-to-end module at a time; a blocked sub-item must not halt independent modules. Existing local changes must be validated and retained, not reverted or repeated blindly. Verify every affected original item, even if one shared component fixes several.

| Batch | Scope | Required IDs / themes |
|---|---|---|
| 1 | Privacy, identity and payment foundation | STUDENT C-1, M-1, M-2..4 dependencies; PROVIDER ST-3, A-2 security; D-01 audience fix; verify directory removal does not break scoped My Students/Admin. |
| 2 | Global i18n, RTL and export | STUDENT L-1..9; PROVIDER G-1..8, translations across all screens/email/notifications/assistant. Evaluate mPDF locally first; no heavyweight VPS installs. |
| 3 | AI quality + summary interaction | AI-SUMMARY-QUALITY.md; STUDENT AI-1..6, L-9; actual edits/save failures, selection actions, sanitized formatting, source modes. |
| 4 | Study tools, files, planner and data | STUDENT ST-1..7, F-1..5, P-1, D-1; shared interactive quiz, asynchronous jobs, review, file storage/persistence, reference import. |
| 5 | Provider dashboard, sessions and earnings | PROVIDER D-1..5, S-1..5, E-1..4, ST-2, X-1..3; common financial/status source, real ledger reconciliation, rating and history. |
| 6 | Accounts, marketplace and booking | PROVIDER A-1..2, P-1..3, SE-1..7, X-6; STUDENT SP-1..3; secure role switching, approved fields, certificate history, schedule/booking concurrency. |
| 7 | Messaging and paid chats | STUDENT M-1..5, PROVIDER M-1..4, D-4, S-4; dedicated threads, request lifecycle, read-only closure, offer limits after payment, unread realtime. |
| 8 | Community and notifications | STUDENT C-1..5, PROVIDER ST-1, C-1..4, N-1..3, R-1, X-4; anonymity, reports, saved posts, paid summary entitlements, push delivery. |
| 9 | Assistant and final UI consistency | PROVIDER AS-1..2, X-1..6, MB-1..6; all student/provider/admin/public affected EN/HE/AR desktop/tablet/mobile. |
| 10 | External services and final Phase 3 | STUDENT I-1, actual Stripe TEST, Gemini, Zoom, Google, SMTP, Green API, Reverb, other registered providers, scheduler readiness, targeted security and infrastructure checks. |

Overlaps in the table are intentional cross-checks, not duplicated features. Prioritize security and payment defects; arrange dependencies within batches as needed. Never use unfinished UI placeholders, fake success, or mocked external responses as live evidence.

## Mandatory per-item definition of done

1. Reproduce the original issue against current code and authorized test fixture; for client-reported but not reproduced issues record exact reproduction and evidence. Find the actual root cause, inspect all affected screens/endpoints/jobs/data and shared components.
2. Implement UI + backend + database + permissions + errors/recovery + persistence + translations, as applicable. Use common services and authoritative calculations, not page-specific masks. Include migrations/backfill for existing users and data; preserve historical subscriptions, payment snapshots and audit records. For privacy, inspect REST, serializers, search, notifications, logs, websockets and sharing; no indirect leaks. For financial flows use Stripe verified events and mode isolation; never fabricate ledger entries or grant entitlement before confirmed payment.
3. Run targeted automated backend/browser tests including positive, negative, reload, concurrency and role isolation cases. Cover every source "Done when" criterion and engineering acceptance in the two files. Changing an old assertion is valid only if approved behavior changed; add new tests that prove the correct rule. Do not weaken assertions to hide defects. Reuse unchanged evidence; no unnecessary full regression unless owner approves or justified release gate agreed.
4. Visually inspect affected UI at 390/768/1440px in EN/HE/AR. Check screenshots, computed direction, text wrapping, contrast/accessibility, data and RTL/LTR, actual generated PDF visual output, not just static text or build success. For localized terms use provider official table, preserve user-written content direction and native review status.
5. Record exact files, tests, expected/actual, evidence, and remaining dependencies. Update all trackers immediately; distinguish `OPEN`, `IMPLEMENTED_LOCAL`, `LOCAL_QA_PASS`, `AWAITING_DEPLOYMENT`, `LIVE_VERIFIED`, `BLOCKED_EXTERNAL`, `BLOCKED_DECISION`, `FAILED`. Local status does not mean staging status. A duplicate must link to a verified canonical implementation and still pass its distinct acceptance criteria. Do not close on code alone.
6. If external access or a decision is missing, do not block unrelated local work. Complete safe independent portions, mark dependent parts explicitly, then move on. Refer to DECISIONS-AND-BLOCKERS.md, update it with exact unresolved questions and owner actions.

## Special controls

- AI: read AI-SUMMARY-QUALITY.md. Preserve existing long-recording chunk pipeline. Compare automated outputs on same inputs without manually editing them into passing state. Use original recordings privately. Reconcile actual remaining approved Gemini budget before paid requests. Do not claim parity or improved cost without measured evidence.
- PDF: owner requests a real bidi fix. Local renderer evaluation first, proposed mPDF trial with embedded fonts; validate Hebrew/Arabic/English mixed content, tables and math, composer/PHP compatibility, performance and security. No shared-server headless browser or heavy Whisper deployment without approval. Report if mPDF cannot pass and propose isolated worker.
- Account switching: verified ownership, role-scoped data, secure session/token switching, unique identities, no arbitrary role impersonation. Existing email and OAuth identity semantics must not be weakened.
- Deletions/shares: no unapproved cascade, no guessed entitlement policy. Preserve anonymized identity even in accepted requests, until explicit author consent. Enforce all backend gates.
- Catalogs: import maintained source-backed dataset, not hardcoded samples represented as complete. Record source/version/date and missing inputs.
- Infrastructure: Talimi Windows VPS is shared with NOA. Read-only Measure-Capacity.ps1 via owner; no global IIS/PHP/MySQL changes, no NOA access beyond authorized aggregate read-only measurements, no load testing or resource-heavy installs without approval.
- No secrets, private client audio, transcripts, raw study content or QA credentials in Git. No auto commit/push/deploy. Owner does all Git and staging/production actions. No production changes, no Stripe LIVE, no Connect transfers, no paid AI or scheduler activation without approval.

## Handoff and closure

After every batch update AGENTS.md, PROJECT_MEMORY.md, TALIMI_PROJECT_PROGRESS.md, Excel, original trackers, the 106-ID master tracker, live acceptance report and decisions/blockers. Use status counts derived from evidence. Keep one main working tree; if agents used separate worktrees, preserve all useful work, merge locally, test affected combined changes, safely remove extra worktrees after preservation. Never commit automatically.

Prepare one consolidated release handoff per safe deployment slice: exact changed files, git diff summary, proposed commit message, required env/dependencies, exact migration allowlist derived against deployed SHA, verified isolated MySQL upgrade/idempotency/data preservation, backup/rollback procedure, targeted tests, local/staging GO/NO-GO. Current known migrations are the Dec 14 provider audience backfill and Dec 17 show_email addition; verify actual diff and append only required migrations. Do not deploy yourself. Upon manual deployment, verify deployed versions and rerun affected scenarios on actual staging, including real provider transactions in Stripe TEST and configured integrations when authorized.

Final report must account for 43/43 student and 63/63 provider IDs, total 106 source items, with counts for local complete, local QA, deployed, live verified, failed and genuine blockers; separately account for deduplicated unique requirements and remaining Phase 3. List exactly what changed, evidence, actual AI benchmark results, all migration/deployment gates, and one consolidated owner/client action list. Production GO only after all mandatory gates, approvals and live acceptance evidence. Do not report 100% unless all required acceptance criteria actually pass.

START NOW: inspect existing uncommitted work, write/merge all trackers, complete Batch 1 with targeted tests and then continue every independent batch. Do not stop after analysis or ask for permission for each routine implementation.
