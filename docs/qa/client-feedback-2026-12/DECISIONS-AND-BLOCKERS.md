# Decisions, dependencies and release gates

17 December 2026. Owner instruction is to address all feedback deeply, including requested functionality. Treat that as implementation direction for both feedback rounds; do not re-request generic scope approval for every item. It does not authorize unbounded paid usage, production changes, new financial rules, or unconfirmed product options. Implement independent portions now. Record remaining decisions individually.

## Confirmed by client documents

| Decision | Result |
|---|---|
| Student Q2 (C-4, M-4) | Anonymous author identity remains hidden in accepted chat unless author explicitly agrees to reveal it. |
| Student Q3 (C-5) | Any paid plan counts as subscriber for community summary sharing/opening. |
| Student Q9 (L-7, AI-3) | Provider feedback section 0 confirms Arabic brand تعليمي, Hebrew תלימי, English Talimi. |
| Provider earnings | Immediate E-1..4 and X-2/X-3 fixes required; deeper earnings rules deferred by client. |
| Provider ST-3 | Email visible only when owner opts in. Off by default was suggested and is reported locally implemented; retain safe default. |

## Unresolved decisions — recommendations, not approvals

| ID | Question | Proposed safe behavior until confirmed |
|---|---|---|
| Q1 / STUDENT-F-5 | Replace selected-text Move with Add to glossary? | Keep item-level Move to folder; prepare selection-based glossary action; confirm final selection menu. |
| Q4 / STUDENT-M-5 | Direct sharing copy or view-only, and paid restriction? | Design revocable view-only permissions, no copy or paid gate assumed. Implement unambiguous request/notification mechanics; do not activate unsettled access policy. |
| Q5 / STUDENT-F-1 | Combine multiple uploads? | Separate item per upload as required; combining remains optional and pending. |
| Q6 / STUDENT-F-3 | Cascade delete derived tools? | Confirm explicit scope; no destructive cascade of flashcards/quizzes/glossary until approved. Handle storage cleanup and references safely. |
| Q7 / STUDENT-M-3 | Exact username or suggestions? | Exact case-insensitive match is privacy-preserving proposal; no broad directory or fuzzy suggestions without approved rules. |
| Q8 / STUDENT-SP-1 | Minimum rating count and unrated placement? | Implement top 100 ranking/tie logic independent of threshold, keep eligibility and unrated behavior pending. |
| Paid chat | Counted messages, duration/expiry, closure and refund edge cases | Reuse approved rules only; configurable design, no invented policy. Ensure paid entitlement and authorization independent of unknown rule. |
| Provider account switching | Identity architecture | Prefer verified linked identities or a single authenticated identity with separately isolated role profiles; preserve existing account data; never relax unique email/login protections blindly. Confirm migration if ownership semantics differ. |
| D-03 pricing | ILS price for student plan | Admin configurable; no invented price. |
| Provider pricing page | Public card visibility separate from purchase eligibility | Keep D-01 purchase restriction; propose separate provider marketing block; no accidental visibility change beyond agreed behavior. |
| RTL PDF | Renderer | Recommend local evaluation of mPDF first, compatibility and font/shaping test before selecting. Do not declare it sufficient without actual visual proof; evaluate isolated HTML-to-PDF worker if necessary, not on shared VPS without approval. |

## Actual blockers, not excuses for all local development

- Admin access: use authorized staging QA Admin session; session environment variables only, no plaintext in docs, no extraction of encrypted credentials.
- QA mailbox: authorized inbox needed for receipt/link tests. Google OAuth consent needs authorized account, Zoom needs configuration and suitable licensed host, Green API needs authorized instance/group. Use existing configured providers where possible.
- AI: previous USD 5 authorization and approx USD 1.3 used through Dec 8; later costs not reconciled. No new paid calls until remaining authorized budget proven. Missing original audio/LAWYER.pdf must be located privately for same-input benchmark; do not commit.
- Stripe: test-mode checkout human assistance where needed; provider plan D-01 deployment and QA provider activation; missing ILS pricing. LIVE and Connect transfers remain disabled. Refund only identified TEST fixture orders with authorization. No real-money charges.
- Scheduler: no activation until owner approval; local readiness and jobs may be tested without enabling shared services.
- Shared VPS: Measure-Capacity.ps1 syntax checked but not executed; 138 calls median 680ms/p95 951ms are not load test or capacity proof. Obtain read-only resource metrics. No NOA changes or global server changes; don't install heavyweight services or run load tests without explicit approval.
- Native-language review, complete catalog sources/CSV (institutions/programs/courses/languages), missing media or precise client reproductions: track exact dependency per item. Don't invent data.

## Current release and regression baseline

Reported uncommitted local work includes D-01 provider audience correction and new email visibility setting, directory removal, corrected provider chat routing, provider earnings/date/status fixes, shared RTL direction, partial terminology and greeting corrections. No browser/visual/staging verification for latest fixes. Do not discard or redo working changes. Inspect git diff and verify existing changes against every applicable requirement. Prior reported PHPUnit B11 18/18, ProviderFeedbackPrivacyTest 4/4, SessionB4Test 24/24, final combined 28/28 and tsc clean; these are not all-feedback QA or live acceptance.

Known pending migration allowlist (derive final exact list against deployed SHA, append only new migrations actually required):

- `2026_12_14_100000_provider_plan_audience_backfill`
- `2026_12_17_100000_add_show_email_to_users`

D-01 disposable MySQL tested old provider row, unchanged free/student rows, idempotent rerun, no-op rollback; similar-code and existing subscription/order cases still need fixtures. Verify exact code targeting, data integrity, and no reclassification of history. Test newly added privacy migration with existing users, default private, opt-in/out and authorization; backup/rollback plan must preserve real records.

Owner manually commits, pushes, and deploys. No automatic commits/push/deployment; no production/NOA changes. Stage only after consolidated local QA and safe migration/release handoff. Actual staging retest after owner deployment. Do not treat HTTP 200 alone as full feature acceptance.
